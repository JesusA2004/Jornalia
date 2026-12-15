<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de rostro desde la app del colaborador con revisión remota de RH.
 *
 * - `status` admite además `pending` (en revisión, NO se usa para verificar) y
 *   `rejected` (rechazado con motivo). `active`/`revoked` no cambian.
 * - `identity_verified_by` pasa a ser nullable: en el autorregistro lo fija quien
 *   aprueba (validación remota de identidad), nunca el propio colaborador.
 * - `review_photo`: UNA foto de frente, cifrada (cast `encrypted`), sólo para que
 *   RH compare con el expediente. Se vacía al aprobar o rechazar
 *   (`review_photo_purged_at`): el registro y la bitácora se conservan.
 * - `client_uuid`: idempotencia del envío desde la app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('face_enrollments', function (Blueprint $table) {
            $table->unsignedBigInteger('identity_verified_by')->nullable()->change();
        });

        Schema::table('face_enrollments', function (Blueprint $table) {
            $table->string('source', 10)->default('web')->after('status')->comment('web = RH en persona; app = autorregistro con revisión');
            $table->uuid('client_uuid')->nullable()->unique()->after('source');
            $table->foreignId('submitted_by')->nullable()->after('client_uuid')->constrained('users')->restrictOnDelete();
            $table->foreignId('device_id')->nullable()->after('submitted_by')->constrained('devices')->restrictOnDelete();
            $table->longText('review_photo')->nullable()->after('device_id')->comment('Cifrado (cast encrypted); se vacía al revisar');
            $table->timestamp('review_photo_purged_at')->nullable()->after('review_photo');
            $table->foreignId('reviewed_by')->nullable()->after('review_photo_purged_at')->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->string('rejection_reason', 255)->nullable()->after('reviewed_at');
        });
    }

    public function down(): void
    {
        Schema::table('face_enrollments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submitted_by');
            $table->dropConstrainedForeignId('device_id');
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropUnique(['client_uuid']);
            $table->dropColumn(['source', 'client_uuid', 'review_photo', 'review_photo_purged_at', 'reviewed_at', 'rejection_reason']);
        });

        // Sólo se restituye NOT NULL si no hay autorregistros sin verificador.
        if (! DB::table('face_enrollments')->whereNull('identity_verified_by')->exists()) {
            Schema::table('face_enrollments', function (Blueprint $table) {
                $table->unsignedBigInteger('identity_verified_by')->nullable(false)->change();
            });
        }
    }
};
