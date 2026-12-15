<?php

namespace App\Domain\Biometrics\Fingerprint;

use App\Domain\Attendance\AttendanceException;
use App\Domain\Audit\AuditLogger;
use App\Models\Kiosk;
use App\Models\KioskFingerprintKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Secreto del kiosco para la huella sin conexión.
 *
 *  - Se entrega UNA sola vez por activación (ligado al hash del token vigente). El
 *    kiosco lo importa de inmediato en Web Crypto como clave no exportable (HKDF →
 *    AES-GCM para las plantillas en IndexedDB y HMAC-SHA256 para firmar marcajes) y
 *    descarta el valor en claro.
 *  - Revocar o reactivar el kiosco cambia el token: el secreto anterior deja de valer
 *    y el kiosco debe pedir uno nuevo (las plantillas locales quedan ilegibles).
 *
 * Firma: HMAC-SHA256 con la subclave HKDF("mrclock-kiosk-hmac") sobre
 * `client_uuid|type|device_time|enrollment_uuid|kiosk_uuid|score`.
 */
final class KioskFingerprintKeys
{
    public const HKDF_INFO_HMAC = 'mrclock-kiosk-hmac';

    public const HKDF_INFO_STORE = 'mrclock-kiosk-store';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{secret: string, key_id: int, issued_at: string}
     */
    public function provision(Kiosk $kiosk): array
    {
        $tokenHash = (string) $kiosk->token_hash;
        if ($tokenHash === '' || ! $kiosk->isActive()) {
            throw new AttendanceException('kiosk_unauthenticated', 'Kiosco no activado o revocado.', 401);
        }

        return DB::transaction(function () use ($kiosk, $tokenHash) {
            $exists = KioskFingerprintKey::query()->withoutGlobalScopes()->where('token_hash', $tokenHash)->lockForUpdate()->exists();
            if ($exists) {
                // Ya se entregó para esta activación: nunca se reenvía.
                throw new AttendanceException('fingerprint_key_already_issued', 'La clave de este kiosco ya se entregó. Activa el kiosco de nuevo para generar otra.', 409);
            }

            $secret = base64_encode(random_bytes(32));
            $key = KioskFingerprintKey::query()->create([
                'organization_id' => $kiosk->organization_id,
                'kiosk_id' => $kiosk->id,
                'token_hash' => $tokenHash,
                'secret' => $secret,
                'issued_at' => now(),
            ]);
            $this->audit->log('kiosk.fingerprint_key_issued', $kiosk, "Clave de huella entregada al kiosco: {$kiosk->name}", ['key_id' => $key->id], $kiosk->organization_id);

            return ['secret' => $secret, 'key_id' => $key->id, 'issued_at' => $key->issued_at->toIso8601String()];
        });
    }

    public function current(Kiosk $kiosk): ?KioskFingerprintKey
    {
        if ($kiosk->token_hash === null) {
            return null;
        }

        return KioskFingerprintKey::query()->withoutGlobalScopes()
            ->where('kiosk_id', $kiosk->id)
            ->where('token_hash', $kiosk->token_hash)
            ->first();
    }

    public static function canonical(string $clientUuid, string $type, string $deviceTime, string $enrollmentUuid, string $kioskUuid, int $score): string
    {
        return implode('|', [$clientUuid, $type, $deviceTime, $enrollmentUuid, $kioskUuid, (string) $score]);
    }

    /**
     * Subclave HKDF-SHA256 (misma derivación que Web Crypto en el kiosco: sal vacía).
     */
    public static function derive(string $secretBase64, string $info): string
    {
        return hash_hkdf('sha256', (string) base64_decode($secretBase64, true), 32, $info, '');
    }

    public static function sign(string $secretBase64, string $canonical): string
    {
        return hash_hmac('sha256', $canonical, self::derive($secretBase64, self::HKDF_INFO_HMAC));
    }

    /**
     * Verifica la firma con la clave vigente o, para lo capturado sin conexión ANTES de la
     * activación actual (cola pendiente al reactivar el kiosco), con la clave de la
     * activación anterior en la que se capturó.
     */
    public function verify(Kiosk $kiosk, string $canonical, string $signature, ?CarbonImmutable $deviceTime = null): bool
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $signature)) {
            return false;
        }
        $current = $this->current($kiosk);
        if ($current !== null && hash_equals(self::sign($current->secret, $canonical), $signature)) {
            return true;
        }
        if ($deviceTime === null || $kiosk->activated_at === null || $deviceTime->gte($kiosk->activated_at)) {
            return false;
        }

        $previous = KioskFingerprintKey::query()->withoutGlobalScopes()
            ->where('kiosk_id', $kiosk->id)
            ->when($current !== null, fn ($q) => $q->whereKeyNot($current->id))
            ->where('issued_at', '<=', $deviceTime)
            ->orderByDesc('issued_at')
            ->first();

        return $previous !== null && hash_equals(self::sign($previous->secret, $canonical), $signature);
    }
}
