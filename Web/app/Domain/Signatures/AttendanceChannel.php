<?php

namespace App\Domain\Signatures;

use App\Domain\Audit\AuditLogger;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Canal de registro del colaborador (decisión del dueño, dic-2026).
 *
 * El convenio de registro electrónico es el acuerdo para usar el TELÉFONO como
 * registro de asistencia. Quien no lo acepta marca sólo en el kiosco de su sucursal:
 *  - `kiosk`: la app y la web rechazan sus marcajes en línea (`kiosk_only`); sin
 *    conexión se registran (evidencia) y RH recibe la alerta `punch_outside_kiosk`.
 *    En el kiosco no se le exige el convenio.
 *  - `null`: sin restricción.
 *
 * Lo cambia RH en el expediente o el propio colaborador al rechazar el convenio en
 * la app. Firmar el convenio vigente quita la restricción. Todo cambio se audita.
 */
final class AttendanceChannel
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Fija el canal. `$channel` = `kiosk` o `null` (sin restricción).
     *
     * @throws ValidationException
     */
    public function set(?User $by, Employee $employee, ?string $channel, ?string $reason = null): Employee
    {
        if ($channel !== null && $channel !== Employee::CHANNEL_KIOSK) {
            throw ValidationException::withMessages(['channel' => 'Canal de registro no válido.']);
        }
        if ($employee->attendance_channel === $channel) {
            return $employee;
        }

        $before = $employee->attendance_channel;
        $employee->forceFill([
            'attendance_channel' => $channel,
            'attendance_channel_changed_at' => now(),
            'attendance_channel_changed_by' => $by?->id,
            'attendance_channel_reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
        ])->save();

        $this->audit->log(
            $channel === Employee::CHANNEL_KIOSK ? 'employee.channel_kiosk' : 'employee.channel_app',
            $employee,
            $channel === Employee::CHANNEL_KIOSK
                ? 'Registro sólo en kiosco: '.$employee->fullName()
                : 'Registro desde la app habilitado: '.$employee->fullName(),
            ['reason' => $reason],
            $employee->organization_id,
            ['attendance_channel' => $before],
            ['attendance_channel' => $channel],
        );

        return $employee;
    }
}
