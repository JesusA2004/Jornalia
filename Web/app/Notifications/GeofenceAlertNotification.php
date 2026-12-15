<?php

namespace App\Notifications;

use App\Domain\Notifications\NotificationCategory;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Aviso a quien tiene `alerts.geofence` (y alcance sobre el colaborador): una
 * entrada o salida se registró fuera de la geocerca de su sucursal. El marcaje
 * no se bloquea; sólo se avisa.
 */
final class GeofenceAlertNotification extends AppNotification
{
    public const KIND = 'attendance.outside_geofence';

    public function __construct(
        public readonly string $punchUuid,
        public readonly int $employeeId,
        public readonly string $employeeName,
        public readonly string $typeLabel,
        public readonly string $localTime,
        public readonly string $branchName,
        public readonly ?int $distanceMeters,
        public readonly bool $capturedOffline,
    ) {}

    public function category(): NotificationCategory
    {
        return NotificationCategory::System;
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function priority(): string
    {
        return 'high';
    }

    /**
     * @return list<string|class-string>
     */
    public function via(User $notifiable): array
    {
        $channels = parent::via($notifiable);
        if (config('mail.default') !== 'log' && config('mail.default') !== 'array' && filled($notifiable->email)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function title(User $notifiable): string
    {
        return "{$this->typeLabel} fuera de geocerca";
    }

    public function body(User $notifiable): string
    {
        $distance = $this->distanceMeters !== null ? ' a '.self::distance($this->distanceMeters) : '';
        $offline = $this->capturedOffline ? ' (sin conexión)' : '';

        return "{$this->employeeName} · {$this->localTime}{$offline} · {$this->branchName}{$distance}.";
    }

    public function data(User $notifiable): array
    {
        return [
            'punch_uuid' => $this->punchUuid,
            'employee_id' => (string) $this->employeeId,
            'distance_meters' => $this->distanceMeters !== null ? (string) $this->distanceMeters : '',
            'url' => '/cumplimiento',
        ];
    }

    protected function extraDatabase(): array
    {
        return ['url' => '/cumplimiento', 'subject' => 'punch', 'subject_id' => $this->punchUuid];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title($notifiable))
            ->greeting('Hola')
            ->line($this->title($notifiable).'.')
            ->line($this->body($notifiable))
            ->line('El marcaje quedó registrado y en revisión. Consulta el detalle en Cumplimiento.');
    }

    public static function distance(int $meters): string
    {
        return $meters >= 1000 ? number_format($meters / 1000, 1).' km' : "{$meters} m";
    }
}
