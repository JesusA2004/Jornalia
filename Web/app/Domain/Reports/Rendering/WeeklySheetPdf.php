<?php

namespace App\Domain\Reports\Rendering;

use App\Domain\Reports\Dataset\ReportHeader;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * PDF de la «Lista semanal de asistencia» (ficha 06): una hoja carta
 * horizontal por colaborador y semana, en un solo archivo (lote por sucursal
 * o para todo el personal).
 */
final class WeeklySheetPdf
{
    /**
     * @param  list<array<string, mixed>>  $sheets  hojas de WeeklySheets::sheets()
     */
    public function render(array $sheets, ReportHeader $header, string $path): void
    {
        $current = (string) ini_get('memory_limit');
        if ($current !== '-1' && (int) $current < 512 && str_ends_with(strtoupper($current), 'M')) {
            ini_set('memory_limit', '512M');
        }

        $pdf = Pdf::loadView('reports.weekly-sheet', [
            'sheets' => $sheets,
            'header' => $header,
            'logo' => $header->logoDataUri(),
            'systemLogo' => $header->systemLogoDataUri(),
            'generatedAt' => now()->setTimezone($header->timezone)->format('d/m/Y H:i'),
        ])->setPaper('letter', 'landscape');

        file_put_contents($path, $pdf->output());
    }
}
