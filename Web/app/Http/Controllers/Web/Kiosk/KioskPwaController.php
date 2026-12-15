<?php

namespace App\Http\Controllers\Web\Kiosk;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * PWA del kiosco de sucursal: manifiesto y service worker servidos desde la raíz para
 * que su alcance sea sólo `/kiosco` (el resto del panel no se instala ni se cachea).
 * Públicos: no contienen datos; el kiosco se autentica con su propio token.
 */
class KioskPwaController extends Controller
{
    public function manifest(): JsonResponse
    {
        return response()->json([
            'id' => '/kiosco',
            'name' => 'Mr. Clock Kiosco',
            'short_name' => 'Kiosco',
            'description' => 'Registro de asistencia en sucursal.',
            'lang' => 'es-MX',
            'start_url' => '/kiosco',
            'scope' => '/kiosco',
            'display' => 'fullscreen',
            'orientation' => 'any',
            'background_color' => '#000000',
            'theme_color' => '#000000',
            'icons' => [
                ['src' => '/apple-touch-icon.png?v=mrclock2', 'sizes' => '180x180', 'type' => 'image/png'],
                ['src' => '/brand/icon-512.png?v=mrclock2', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=3600']);
    }

    /**
     * Service worker generado por vite-plugin-pwa (Workbox) en `public/build/kiosk-sw.js`.
     */
    public function serviceWorker(): Response
    {
        $path = public_path('build/kiosk-sw.js');
        abort_unless(is_file($path), 404);

        return response((string) file_get_contents($path), 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache',
            'Service-Worker-Allowed' => '/kiosco',
        ]);
    }
}
