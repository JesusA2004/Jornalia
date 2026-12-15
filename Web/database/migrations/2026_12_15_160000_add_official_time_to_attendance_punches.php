<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hora oficial de marcajes sin conexión (decisión del dueño, dic-2026):
 *  - `official_time`: hora oficial resuelta por OfficialTimeResolver al INSERT (en línea
 *    = recepción; sin conexión coherente y firmado = hora del dispositivo; si algo no
 *    cuadra = recepción y queda «hora por revisar»).
 *  - `device_signature`: firma HMAC enviada por el dispositivo (evidencia).
 *
 * Aditiva: la tabla es append-only (triggers bloquean UPDATE); los registros previos
 * quedan en null y se interpretan como antes (EffectiveTimeline::punchTime). No forman
 * parte del sello hash existente (la anomalía `time_under_review` sí).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->dateTime('official_time', 6)->nullable()->after('synced_at')
                ->comment('UTC — hora oficial resuelta (recepción o dispositivo si es offline coherente)');
            $table->string('device_signature', 128)->nullable()->after('signature_valid')
                ->comment('Firma HMAC del dispositivo (hex)');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_punches', function (Blueprint $table) {
            $table->dropColumn(['official_time', 'device_signature']);
        });
    }
};
