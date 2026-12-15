<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Canal de registro del colaborador y lista del gerente en el kiosco.
 *
 *  - `employees.attendance_channel`: `kiosk` cuando el colaborador NO acepta usar su
 *    teléfono (convenio de registro): sólo marca en el kiosco de la sucursal. `null`
 *    = sin restricción (app o kiosco). Cada cambio queda en la bitácora.
 *  - `kiosk_roll_calls`: constancia append-only de cada marcaje registrado por un
 *    gerente en el kiosco (quién, a quién, cuándo y el aviso de responsabilidad
 *    aceptado). Triggers de BD rechazan UPDATE/DELETE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('attendance_channel', 10)->nullable()->after('status')->comment('null|kiosk');
            $table->timestamp('attendance_channel_changed_at')->nullable()->after('attendance_channel');
            $table->foreignId('attendance_channel_changed_by')->nullable()->after('attendance_channel_changed_at')->constrained('users')->nullOnDelete();
            $table->string('attendance_channel_reason', 255)->nullable()->after('attendance_channel_changed_by');
        });

        Schema::create('kiosk_roll_calls', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('kiosk_id')->constrained('kiosks')->restrictOnDelete();
            $table->foreignId('punch_id')->unique()->constrained('attendance_punches')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('manager_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('manager_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('notice_document_id')->nullable()->constrained('policy_documents')->restrictOnDelete();
            $table->text('notice_text');
            $table->char('notice_sha256', 64);
            $table->timestamp('accepted_at', 6);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->char('hash', 64);
            $table->timestamp('created_at', 6);
            $table->index(['organization_id', 'employee_id']);
            $table->index(['organization_id', 'manager_user_id']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS kiosk_roll_calls_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS kiosk_roll_calls_no_delete');
            DB::unprepared("CREATE TRIGGER kiosk_roll_calls_no_update BEFORE UPDATE ON kiosk_roll_calls FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Registro inmutable: kiosk_roll_calls no admite UPDATE'");
            DB::unprepared("CREATE TRIGGER kiosk_roll_calls_no_delete BEFORE DELETE ON kiosk_roll_calls FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Registro inmutable: kiosk_roll_calls no admite DELETE'");
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS kiosk_roll_calls_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS kiosk_roll_calls_no_delete');
        }
        Schema::dropIfExists('kiosk_roll_calls');

        Schema::table('employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('attendance_channel_changed_by');
            $table->dropColumn(['attendance_channel', 'attendance_channel_changed_at', 'attendance_channel_reason']);
        });
    }
};
