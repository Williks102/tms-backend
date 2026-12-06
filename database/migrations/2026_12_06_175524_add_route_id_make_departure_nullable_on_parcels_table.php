<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Permet d'enregistrer un colis dès que la LIGNE est connue, sans attendre
// qu'un départ précis soit programmé dans le système — cas fréquent au
// guichet (le client se présente avant que l'ops ait créé le départ exact).
// route_id devient la référence stable ; departure_id reste la référence
// d'exécution, renseignée à l'enregistrement si connue, ou plus tard via
// un geste explicite d'affectation (voir ParcelService::assignDeparture).
return new class extends Migration
{
    private const OLD_STATUSES = ['enregistre', 'arrive', 'retire', 'retourne', 'perdu', 'annule'];

    // a_affecter : colis enregistré sur une ligne, pas encore associé à un
    // départ précis. Transitoire — bascule vers 'enregistre' dès
    // l'affectation (voir ParcelService::assignDeparture), jamais un état
    // terminal.
    private const NEW_STATUSES = ['a_affecter', ...self::OLD_STATUSES];

    public function up(): void
    {
        Schema::table('parcels', function (Blueprint $table) {
            $table->foreignId('route_id')->nullable()->after('departure_id')->constrained()->restrictOnDelete();
        });

        // Backfill via requêtes portables (pas de JOIN brut MySQL-only) —
        // tous les colis existants ont un departure_id, donc une route déductible.
        DB::table('parcels')->whereNotNull('departure_id')->orderBy('id')->get()->each(function ($parcel) {
            $routeId = DB::table('departures')->where('id', $parcel->departure_id)->value('route_id');
            if ($routeId) {
                DB::table('parcels')->where('id', $parcel->id)->update(['route_id' => $routeId]);
            }
        });

        Schema::table('parcels', function (Blueprint $table) {
            $table->foreignId('departure_id')->nullable()->change();
            $table->unsignedBigInteger('route_id')->nullable(false)->change();
            $table->index(['route_id', 'status']);
        });

        // Voir 2026_07_10_000003_add_cargo_overflow_type_to_system_alerts.php —
        // même garde, même raison (syntaxe Postgres uniquement, no-op sous
        // SQLite pour ne pas casser la suite de tests).
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE parcels DROP CONSTRAINT parcels_status_check');
        DB::statement(
            'ALTER TABLE parcels ADD CONSTRAINT parcels_status_check CHECK (status IN (' .
            collect(self::NEW_STATUSES)->map(fn ($s) => "'{$s}'")->implode(',') .
            '))'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE parcels DROP CONSTRAINT parcels_status_check');
            DB::statement(
                'ALTER TABLE parcels ADD CONSTRAINT parcels_status_check CHECK (status IN (' .
                collect(self::OLD_STATUSES)->map(fn ($s) => "'{$s}'")->implode(',') .
                '))'
            );
        }

        Schema::table('parcels', function (Blueprint $table) {
            $table->dropIndex(['route_id', 'status']);
            $table->foreignId('departure_id')->nullable(false)->change();
            $table->dropConstrainedForeignId('route_id');
        });
    }
};
