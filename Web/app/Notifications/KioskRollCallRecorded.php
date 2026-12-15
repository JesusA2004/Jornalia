<?php

namespace App\Notifications;

use App\Domain\Notifications\NotificationCategory;
use App\Models\User;

/**
 * Aviso de un marcaje registrado por el gerente en el kiosco (lista del gerente):
 * al colaborador y a RH.
 */
final class KioskRollCallRecorded extends AppNotification
{
    public function __construct(
        public readonly string $punchUuid,
        public readonly string $typeLabel,
        public readonly string $employeeName,
        public readonly string $managerName,
        public readonly string $time,
        public readonly bool $toEmployee,
    ) {}

    public function category(): NotificationCategory
    {
        return NotificationCategory::Attendance;
    }

    public function kind(): string
    {
        return 'attendance.roll_call';
    }

    public function priority(): string
    {
        return 'high';
    }

    public function title(User $notifiable): string
    {
        return $this->toEmployee ? 'Tu asistencia la registró tu gerente' : 'Asistencia registrada por gerente';
    }

    public function body(User $notifiable): string
    {
        return $this->toEmployee
            ? "{$this->managerName} registró tu {$this->typeLabel} a las {$this->time} en el kiosco. Si no estabas presente, avisa a RH."
            : "{$this->managerName} registró la {$this->typeLabel} de {$this->employeeName} a las {$this->time} en el kiosco.";
    }

    public function data(User $notifiable): array
    {
        return ['type' => 'roll_call', 'punch_id' => $this->punchUuid];
    }
}
