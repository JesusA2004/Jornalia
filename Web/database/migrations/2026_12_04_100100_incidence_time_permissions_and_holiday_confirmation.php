<?php

use App\Domain\Incidences\IncidenceCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correcciones de RH (fichas 01, 02 y 07):
 *
 *  - Permisos por hora (llegar tarde / salir temprano): la hora autorizada queda en
 *    la incidencia y sólo cambia el resultado del día («Retardo justificado»); el
 *    marcaje original nunca se modifica.
 *  - Persona que autoriza (catálogo de usuarios con permiso de autorizar).
 *  - Justificante descrito por tipo (configurable por RH) y tope de días por tipo
 *    (falta por sanción: 8 días, LFT art. 423 fr. X).
 *  - Resultado justificado en la proyección diaria.
 *  - Festivos «Por confirmar» (p. ej. jornada electoral aún no publicada).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incidence_types', function (Blueprint $table) {
            $table->string('time_window', 12)->nullable()->after('omission_punch_type')
                ->comment('arrival|departure|both: permiso por hora (no es día completo)');
            $table->unsignedSmallInteger('max_days')->nullable()->after('time_window')->comment('Tope de días por registro');
            $table->string('evidence_description', 255)->nullable()->after('evidence_kind')
                ->comment('Justificante que se pide al capturar (configurable por RH)');
        });

        Schema::table('incidences', function (Blueprint $table) {
            $table->time('authorized_arrival')->nullable()->after('minutes')->comment('Hora autorizada de llegada (hora local)');
            $table->time('authorized_departure')->nullable()->after('authorized_arrival')->comment('Hora autorizada de salida (hora local)');
            $table->foreignId('authorizer_user_id')->nullable()->after('requested_by')->constrained('users')->nullOnDelete();
        });

        Schema::table('workday_summaries', function (Blueprint $table) {
            $table->string('justification', 16)->nullable()->after('status')
                ->comment('late|early|late_early: retardo o salida anticipada justificados por permiso');
            $table->unsignedBigInteger('justified_incidence_id')->nullable()->after('justification');
        });

        Schema::table('holidays', function (Blueprint $table) {
            $table->boolean('pending_confirmation')->default(false)->after('is_mandatory_rest')
                ->comment('Por confirmar: no se aplica en el cálculo hasta su publicación oficial');
        });

        IncidenceCatalog::syncAllOrganizations();
    }

    public function down(): void
    {
        Schema::table('holidays', function (Blueprint $table) {
            $table->dropColumn('pending_confirmation');
        });
        Schema::table('workday_summaries', function (Blueprint $table) {
            $table->dropColumn(['justification', 'justified_incidence_id']);
        });
        Schema::table('incidences', function (Blueprint $table) {
            $table->dropConstrainedForeignId('authorizer_user_id');
            $table->dropColumn(['authorized_arrival', 'authorized_departure']);
        });
        Schema::table('incidence_types', function (Blueprint $table) {
            $table->dropColumn(['time_window', 'max_days', 'evidence_description']);
        });
    }
};
