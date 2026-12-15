<?php

namespace App\Domain\Signatures\Pdf;

use Barryvdh\DomPDF\Facade\Pdf;
use Spatie\Browsershot\Browsershot;
use Throwable;

/**
 * Convierte HTML con diseño a PDF (carta). Usa Browsershot (Chromium headless)
 * cuando está configurado y, si no está o falla, Dompdf con el mismo HTML para no
 * romper la descarga. Configuración en `config/pdf.php`.
 */
final class DesignedPdf
{
    public const ENGINE_BROWSERSHOT = 'browsershot';

    public const ENGINE_DOMPDF = 'dompdf';

    /** Motor usado en la última conversión (para pruebas y bitácora). */
    public ?string $lastEngine = null;

    public function render(string $html): string
    {
        if ($this->wantsBrowsershot()) {
            try {
                $pdf = $this->browsershot($html);
                $this->lastEngine = self::ENGINE_BROWSERSHOT;

                return $pdf;
            } catch (Throwable $e) {
                // Chromium/Node no disponibles o falló el proceso: respaldo con Dompdf.
                report($e);
            }
        }

        $this->lastEngine = self::ENGINE_DOMPDF;

        return Pdf::loadHTML($html)->setPaper('letter')->setOption('isRemoteEnabled', false)->output();
    }

    private function wantsBrowsershot(): bool
    {
        return match ((string) config('pdf.engine', 'auto')) {
            self::ENGINE_DOMPDF => false,
            self::ENGINE_BROWSERSHOT => true,
            default => (bool) config('pdf.browsershot.enabled') || filled(config('pdf.browsershot.chrome_path')),
        };
    }

    private function browsershot(string $html): string
    {
        $c = (array) config('pdf.browsershot');
        $shot = Browsershot::html($html)
            ->format('Letter')
            ->showBackground()
            ->timeout(max(10, (int) ($c['timeout'] ?? 60)));

        if (filled($c['node_binary'] ?? null)) {
            $shot->setNodeBinary((string) $c['node_binary']);
        }
        if (filled($c['npm_binary'] ?? null)) {
            $shot->setNpmBinary((string) $c['npm_binary']);
        }
        if (filled($c['chrome_path'] ?? null)) {
            $shot->setChromePath((string) $c['chrome_path']);
        }
        if (filled($c['node_modules_path'] ?? null)) {
            $shot->setNodeModulePath((string) $c['node_modules_path']);
        }
        if ((bool) ($c['no_sandbox'] ?? false)) {
            $shot->noSandbox();
        }

        return $shot->pdf();
    }
}
