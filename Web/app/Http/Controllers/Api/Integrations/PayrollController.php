<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Domain\Reports\Noi\NoiExport;
use App\Domain\Reports\ReportParameters;
use App\Models\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /nomina/noi?desde=&hasta=&branch_code= (`payroll:read`): movimientos para NOI
 * (faltas, incidencias, vacaciones y horas extra autorizadas) con la misma fuente que
 * el reporte «Nómina NOI». Cantidades como texto decimal; minutos enteros. Se audita.
 */
final class PayrollController extends IntegrationApiController
{
    public function noi(Request $request, NoiExport $noi): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $request->validate(['branch_code' => ['nullable', 'string', 'max:60']]);
        $branchId = $request->filled('branch_code')
            ? (Branch::query()->where('code', (string) $request->query('branch_code'))->value('id') ?? abort(404))
            : null;

        $parameters = ReportParameters::fromArray([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'branch_id' => $branchId,
        ], $this->timezone());

        $rows = [];
        foreach ($noi->rows($parameters, $this->user($request)) as $row) {
            $rows[] = array_filter($row, fn ($key) => ! str_starts_with((string) $key, '_'), ARRAY_FILTER_USE_KEY);
        }

        $this->audit($request, 'integration.payroll_exported', 'Exportación NOI por API', [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'branch_id' => $branchId,
            'rows' => count($rows),
        ]);

        return response()->json(['data' => $rows, 'meta' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'count' => count($rows)]]);
    }
}
