<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Domain\Vacations\VacationService;
use App\Enums\ApprovalStatus;
use App\Http\Resources\Integrations\HolidayResource;
use App\Http\Resources\Integrations\VacationRequestResource;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\VacationRequest;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Días festivos (`holidays:read`) y vacaciones (`vacations:read`): saldos calculados por
 * el dominio (LFT art. 76 + política de la empresa) y solicitudes con su estado.
 */
final class CalendarController extends IntegrationApiController
{
    /**
     * GET /festivos?anio=2027 — festivos que aplican a la organización (oficiales y propios).
     */
    public function holidays(Request $request): JsonResponse
    {
        $request->validate(['anio' => ['nullable', 'integer', 'min:2000', 'max:2100']]);
        $year = (int) ($request->query('anio') ?: CarbonImmutable::now($this->timezone())->year);
        $organizationId = app(CurrentOrganization::class)->id();

        $holidays = Holiday::query()->effectiveFor($organizationId)
            ->whereYear('date', $year)
            ->orderBy('date')->orderBy('id')
            ->get();

        return response()->json(['data' => array_values(HolidayResource::collection($holidays)->resolve($request)), 'meta' => ['year' => $year]]);
    }

    /**
     * GET /vacaciones/saldos?employee_number= — saldo vigente por colaborador activo.
     */
    public function balances(Request $request, VacationService $vacations): JsonResponse
    {
        $employeeId = $this->employeeFilter($request);
        $today = CarbonImmutable::now($this->timezone())->startOfDay();
        $perPage = min($this->perPage($request), 100);

        $page = $this->scope()->employees($this->user($request))
            ->when($employeeId, fn ($q, $id) => $q->whereKey($id))
            ->where('status', 'active')
            ->orderBy('id')
            ->cursorPaginate($perPage);

        $data = collect($page->items())->map(function (Employee $e) use ($vacations, $today) {
            try {
                $balance = $vacations->balance($e, $today);
            } catch (ValidationException) {
                return null;
            }

            return ['employee_number' => $e->employee_number] + $balance;
        })->filter()->values()->all();

        return response()->json(['data' => $data, 'meta' => [
            'per_page' => $page->perPage(),
            'next_cursor' => $page->nextCursor()?->encode(),
            'prev_cursor' => $page->previousCursor()?->encode(),
        ]]);
    }

    /**
     * GET /vacaciones/solicitudes?desde=&hasta=&status=&employee_number=&updated_since=
     */
    public function requests(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', Rule::enum(ApprovalStatus::class)]]);
        $since = $this->updatedSince($request);
        $range = $request->filled('desde') || $request->filled('hasta') ? $this->range($request, 400) : null;
        $employeeId = $this->employeeFilter($request);

        $query = VacationRequest::query()
            ->with('employee:id,employee_number')
            ->when($employeeId, fn ($q, $id) => $q->where('employee_id', $id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($since, fn ($q) => $q->where('updated_at', '>=', $since))
            ->when($range, fn ($q) => $q->whereDate('starts_on', '<=', $range[1])->whereDate('ends_on', '>=', $range[0]))
            ->orderBy('id');
        $this->scope()->scopeByEmployee($query, $this->user($request));

        return $this->cursor($request, $query->cursorPaginate($this->perPage($request)), VacationRequestResource::class);
    }
}
