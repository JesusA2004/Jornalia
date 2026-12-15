<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Huella digital en el kiosco de sucursal (lector U.are.U 4500 por WebUSB).
 *
 *  - `fingerprint_enrollments`: plantillas de minucias (NUNCA imágenes) por dedo,
 *    cifradas en reposo (cast `encrypted`). 1–2 dedos activos por colaborador, 3
 *    capturas por dedo. Sin borrado físico: revocar = estatus; cancelación ARCO =
 *    vaciar `templates` (única excepción documentada, igual que la facial).
 *  - `kiosk_fingerprint_keys`: secreto del kiosco para cifrar plantillas en IndexedDB
 *    y firmar (HMAC) los marcajes sin conexión. Se entrega UNA vez por activación
 *    (`token_hash`); en BD queda cifrado para verificar las firmas.
 *  - `kiosks.fingerprint_reader`: último estado del lector reportado por el kiosco.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fingerprint_enrollments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('kiosk_id')->nullable()->constrained('kiosks')->nullOnDelete();
            // Posición del dedo (ISO/IEC 19794-2): 1 pulgar der. … 10 meñique izq.
            $table->unsignedTinyInteger('finger');
            $table->text('templates')->nullable()->comment('cifrado: JSON con las plantillas de minucias');
            $table->string('template_format', 40);
            $table->unsignedTinyInteger('capture_count');
            $table->json('quality')->nullable();
            $table->timestamp('consent_at');
            $table->foreignId('consent_document_id')->nullable()->constrained('policy_documents')->nullOnDelete();
            $table->char('consent_document_sha256', 64)->nullable();
            $table->foreignId('authorized_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 12)->default('active');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revocation_reason', 255)->nullable();
            $table->timestamp('template_erased_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'employee_id', 'status']);
            $table->index(['organization_id', 'branch_id', 'status']);
        });

        Schema::create('kiosk_fingerprint_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('kiosk_id')->constrained('kiosks')->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->text('secret')->comment('cifrado');
            $table->timestamp('issued_at');
            $table->timestamps();
            $table->index(['kiosk_id', 'issued_at']);
        });

        Schema::table('kiosks', function (Blueprint $table) {
            $table->json('fingerprint_reader')->nullable()->after('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::table('kiosks', function (Blueprint $table) {
            $table->dropColumn('fingerprint_reader');
        });
        Schema::dropIfExists('kiosk_fingerprint_keys');
        Schema::dropIfExists('fingerprint_enrollments');
    }
};
