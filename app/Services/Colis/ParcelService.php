<?php
// ══════════════════════════════════════════════════════════════════════════
// app/Services/Colis/ParcelService.php
// ══════════════════════════════════════════════════════════════════════════
namespace App\Services\Colis;

use App\Enums\Role;
use App\Models\Departure;
use App\Models\Parcel;
use App\Models\User;
use App\Services\Accounting\AccountingEntryService;
use App\Services\Audit\ActivityLogger;
use App\Services\Fuel\AlertDispatcher;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ParcelService
{
    public function __construct(
        private readonly ParcelPricingService $pricing,
        private readonly AccountingEntryService $accounting,
        private readonly AlertDispatcher $alertDispatcher,
        private readonly NotificationService $notifications,
        private readonly ActivityLogger $activityLogger,
    ) {}

    /**
     * Enregistre un colis sur une ligne — avec ou sans départ précis déjà
     * connu. Si `departure_id` est fourni, le colis est immédiatement
     * rattaché à ce départ (statut 'enregistre', capacité fret vérifiée et
     * réservée, comme avant). Sinon, il reste au statut transitoire
     * 'a_affecter' jusqu'à ce qu'un départ lui soit affecté (voir
     * assignDeparture()) — aucune capacité à vérifier tant qu'aucun véhicule
     * n'est encore associé.
     *
     * Vérification de capacité faite deux fois quand un départ est fourni,
     * comme TicketService::issue() : une première fois HORS transaction (si
     * elle échoue, l'alerte cargo_overflow doit être conservée — si elle
     * était émise à l'intérieur d'une transaction qui échoue ensuite, le
     * rollback annulerait aussi l'alerte), puis une seconde fois DANS la
     * transaction avec lockForUpdate() pour la garantie de concurrence réelle.
     *
     * @throws \RuntimeException si le véhicule n'a pas de capacité fret configurée
     *                            ou si elle est dépassée (seulement quand departure_id est fourni)
     */
    public function register(array $data, int $registeredBy): Parcel
    {
        $weight = (float) $data['weight_kg'];
        $departureId = $data['departure_id'] ?? null;

        // Vérifiée hors transaction — voir docblock. Uniquement si un départ
        // précis est déjà connu : sans véhicule assigné, rien à vérifier.
        $departure = null;
        if ($departureId) {
            $departure = Departure::findOrFail($departureId);
            $this->assertCargoCapacity($departure, $weight);
        }

        return DB::transaction(function () use ($data, $registeredBy, $weight, $departureId) {
            $departure = null;
            if ($departureId) {
                $departure = Departure::lockForUpdate()->findOrFail($departureId);
                $this->assertCargoCapacity($departure, $weight, dispatchAlert: false);
            }

            $routeId = $departure ? $departure->route_id : (int) $data['route_id'];

            $fees = $this->pricing->calculate($weight, (float) $data['declared_value_fcfa']);
            $paymentResponsibility = $data['payment_responsibility'] ?? 'expediteur';
            $isPaidNow = $paymentResponsibility === 'expediteur';

            $parcel = Parcel::create([
                'tracking_number'        => $this->nextTrackingNumber(),
                'pickup_code'            => $this->generatePickupCode(),
                'departure_id'           => $departure?->id,
                'route_id'               => $routeId,
                'destination_stop_id'    => $data['destination_stop_id'] ?? null,
                'sender_name'            => $data['sender_name'],
                'sender_phone'           => $data['sender_phone'],
                'recipient_name'         => $data['recipient_name'],
                'recipient_phone'        => $data['recipient_phone'],
                'category'               => $data['category'] ?? 'standard',
                'description'            => $data['description'] ?? null,
                'weight_kg'              => $weight,
                'declared_value_fcfa'    => $data['declared_value_fcfa'],
                'transport_fee_fcfa'     => $fees['transport_fee_fcfa'],
                'insurance_fee_fcfa'     => $fees['insurance_fee_fcfa'],
                'total_fee_fcfa'         => $fees['total_fee_fcfa'],
                'payment_responsibility' => $paymentResponsibility,
                'payment_status'         => $isPaidNow ? 'paid' : 'pending',
                'status'                 => $departure ? 'enregistre' : 'a_affecter',
                'registered_by'          => $registeredBy,
                'registered_at'          => now(),
            ]);

            if ($departure) {
                $departure->update(['cargo_used_kg' => (float) $departure->cargo_used_kg + $weight]);
            }

            // Port payé : la recette est encaissée et reconnue immédiatement.
            // Port dû : aucune écriture avant le retrait (voir release()) —
            // la créance n'existe comptablement qu'une fois le colis livré.
            if ($isPaidNow) {
                $entry = $this->accounting->post(
                    journalCode: 'VE',
                    label: "Fret {$parcel->tracking_number} — {$parcel->sender_name} → {$parcel->recipient_name}",
                    lines: [
                        ['account' => '571', 'debit' => $fees['total_fee_fcfa']],
                        ['account' => '7071', 'credit' => $fees['total_fee_fcfa']],
                    ],
                    source: $parcel,
                    userId: $registeredBy,
                );
                $parcel->update(['accounting_entry_id' => $entry->id]);
            }

            return $parcel->fresh(['departure', 'route', 'destinationStop']);
        });
    }

    /**
     * Affecte un départ précis à un colis enregistré en 'a_affecter' (ligne
     * connue, départ pas encore programmé au moment de l'enregistrement).
     * Même vérification de capacité en deux temps que register().
     *
     * @throws \RuntimeException si le colis n'est pas en attente d'affectation,
     *                            si le départ n'appartient pas à la même ligne,
     *                            ou si la capacité fret est dépassée
     */
    public function assignDeparture(Parcel $parcel, int $departureId): Parcel
    {
        if (!$parcel->needsAssignment()) {
            throw new \RuntimeException("Ce colis n'est pas en attente d'affectation (statut: {$parcel->status})");
        }

        $weight = (float) $parcel->weight_kg;

        $departure = Departure::findOrFail($departureId);
        if ($departure->route_id !== $parcel->route_id) {
            throw new \RuntimeException("Ce départ n'appartient pas à la même ligne que le colis");
        }
        $this->assertCargoCapacity($departure, $weight);

        return DB::transaction(function () use ($parcel, $departureId, $weight) {
            $departure = Departure::lockForUpdate()->findOrFail($departureId);
            $this->assertCargoCapacity($departure, $weight, dispatchAlert: false);

            $departure->update(['cargo_used_kg' => (float) $departure->cargo_used_kg + $weight]);
            $parcel->update(['departure_id' => $departure->id, 'status' => 'enregistre']);

            return $parcel->fresh(['departure', 'route', 'destinationStop']);
        });
    }

    /**
     * @throws \RuntimeException si le colis n'est plus en attente d'arrivée
     */
    public function scanArrival(string $trackingNumber, int $userId): Parcel
    {
        $parcel = Parcel::where('tracking_number', $trackingNumber)->firstOrFail();

        if (!$parcel->isPending()) {
            throw new \RuntimeException("Ce colis n'est plus en transit (statut: {$parcel->status})");
        }

        $parcel->update(['status' => 'arrive', 'arrived_at' => now()]);

        // Notifie l'agent qui a enregistré le colis (confirmation qu'il est
        // bien arrivé) + les managers (supervision) — pas de notification
        // client possible ici, aucun canal SMS/email n'est branché (voir
        // NotificationService/LogChannel).
        $recipientIds = array_unique(array_filter([
            $parcel->registered_by,
            ...User::where('role', Role::MANAGER->value)->pluck('id')->all(),
        ]));
        if ($recipientIds) {
            $this->notifications->notify(
                $recipientIds,
                'parcel.arrived',
                'Colis arrivé',
                "Colis {$parcel->tracking_number} arrivé — prêt pour le retrait ({$parcel->recipient_name})",
            );
        }

        return $parcel->fresh();
    }

    /**
     * Remet le colis au destinataire — vérifie le code de retrait (secret
     * partagé qui remplace la vérification d'identité) et encaisse le port
     * dû s'il n'a pas déjà été payé à l'enregistrement.
     *
     * @throws \RuntimeException si le colis n'est pas arrivé ou si le code est incorrect
     */
    public function release(Parcel $parcel, string $providedCode, int $releasedBy): Parcel
    {
        if (!$parcel->canBeReleased()) {
            throw new \RuntimeException("Ce colis n'est pas prêt pour le retrait (statut: {$parcel->status})");
        }

        if ($providedCode !== $parcel->pickup_code) {
            throw new \RuntimeException('Code de retrait incorrect');
        }

        return DB::transaction(function () use ($parcel, $releasedBy) {
            if ($parcel->payment_responsibility === 'destinataire' && $parcel->payment_status === 'pending') {
                $entry = $this->accounting->post(
                    journalCode: 'VE',
                    label: "Fret {$parcel->tracking_number} — encaissé au retrait (port dû)",
                    lines: [
                        ['account' => '571', 'debit' => (float) $parcel->total_fee_fcfa],
                        ['account' => '7071', 'credit' => (float) $parcel->total_fee_fcfa],
                    ],
                    source: $parcel,
                    userId: $releasedBy,
                );
                $parcel->update(['payment_status' => 'paid', 'accounting_entry_id' => $entry->id]);
            }

            $parcel->update([
                'status'      => 'retire',
                'released_by' => $releasedBy,
                'released_at' => now(),
            ]);

            return $parcel->fresh();
        });
    }

    /**
     * Annule un colis avant que son départ ne soit parti — libère la capacité
     * fret réservée (si un départ était déjà affecté) et contre-passe
     * l'écriture comptable si déjà payé (port payé). Un colis 'a_affecter'
     * (pas encore de départ, donc pas encore de capacité réservée) est
     * toujours annulable.
     *
     * @throws \RuntimeException si le colis n'est plus annulable
     */
    public function cancel(Parcel $parcel, string $reason): Parcel
    {
        $parcel->loadMissing('departure');

        $departureStillOpen = !$parcel->departure || in_array($parcel->departure->status, ['scheduled', 'boarding'], true);
        if (!in_array($parcel->status, ['enregistre', 'a_affecter'], true) || !$departureStillOpen) {
            throw new \RuntimeException('Ce colis ne peut plus être annulé (départ déjà en cours ou colis déjà traité)');
        }

        return DB::transaction(function () use ($parcel, $reason) {
            if ($parcel->departure_id) {
                Departure::where('id', $parcel->departure_id)->decrement('cargo_used_kg', (float) $parcel->weight_kg);
            }

            if ($parcel->payment_status === 'paid') {
                $this->accounting->post(
                    journalCode: 'VE',
                    label: "Annulation fret {$parcel->tracking_number} — {$reason}",
                    lines: [
                        ['account' => '7071', 'debit' => (float) $parcel->total_fee_fcfa],
                        ['account' => '571', 'credit' => (float) $parcel->total_fee_fcfa],
                    ],
                    source: $parcel,
                );
            }

            $parcel->update(['status' => 'annule', 'exception_reason' => $reason]);

            return $parcel->fresh();
        });
    }

    /**
     * Marque un colis perdu ou retourné (non réclamé) — manager uniquement.
     * Pas de contre-passation automatique : si le port était payé, la
     * recette de transport reste acquise (service presté), le risque étant
     * couvert par la prime d'assurance encaissée séparément.
     *
     * @throws \RuntimeException si le statut cible n'est pas une exception valide
     */
    public function markException(Parcel $parcel, string $status, string $reason, ?int $userId = null): Parcel
    {
        if (!in_array($status, ['retourne', 'perdu'], true)) {
            throw new \RuntimeException("Statut d'exception invalide");
        }

        $parcel->update([
            'status'           => $status,
            'exception_reason' => $reason,
            'returned_at'      => $status === 'retourne' ? now() : $parcel->returned_at,
        ]);

        $this->activityLogger->log(
            'parcel.exception',
            $parcel,
            "Colis {$parcel->tracking_number} marqué {$status} — {$reason}",
            userId: $userId,
        );

        return $parcel->fresh();
    }

    // Le suffixe aléatoire (36^6 combinaisons) est nécessaire : /v1/colis/track/{tracking_number}
    // est un endpoint public sans mot de passe (voir routes/api.php), donc le
    // tracking_number EST le seul secret protégeant les données du client
    // (noms, téléphone partiel, statut...). Un format strictement séquentiel
    // (COL-2026-000001, 000002, ...) serait énumérable en quelques heures.
    private function nextTrackingNumber(): string
    {
        $year  = (int) now()->year;
        $count = Parcel::whereYear('registered_at', $year)->count();

        return sprintf('COL-%d-%06d-%s', $year, $count + 1, Str::upper(Str::random(6)));
    }

    private function generatePickupCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * @throws \RuntimeException si le véhicule n'a pas de capacité fret ou si elle est dépassée
     */
    private function assertCargoCapacity(Departure $departure, float $weight, bool $dispatchAlert = true): void
    {
        if ($departure->cargo_capacity_kg === null) {
            throw new \RuntimeException("Ce véhicule n'a pas de capacité fret configurée — contactez un manager.");
        }

        $newUsed = (float) $departure->cargo_used_kg + $weight;

        if ($newUsed > (float) $departure->cargo_capacity_kg) {
            if ($dispatchAlert) {
                $this->alertDispatcher->create(
                    type:     'cargo_overflow',
                    severity: 'warning',
                    entity:   $departure,
                    message:  "Capacité fret dépassée sur le départ #{$departure->id} — enregistrement refusé",
                    metadata: [
                        'requested_kg' => $weight,
                        'available_kg' => (float) $departure->cargo_capacity_kg - (float) $departure->cargo_used_kg,
                    ],
                );
            }
            throw new \RuntimeException('Capacité fret insuffisante sur ce départ');
        }
    }
}
