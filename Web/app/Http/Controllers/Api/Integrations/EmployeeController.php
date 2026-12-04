<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Domain\Integrations\Clients\ApiEmployeeLoader;
use App\Enums\EmployeeStatus;
use App\Http\Resources\Integrations\EmployeeResource;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Colaboradores: consulta (`employees:read`, identificadores con `employees:sensitive`)
 * y carga por lote o individual (`employees:write`). Nunca hay borrado: la baja es lógica.
 */
final class EmployeeController extends IntegrationApiController
{
    /**
     * GET /colaboradores?status=&branch_code=&updated_since=&include=sensitive&per_page=&cursor=
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::enum(EmployeeStatus::class)],
            'branch_code' => ['nullable', 'string', 'max:60'],
        ]);
        $since = $this->updatedSince($request);

        $query = $this->scope()->employees($this->user($request))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($since, fn ($q) => $q->where('employees.updated_at', '>=', $since))
            ->orderBy('id');

        if ($request->filled('branch_code')) {
            $branchId = Branch::query()->where('code', (string) $request->query('branch_code'))->value('id') ?? 0;
            $today = CarbonImmutable::now($this->timezone())->toDateString();
            $query->whereIn('employees.id', fn ($sub) => $sub->select('em.employee_id')
                ->from('employment_assignments as ea')
                ->join('employments as em', 'em.id', '=', 'ea.employment_id')
                ->where('ea.branch_id', $branchId)
                ->whereDate('ea.effective_from', '<=', $today)
                ->where(fn ($w) => $w->whereNull('ea.effective_to')->orWhereDate('ea.effective_to', '>=', $today)));
        }

        $page = $query->cursorPaginate($this->perPage($request));
        $employees = collect($page->items());
        $this->attachAssignments($employees);
        $this->sensitive($request, $employees);

        return $this->cursor($request, $page, EmployeeResource::class);
    }

    /**
     * GET /colaboradores/{numero}
     */
    public function show(Request $request, string $number): JsonResponse
    {
        $employee = $this->employeeByNumber($request, $number);
        $this->attachAssignments(collect([$employee]));
        $this->sensitive($request, collect([$employee]));

        return response()->json(['data' => EmployeeResource::make($employee)->resolve($request)]);
    }

    /**
     * POST /colaboradores — lote `{ "employees": [ {...}, ... ] }` con resultado por registro.
     */
    public function store(Request $request, ApiEmployeeLoader $loader): JsonResponse
    {
        $max = (int) config('integrations.employees_batch_max', 200);
        $request->validate([
            'employees' => ['required', 'array', 'min:1', "max:{$max}"],
            'employees.*' => ['array'],
        ]);
        /** @var list<array<string, mixed>> $records */
        $records = array_values((array) $request->input('employees'));
        $result = $loader->load($this->client($request), $this->user($request), $records);

        return response()->json(['data' => $result['results'], 'meta' => ['summary' => $result['summary']]]);
    }

    /**
     * PUT /colaboradores/{numero} — alta o actualización de un colaborador (o baja con action=terminate).
     */
    public function update(Request $request, string $number, ApiEmployeeLoader $loader): JsonResponse
    {
        $record = ['employee_number' => $number] + $request->except('employee_number');
        $result = $loader->load($this->client($request), $this->user($request), [$record]);
        $row = $result['results'][0];

        $status = match ($row['status']) {
            'error' => ($row['code'] ?? '') === 'not_found' ? 404 : 422,
            'created' => 201,
            default => 200,
        };
        if ($row['status'] === 'error') {
            return response()->json(['message' => $row['message'], 'code' => $row['code'] ?? 'validation_failed'] + (isset($row['errors']) ? ['errors' => $row['errors']] : []), $status);
        }

        return response()->json(['data' => $row], $status);
    }

    /**
     * Asignación vigente hoy (o la última, si ya no hay vigente) con sus catálogos.
     *
     * @param  Collection<int, Employee>  $employees
     */
    private function attachAssignments(Collection $employees): void
    {
        if ($employees->isEmpty()) {
            return;
        }
        $today = CarbonImmutable::now($this->timezone())->toDateString();
        $assignments = EmploymentAssignment::query()
            ->select('employment_assignments.*', 'em.employee_id as _employee_id')
            ->join('employments as em', 'em.id', '=', 'employment_assignments.employment_id')
            ->whereIn('em.employee_id', $employees->pluck('id'))
            ->whereDate('employment_assignments.effective_from', '<=', $today)
            ->orderByDesc('employment_assignments.effective_from')->orderByDesc('employment_assignments.id')
            ->with(['employment', 'branch', 'department', 'subdepartment', 'area', 'position', 'group', 'schedule'])
            ->get()
            ->unique('_employee_id')
            ->keyBy('_employee_id');

        foreach ($employees as $employee) {
            $employee->setRelation('currentAssignment', $assignments->get($employee->id));
        }
    }

    /**
     * Identificadores oficiales: sólo con scope `employees:sensitive`, permiso vigente del
     * responsable y `?include=sensitive`. Cada consulta queda en la bitácora.
     *
     * @param  Collection<int, Employee>  $employees
     */
    private function sensitive(Request $request, Collection $employees): void
    {
        if ($request->query('include') !== 'sensitive') {
            return;
        }
        if (! $this->client($request)->hasScope('employees:sensitive') || ! $this->user($request)->can('employees.view_sensitive')) {
            abort(response()->json(['message' => 'Este sistema no tiene el permiso «employees:sensitive».', 'code' => 'insufficient_scope'], 403));
        }
        $request->attributes->set(EmployeeResource::SENSITIVE_ATTRIBUTE, true);
        $this->audit($request, 'integration.sensitive_read', 'Consulta de identificadores oficiales por API', [
            'employee_numbers' => $employees->pluck('employee_number')->take(200)->values()->all(),
            'count' => $employees->count(),
        ]);
    }
}
