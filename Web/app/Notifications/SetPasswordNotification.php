<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Enlace para crear (cuenta nueva) o restablecer la contraseña, en español y con
 * la marca de Mr. Clock. Sustituye al aviso en inglés del framework.
 */
final class SetPasswordNotification extends ResetPassword
{
    public function toMail($notifiable): MailMessage
    {
        $url = $this->resetUrl($notifiable);
        $minutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);
        $isNew = $notifiable instanceof User && $notifiable->last_login_at === null;
        $name = $notifiable instanceof User ? trim(explode(' ', (string) $notifiable->name)[0]) : '';
        $username = $notifiable instanceof User ? $notifiable->username : null;

        $mail = (new MailMessage)
            ->subject($isNew ? 'Crea tu contraseña de Mr. Clock' : 'Restablece tu contraseña de Mr. Clock')
            ->greeting($name !== '' ? "¡Hola, {$name}!" : '¡Hola!')
            ->line($isNew
                ? 'Ya tienes acceso a Mr. Clock para registrar tu asistencia. Crea tu contraseña para entrar.'
                : 'Recibimos una solicitud para restablecer tu contraseña.')
            ->action($isNew ? 'Crear mi contraseña' : 'Restablecer contraseña', $url)
            ->line("El enlace vence en {$minutes} minutos.");

        if ($username !== null) {
            $mail->line("Tu usuario es **{$username}** (también puedes entrar con este correo).");
        }

        return $mail
            ->line($isNew ? 'Si no esperabas este correo, avísale a tu área de Recursos Humanos.' : 'Si no lo pediste, ignora este correo: tu contraseña no cambia.')
            ->salutation('Equipo Mr. Clock');
    }
}
