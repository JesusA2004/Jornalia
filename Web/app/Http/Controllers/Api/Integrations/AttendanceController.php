<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Enums\WorkdayStatus;
use App\Http\Resources\Integrations\PunchResource;
use App\Http\Resources\Integrations\WorkdayResource;
use App\Models\Employee;
use App\Models\Punch;
use App\Models\WorkdaySummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Asistencia de sólo lectura: jornadas calculadas y resumen (`attendance:read`) y
 * marcajes originales (`punches:read`). No existe ningún endpoint para crear,
 * editar ni borrar marcajes: son append-only (AGENTS.md regla 1).
 */
final class AttendanceController extends IntegrationApiController
{
    /**
     * GET /jornadas?desde=&hasta=&employee_number=&status=
     */
    public function workdays(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $employeeId = $this->employeeFilter($request);

        $query = WorkdaySummary::query()
            ->with(['employee:id,employee_number', 'branch:id,code,name', 'schedule:id,code,name'])
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->when($employeeId, fn ($q, $id) => $q->where('employee_id', $id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->orderBy('id');
        $this->scope()->scopeByEmployee($query, $this->user($request));

        return $this->cursor($request, $query->cursorPaginate($this->perPage($request)), WorkdayResource::class);
    }

    /**
     * GET /jornadas/resumen?desde=&hasta=&employee_number= — totales por colaborador en el periodo.
     */
    public function summary(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request, 400);
        $employeeId = $this->employeeFilter($request);

        $employees = $this->scope()->employees($this->user($request))
            ->when($employeeId, fn ($q, $id) => $q->whereKey($id))
            ->whereIn('id', WorkdaySummary::query()->select('employee_id')->whereDate('date', '>=', $from)->whereDate('date', '<=', $to))
            ->orderBy('id')
            ->cursorPaginate($this->perPage($request), ['id', 'employee_number']);

        $ids = collect($employees->items())->pluck('id');
        $absent = WorkdayStatus::Absent->value;
        $totals = WorkdaySummary::query()
            ->whereIn('employee_id', $ids)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->groupBy('employee_id')
            ->select('employee_id')
            ->selectRaw('COUNT(*) as days')
            ->selectRaw('SUM(scheduled_minutes) as scheduled_minutes, SUM(worked_minutes) as worked_minutes, SUM(break_minutes) as break_minutes')
            ->selectRaw('SUM(late_minutes) as late_minutes, SUM(early_leave_minutes) as early_leave_minutes, SUM(excess_minutes) as excess_minutes')
            ->selectRaw('SUM(CASE WHEN late_minutes > 0 AND justification IS NULL THEN 1 ELSE 0 END) as late_days')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as absent_days', [$absent])
            ->selectRaw('SUM(CASE WHEN has_rectifications = 1 THEN 1 ELSE 0 END) as rectified_days')
            ->get()->keyBy('employee_id');

        $data = collect($employees->items())->map(function (Employee $e) use ($totals, $from, $to) {
            $t = $totals->get($e->id);
            $int = fn (string $k): int => (int) ($t?->getAttribute($k) ?? 0);

            return [
                'employee_number' => $e->employee_number,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'days' => $int('days'),
                'scheduled_minutes' => $int('scheduled_minutes'),
                'worked_minutes' => $int('worked_minutes'),
                'balance_minutes' => $int('worked_minutes') - $int('scheduled_minutes'),
                'break_minutes' => $int('break_minutes'),
                'late_minutes' => $int('late_minutes'),
                'late_days' => $int('late_days'),
                'early_leave_minutes' => $int('early_leave_minutes'),
                'excess_minutes' => $int('excess_minutes'),
                'absent_days' => $int('absent_days'),
                'rectified_days' => $int('rectified_days'),
            ];
        })->values()->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'per_page' => $employees->perPage(),
                'next_cursor' => $employees->nextCursor()?->encode(),
                'prev_cursor' => $employees->previousCursor()?->encode(),
            ],
        ]);
    }

    /**
     * GET /marcajes?desde=&hasta=&employee_number= — registro original (sólo lectura).
     */
    public function punches(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $employeeId = $this->employeeFilter($request);

        $query = Punch::query()
            ->with('employee:id,employee_number')
            ->whereDate('local_date', '>=', $from)->whereDate('local_date', '<=', $to)
            ->when($employeeId, fn ($q, $id) => $q->where('employee_id', $id))
            ->orderBy('id');
        $this->scope()->scopeByEmployee($query, $this->user($request));

        return $this->cursor($request, $query->cursorPaginate($this->perPage($request)), PunchResource::class);
    }
}
