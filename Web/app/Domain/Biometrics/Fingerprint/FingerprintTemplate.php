<?php

namespace App\Domain\Biometrics\Fingerprint;

/**
 * Plantilla de minucias `mrclock-minutiae-v1` (generada en el navegador del kiosco;
 * ver resources/js/kiosk/fingerprint/template.ts). Binario en base64:
 *
 *   0..3   'MCM1'
 *   4..5   ancho (uint16 LE)      6..7  alto (uint16 LE)
 *   8      calidad global 0–100  9     reservado
 *   10..11 número de minucias N (uint16 LE)
 *   12..   N × 6 bytes: x (uint16), y (uint16), ángulo (uint8, 0–255 = 0–2π),
 *          tipo (bit 7: 1 = bifurcación) | calidad (bits 0–6)
 *
 * El servidor sólo valida la forma (no compara): la comparación 1:N ocurre en el kiosco.
 * No contiene imagen alguna de la huella.
 */
final class FingerprintTemplate
{
    public const MAGIC = 'MCM1';

    public const HEADER_BYTES = 12;

    public const MINUTIA_BYTES = 6;

    /**
     * @return array{width:int, height:int, quality:int, minutiae:int}|null
     */
    public static function inspect(string $base64): ?array
    {
        $max = (int) config('fingerprint.enrollment.max_template_bytes', 2048);
        if ($base64 === '' || strlen($base64) > (int) ceil($max * 4 / 3) + 4) {
            return null;
        }
        $bin = base64_decode($base64, true);
        if ($bin === false || strlen($bin) < self::HEADER_BYTES || substr($bin, 0, 4) !== self::MAGIC) {
            return null;
        }
        /** @var array{w:int, h:int, q:int, r:int, n:int} $head */
        $head = unpack('vw/vh/Cq/Cr/vn', substr($bin, 4, 8));
        if (strlen($bin) !== self::HEADER_BYTES + $head['n'] * self::MINUTIA_BYTES) {
            return null;
        }
        if ($head['w'] < 64 || $head['w'] > 1024 || $head['h'] < 64 || $head['h'] > 1024 || $head['q'] > 100) {
            return null;
        }
        for ($i = 0; $i < $head['n']; $i++) {
            /** @var array{x:int, y:int} $m */
            $m = unpack('vx/vy', substr($bin, self::HEADER_BYTES + $i * self::MINUTIA_BYTES, 4));
            if ($m['x'] >= $head['w'] || $m['y'] >= $head['h']) {
                return null;
            }
        }

        return ['width' => $head['w'], 'height' => $head['h'], 'quality' => $head['q'], 'minutiae' => $head['n']];
    }

    /**
     * Valida que la plantilla tenga suficientes minucias para enrolar.
     */
    public static function acceptable(string $base64): bool
    {
        $info = self::inspect($base64);

        return $info !== null
            && $info['minutiae'] >= (int) config('fingerprint.enrollment.min_minutiae', 12)
            && $info['minutiae'] <= (int) config('fingerprint.enrollment.max_minutiae', 150);
    }
}
