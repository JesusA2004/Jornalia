<?php

namespace App\Domain\Reports\Rendering;

use App\Domain\Reports\Builders\AttendanceRecords;
use App\Domain\Reports\Dataset\ReportHeader;
use App\Domain\Reports\ReportParameters;
use Barryvdh\DomPDF\Facade\Pdf;
use DOMElement;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Dompdf\Frame;

/**
 * PDF del «Registro de asistencia»: carta vertical, una o más páginas por
 * colaborador. El pie de cada página lleva el nombre del colaborador y su
 * paginación propia («1/2»), calculada al terminar de dibujar el documento.
 */
final class AttendanceRecordPdf
{
    /** Leyenda de conformidad del registro (texto del formato de RH). */
    public const LEGEND = 'Al firmar este documento el empleado declara estar conforme con la información en él presentada, no existiendo adeudo alguno y no se reserva reclamación. Así mismo, no me corresponde pago por tiempo extraordinario.';

    /**
     * @param  list<array<string, mixed>>  $records  tarjetas de AttendanceRecords::records()
     */
    public function render(array $records, ReportHeader $header, ReportParameters $params, string $path): void
    {
        $current = (string) ini_get('memory_limit');
        if ($current !== '-1' && (int) $current < 512 && str_ends_with(strtoupper($current), 'M')) {
            ini_set('memory_limit', '512M');
        }

        $pdf = Pdf::loadView('reports.attendance-record', [
            'records' => $records,
            'header' => $header,
            'logo' => $header->systemLogoDataUri(),
            'range' => AttendanceRecords::longDate($params->from).' - '.AttendanceRecords::longDate($params->to),
            'legend' => self::LEGEND,
        ])->setPaper('letter', 'portrait');

        // Página donde empieza cada tarjeta (marcada con data-record en la vista).
        $starts = [];
        $dompdf = $pdf->getDomPDF();
        $dompdf->setCallbacks([
            ['event' => 'begin_frame', 'f' => function (Frame $frame, Canvas $canvas) use (&$starts) {
                $node = $frame->get_node();
                if ($node instanceof DOMElement && $node->hasAttribute('data-record')) {
                    $index = (int) $node->getAttribute('data-record');
                    $starts[$index] ??= $canvas->get_page_number();
                }
            }],
            ['event' => 'end_document', 'f' => function (int $page, int $count, Canvas $canvas, FontMetrics $metrics) use (&$starts, $records) {
                $index = null;
                foreach ($starts as $i => $start) {
                    if ($start <= $page) {
                        $index = $i;
                    }
                }
                if ($index === null || ! isset($records[$index])) {
                    return;
                }
                $next = $count + 1;
                foreach ($starts as $start) {
                    if ($start > $starts[$index] && $start < $next) {
                        $next = $start;
                    }
                }
                $font = $metrics->getFont('DejaVu Sans');
                $size = 6.2;
                $paging = ($page - $starts[$index] + 1).'/'.($next - $starts[$index]);
                $name = (string) $records[$index]['employee_name'];
                $right = $canvas->get_width() - 29;
                $y = $canvas->get_height() - 30;
                $canvas->text($right - $metrics->getTextWidth($paging, $font, $size), $y, $paging, $font, $size, [0, 0, 0]);
                $canvas->text($right - 26 - $metrics->getTextWidth($name, $font, $size), $y, $name, $font, $size, [0, 0, 0]);
            }],
        ]);

        file_put_contents($path, $pdf->output());
    }
}
