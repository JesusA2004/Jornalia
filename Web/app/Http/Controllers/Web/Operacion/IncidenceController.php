<?php

namespace App\Http\Controllers\Web\Operacion;

use App\Domain\Approvals\ApprovalWorkflow;
use App\Domain\Incidences\IncidenceCatalog;
use App\Domain\Incidences\IncidenceService;
use App\Enums\ApprovalStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Operacion\Support\ApprovalPresenter;
use App\Http\Controllers\Web\Operacion\Support\OperacionScope;
use App\Http\Requests\Web\Operacion\DecisionRequest;
use App\Http\Requests\Web\Operacion\ListFiltersRequest;
use App\Http\Requests\Web\Operacion\StoreIncidenceRequest;
use App\Models\Incidence;
use App\Models\IncidenceType;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Incidencias (permisos, faltas, incapacidades…). No alteran marcajes: al
 * aprobarse, el dominio recalcula la proyección diaria de cada día afectado.
 */
final class IncidenceController extends Controller
{
    /** Alias en español del parámetro `kind` del prellenado. */
    public const KIND_ALIASES = [
        'incapacidad' => 'disability',
        'permiso' => 'permission',
        'falta_justificada' => 'justified_absence',
        'falta_sancion' => 'sanction',
        'omision' => 'omission',
    ];

    public const CATEGORIES = [
        'absence' => 'Ausencia',
        'leave' => 'Permiso',
        'disability' => 'Incapacidad',
        'vacation' => 'Vacaciones',
        'time' => 'Tiempo',
        'other' => 'Otra',
    ];

    public function __construct(
        private readonly OperacionScope $scope,
        private readonly ApprovalWorkflow $workflow,
        private readonly IncidenceService $service,
    ) {}

    public function index(ListFiltersRequest $request): Response
    {
        $user = $request->user();
        $filters = $request->filters();
        $tab = in_array($filters['tab'] ?? null, ['pendientes', 'resueltas', 'todas'], true) ? $filters['tab'] : 'pendientes';
        $typeId = (int) $request->query('type_id', 0) ?: null;

        $query = Incidence::query()->with(['type', 'requestedBy:id,name', 'reviewedBy:id,name', 'cancelledBy:id,name'])->withCount('attachments')
            ->when($tab === 'pendientes', fn ($q) => $q->where('status', ApprovalStatus::Pending))
            ->when($tab === 'resueltas', fn ($q) => $q->where('status', '!=', ApprovalStatus::Pending))
            ->when(isset($filters['status']) && $tab !== 'pendientes', fn ($q) => $q->where('status', $filters['status']))
            ->when($typeId, fn ($q) => $q->where('incidence_type_id', $typeId))
            ->when(isset($filters['from']), fn ($q) => $q->whereDate('ends_on', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($q) => $q->whereDate('starts_on', '<=', $filters['to']));
        $this->scope->apply($query, $user, $filters);

        $base = Incidence::query();
        $this->scope->apply($base, $user, []);
        $pending = (clone $base)->where('status', ApprovalStatus::Pending)->count();
        $all = (clone $base)->count();

        [$column, $direction] = $request->sorting(['created_at' => 'created_at', 'starts_on' => 'starts_on'], 'created_at', $tab === 'pendientes' ? 'asc' : 'desc');
        $page = $query->orderBy($column, $direction)->paginate($request->perPage(15))->withQueryString();
        $cards = $this->scope->employeeCards($page->getCollection()->pluck('employee_id'));
        $page->through(fn (Incidence $i) => $this->row($i, $cards[$i->employee_id] ?? null, $user));

        return Inertia::render('incidencias/Index', [
            'tab' => $tab,
            'incidences' => $page,
            'counts' => ['pending' => $pending, 'resolved' => $all - $pending, 'all' => $all],
            'filters' => [
                'search' => $filters['search'] ?? '',
                'branch_id' => isset($filters['branch_id']) ? (string) $filters['branch_id'] : null,
                'department_id' => isset($filters['department_id']) ? (string) $filters['department_id'] : null,
                'employee_id' => isset($filters['employee_id']) ? (string) $filters['employee_id'] : null,
                'status' => $filters['status'] ?? null,
                'type_id' => $typeId ? (string) $typeId : null,
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
            ],
            'options' => [
                'branches' => $this->scope->branchOptions($user),
                'departments' => $this->scope->departmentOptions(),
                'employees' => $this->scope->employeeOptions($user),
                'types' => $this->types(),
                'statuses' => ApprovalStatus::options(),
            ],
            'evidence_kinds' => IncidenceCatalog::EVIDENCE_KINDS,
            'can' => ['create' => $user->can('incidences.create')],
            'timezone' => $this->scope->timezone(),
            // Formulario «Nueva incidencia» (fichas 01 y 02): sólo si puede registrar.
            'form' => $user->can('incidences.create') ? Inertia::defer(fn () => [
                'employees' => $this->formEmployees($user),
                'authorizers' => $this->service->authorizerOptions($user, (int) app(CurrentOrganization::class)->id()),
                'groups' => array_map(fn ($value, $label) => ['value' => $value, 'label' => $label], array_keys(IncidenceCatalog::GROUPS), IncidenceCatalog::GROUPS),
                'sanction_max_days' => IncidenceCatalog::SANCTION_MAX_DAYS,
            ]) : null,
            'prefill' => $user->can('incidences.create') ? $this->prefill($request) : null,
        ]);
    }

    /**
     * Prellenado desde otras pantallas (p. ej. Asistencias › Por colaborador):
     * `?nueva=1&employee=<id>&date=YYYY-MM-DD&kind=<grupo|código>`.
     *
     * @return array{open:bool, employee_id:?string, date:?string, group:?string, type_id:?string}
     */
    private function prefill(Request $request): array
    {
        $employee = (int) $request->query('employee', 0);
        $date = (string) $request->query('date', '');
        $kind = (string) $request->query('kind', '');

        $group = self::KIND_ALIASES[$kind] ?? (array_key_exists($kind, IncidenceCatalog::GROUPS) ? $kind : null);
        $typeId = null;
        if ($group === null && ($definition = IncidenceCatalog::definition(strtoupper($kind))) !== null) {
            $group = $definition['group'];
            $typeId = IncidenceType::query()->where('active', true)->where('code', $definition['code'])->value('id');
        }

        return [
            'open' => $request->boolean('nueva'),
            'employee_id' => $employee > 0 && $this->scope->canAccessEmployee($request->user(), $employee) ? (string) $employee : null,
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) ? $date : null,
            'group' => $group,
            'type_id' => $typeId !== null ? (string) $typeId : null,
        ];
    }

    /**
     * Colaboradores activos del alcance con número, sucursal y puesto vigentes
     * («0119 · Luis Torres Mendoza · Córdoba · Gestor de crédito»).
     *
     * @return list<array<string, mixed>>
     */
    private function formEmployees(User $user): array
    {
        $options = $this->scope->employeeOptions($user, 1000);
        $cards = $this->scope->employeeCards(array_map(fn ($o) => (int) $o['value'], $options));

        return array_values(array_map(function (array $o) use ($cards) {
            $card = $cards[(int) $o['value']] ?? null;

            return [
                'value' => $o['value'],
                'name' => $o['label'],
                'number' => $o['description'],
                'branch' => $card['branch'] ?? null,
                'position' => $card['position'] ?? null,
            ];
        }, $options));
    }

    public function show(ListFiltersRequest $request, int $incidence): Response
    {
        $user = $request->user();
        $i = $this->find($user, $incidence);
        $i->load(['type', 'requestedBy:id,name', 'reviewedBy:id,name', 'cancelledBy:id,name', 'authorizer:id,name', 'attachments.uploadedBy:id,name', 'decisions.decidedBy:id,name']);

        return Inertia::render('incidencias/Show', [
            'incidence' => $this->row($i, $this->scope->employeeCards([$i->employee_id])[$i->employee_id] ?? null, $user) + [
                'reason' => $i->reason,
                'review_comment' => $i->review_comment,
                'type' => $this->typeData($i->type),
                'folio' => $i->folio,
                'cancelled_by' => $i->cancelledBy?->name,
                'cancelled_at' => OperacionScope::iso($i->cancelled_at),
                'cancellation_reason' => $i->cancellation_reason,
                'rectification_request_id' => $i->rectification_request_id,
                'external_source' => $i->external_source,
                'authorized_arrival' => $i->authorized_arrival ? substr((string) $i->authorized_arrival, 0, 5) : null,
                'authorized_departure' => $i->authorized_departure ? substr((string) $i->authorized_departure, 0, 5) : null,
                'authorizer' => $i->authorizer?->name,
            ],
            'attachments' => ApprovalPresenter::attachments($i->attachments, fn ($a) => route('incidencias.evidence', [$i->id, $a->id])),
            'decisions' => ApprovalPresenter::decisions($i->decisions),
            'levels' => ApprovalPresenter::levels($this->workflow, 'incidence', $i, $i->type?->approvalLevels()),
            'timezone' => $this->scope->timezone(),
        ]);
    }

    public function store(StoreIncidenceRequest $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();
        $employee = $this->scope->employeeOrFail($user, (int) $data['employee_id']);
        $onBehalf = $employee->user_id !== $user->id;
        abort_if($onBehalf && ! $user->can('incidences.create'), 403);

        /** @var list<UploadedFile> $files */
        $files = array_values(array_filter((array) $request->file('evidence', []), fn ($f) => $f instanceof UploadedFile));
        /** @var list<UploadedFile> $st7 */
        $st7 = array_values(array_filter((array) $request->file('st7', []), fn ($f) => $f instanceof UploadedFile));

        $created = $this->service->submit($user, $employee, [
            'incidence_type_id' => (int) $data['incidence_type_id'],
            'starts_on' => $data['starts_on'],
            'ends_on' => $data['ends_on'],
            'reason' => $data['reason'] ?? null,
            'minutes' => $data['minutes'] ?? null,
            'folio' => $data['folio'] ?? null,
            'proposed_time' => $data['proposed_time'] ?? null,
            'authorized_arrival' => $data['authorized_arrival'] ?? null,
            'authorized_departure' => $data['authorized_departure'] ?? null,
            'authorizer_user_id' => (int) $data['authorizer_user_id'],
        ], $files, $onBehalf, $st7);

        Inertia::flash('toast', ['type' => 'success', 'message' => match (true) {
            $created->rectification_request_id !== null => 'Omisión registrada: se abrió una rectificación para firma del colaborador.',
            $created->status === ApprovalStatus::Approved => 'Incidencia registrada y aplicada.',
            default => 'Incidencia enviada a autorización.',
        }]);

        return to_route('incidencias.show', $created->id);
    }

    public function decide(DecisionRequest $request, int $incidence): RedirectResponse
    {
        $user = $request->user();
        $result = $this->service->decide($user, $this->find($user, $incidence), $request->approves(), $request->validated('comment'));

        Inertia::flash('toast', ['type' => 'success', 'message' => match ($result->status) {
            ApprovalStatus::Approved => 'Incidencia aprobada. Las jornadas afectadas se recalcularán.',
            ApprovalStatus::Rejected => 'Incidencia rechazada.',
            default => 'Decisión registrada; la incidencia pasa al siguiente nivel.',
        }]);

        return back();
    }

    /**
     * Cancelación con motivo (no hay borrado). Queda en bitácora.
     */
    public function cancel(Request $request, int $incidence): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']], [], ['reason' => 'motivo']);
        $this->service->cancel($request->user(), $this->find($request->user(), $incidence), $data['reason']);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Incidencia cancelada.']);

        return back();
    }

    public function evidence(ListFiltersRequest $request, int $incidence, int $attachment): StreamedResponse
    {
        $i = $this->find($request->user(), $incidence);
        $file = $i->attachments()->whereKey($attachment)->firstOrFail();
        abort_unless(Storage::disk($file->disk)->exists($file->path), 404);

        return Storage::disk($file->disk)->download($file->path, $file->original_name);
    }

    private function find(User $user, int $id): Incidence
    {
        $i = Incidence::query()->with('employee')->findOrFail($id);
        abort_unless($this->scope->canAccessEmployee($user, $i->employee_id), 404);

        return $i;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function types(): array
    {
        $order = array_flip(IncidenceCatalog::codes());

        return array_values(IncidenceType::query()->where('active', true)->whereIn('code', IncidenceCatalog::codes())->get()
            ->sortBy(fn (IncidenceType $t) => $order[$t->code] ?? 99)
            ->map(fn (IncidenceType $t) => ['value' => (string) $t->id, 'label' => $t->name, 'description' => self::CATEGORIES[$t->category] ?? $t->category] + $this->typeData($t))
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function typeData(?IncidenceType $t): array
    {
        if ($t === null) {
            return [];
        }

        return [
            'id' => $t->id,
            'code' => $t->code,
            'name' => $t->name,
            'category' => $t->category,
            'category_label' => self::CATEGORIES[$t->category] ?? $t->category,
            'requires_evidence' => (bool) $t->requires_evidence,
            'requires_approval' => (bool) $t->requires_approval,
            'affects_payroll' => (bool) $t->affects_payroll,
            'employee_requestable' => (bool) $t->employee_requestable,
            'description' => $t->description,
            'evidence_kind' => $t->evidence_kind,
            'evidence_label' => IncidenceCatalog::EVIDENCE_KINDS[$t->evidence_kind ?? ''] ?? null,
            'requires_folio' => (bool) $t->requires_folio,
            'approval_route' => $t->approval_route,
            'approval_route_label' => IncidenceCatalog::APPROVAL_ROUTES[$t->approval_route] ?? null,
            'omission_punch_type' => $t->omission_punch_type,
            'group' => $t->group(),
            'card_label' => IncidenceCatalog::definition($t->code)['label'] ?? $t->name,
            'time_window' => $t->time_window,
            'max_days' => $t->max_days,
            'evidence_description' => $t->evidence_description,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $card
     * @return array<string, mixed>
     */
    private function row(Incidence $i, ?array $card, User $user): array
    {
        $level = $i->status === ApprovalStatus::Pending && $i->type ? $this->workflow->currentLevel($i, 'incidence', $i->type->approvalLevels()) : null;

        return [
            'id' => $i->id,
            'employee' => $card,
            'type_name' => $i->type?->name,
            'type_code' => $i->type?->code,
            'category' => $i->type?->category,
            'category_label' => self::CATEGORIES[$i->type->category ?? ''] ?? null,
            'starts_on' => $i->starts_on->toDateString(),
            'ends_on' => $i->ends_on->toDateString(),
            'days' => (int) $i->starts_on->diffInDays($i->ends_on) + 1,
            'minutes' => $i->minutes,
            'source' => $i->source,
            'source_label' => match ($i->source) {
                'manager' => 'Registrada por responsable',
                'people' => 'Mr. Lana People',
                'system' => 'Generada por el sistema',
                default => 'Solicitada por colaborador',
            },
            'status' => $i->status->value,
            'status_label' => $i->status->label(),
            'reason_excerpt' => Str::limit((string) $i->reason, 120),
            'current_level' => (int) $i->current_level,
            'current_level_label' => $level['label'] ?? null,
            'requested_by' => $i->requestedBy?->name,
            'reviewed_by' => $i->reviewedBy?->name,
            'reviewed_at' => OperacionScope::iso($i->reviewed_at),
            'attachments_count' => (int) ($i->attachments_count ?? $i->attachments()->count()),
            'created_at' => OperacionScope::iso($i->created_at),
            'folio' => $i->folio,
            'is_omission' => (bool) $i->type?->isOmission(),
            'rectification_request_id' => $i->rectification_request_id,
            'can_decide' => $i->status === ApprovalStatus::Pending && $this->service->canDecide($user, $i),
            'can_cancel' => $this->service->canCancel($user, $i),
        ];
    }
}
