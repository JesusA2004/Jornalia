<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Control de firma de la «Lista semanal de asistencia» (ficha 06).
 *
 * Una fila por colaborador y semana (lunes a domingo) con el folio y el sello
 * de integridad de la última hoja generada, y el escaneo de la lista firmada
 * cuando RH la recibe. Sin borrado físico: baja lógica (SoftDeletes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('week_start');
            $table->string('folio', 40);
            $table->char('seal', 64);
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('generations')->default(1);
            $table->timestamp('generated_at');
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('report_export_id')->nullable()->constrained('report_exports')->nullOnDelete();
            $table->foreignId('signed_attachment_id')->nullable()->constrained('attachments')->nullOnDelete();
            $table->char('signed_seal', 64)->nullable();
            $table->timestamp('signed_received_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'employee_id', 'week_start'], 'attendance_sheets_employee_week_unique');
            $table->index(['organization_id', 'folio'], 'attendance_sheets_folio_index');
            $table->index(['organization_id', 'status', 'week_start'], 'attendance_sheets_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_sheets');
    }
};
