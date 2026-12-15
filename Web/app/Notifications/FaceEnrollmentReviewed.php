<?php

namespace App\Notifications;

use App\Domain\Notifications\NotificationCategory;
use App\Models\User;

/**
 * Resultado de la revisión del rostro registrado desde la app.
 * kind: `face.approved` | `face.rejected`.
 */
final class FaceEnrollmentReviewed extends AppNotification
{
    public function __construct(
        public readonly int $enrollmentId,
        public readonly string $result,
        public readonly ?string $reason = null,
    ) {}

    public function category(): NotificationCategory
    {
        return NotificationCategory::System;
    }

    public function kind(): string
    {
        return "face.{$this->result}";
    }

    public function title(User $notifiable): string
    {
        return $this->result === 'approved' ? 'Rostro aprobado' : 'Rostro rechazado';
    }

    public function body(User $notifiable): string
    {
        return $this->result === 'approved'
            ? 'Ya puedes marcar con tu rostro.'
            : 'Vuelve a registrarlo en Perfil.'.($this->reason ? " Motivo: {$this->reason}" : '');
    }

    public function data(User $notifiable): array
    {
        return ['enrollment_id' => (string) $this->enrollmentId, 'status' => $this->result];
    }
}
