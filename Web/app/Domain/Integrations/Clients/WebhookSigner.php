<?php

namespace App\Domain\Integrations\Clients;

/**
 * Firma de webhooks salientes: HMAC-SHA256 de «{timestamp}.{cuerpo}» con el secreto
 * del cliente. Cabecera: `X-MrClock-Signature: t={timestamp},v1={hex}`.
 * El receptor debe recalcularla y rechazar marcas de tiempo de más de 5 minutos.
 */
final class WebhookSigner
{
    public const HEADER = 'X-MrClock-Signature';

    public const TOLERANCE_SECONDS = 300;

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * Verificación (la misma que debe hacer el sistema receptor).
     */
    public static function verify(string $secret, string $header, string $body, ?int $now = null): bool
    {
        $parts = [];
        foreach (explode(',', $header) as $piece) {
            [$key, $value] = array_pad(explode('=', trim($piece), 2), 2, '');
            $parts[$key] = $value;
        }
        if (! isset($parts['t'], $parts['v1']) || ! ctype_digit($parts['t'])) {
            return false;
        }
        $timestamp = (int) $parts['t'];
        if (abs(($now ?? now()->getTimestamp()) - $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$body, $secret), $parts['v1']);
    }
}
