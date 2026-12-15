<?php

namespace App\Http\Controllers\Web\Operacion;

use App\Domain\Audit\AuditLogger;
use App\Domain\Reports\Builders\WeeklySheets;
use App\Domain\Reports\Dataset\DatasetRow;
use App\Domain\Reports\Definition\ReportDefinition;
use App\Domain\Reports\GenerateReportExport;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Reports\ReportExporter;
use App\Domain\Reports\ReportParameters;
use App\Domain\Reports\ReportSources;
use App\Domain\Reports\SignedSheets;
use App\Domain\Reports\Support\EmployeeGroups;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Operacion\Support\OperacionScope;
use App\Http\Requests\Web\Operacion\ExportReportRequest;
use App\Http\Requests\Web\Operacion\ListFiltersRequest;
use App\Http\Requests\Web\Operacion\ReportPreviewRequest;
use App\Models\AttendanceSheet;
use App\Models\Branch;
use App\Models\Position;
use App\Models\ReportExport;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reportes: catálogo, vista previa (mismo dataset y alcance que la
 * exportación) y exportación PDF/XLSX/CSV registrada en `report_exports` y en
 * la bitácora. Volúmenes grandes se procesan en la cola.
 */
final class ReportController extends Controller
{
    public function __construct(
        private readonly OperacionScope $scope,
        private readonly CurrentOrganization $current,
    ) {}

    public function index(ListFiltersRequest $request): Response
    {
        $user = $request->user();

        return Inertia::render('reportes/Index', [
            'catalog' => array_values(array_map(fn (ReportDefinition $d) => [
                'key' => $d->key,
                'title' => $d->title,
                'description' => $d->description,
                'category' => $d->category,
                'category_label' => $d->categoryLabel,
                'columns' => count($d->columns),
                'featured' => $d->featured,
                'requires_employee' => $d->requiresEmployee,
            ], ReportCatalog::definitions())),
            'options' => $this->commonOptions($request),
            'exports' => $this->recentExports($request),
            'can' => ['export' => $user->can('reports.export')],
            'timezone' => $this->scope->timezone(),
        ]);
    }

    public function show(ReportPreviewRequest $request, ReportExporter $exporter, string $report): Response
    {
        $definition = ReportCatalog::definition($report);
        abort_if($definition === null, 404);
        $user = $request->user();
        $filters = $request->filters();
        $defaultDays = (int) ($definition->options['default_days'] ?? 7);
        if (($definition->options['default'] ?? null) === 'last_week' && empty($filters['from']) && empty($filters['to'])) {
            // Lista semanal: por omisión, la última semana completa (lunes a domingo).
            $monday = $this->scope->today()->startOfWeek(CarbonImmutable::MONDAY)->subWeek();
            $filters['from'] = $monday->toDateString();
            $filters['to'] = $monday->addDays(6)->toDateString();
        }
        if (($definition->options['default'] ?? null) === 'last_month' && empty($filters['from']) && empty($filters['to'])) {
            // Registro de asistencia: por omisión, el mes anterior completo.
            $month = $this->scope->today()->startOfMonth()->subMonthNoOverflow();
            $filters['from'] = $month->toDateString();
            $filters['to'] = $month->endOfMonth()->toDateString();
        }
        [$from, $to] = $this->scope->period($filters['from'] ?? null, $filters['to'] ?? null, $defaultDays, $definition->maxDays ?? 400);

        $params = ReportParameters::fromArray([...$filters, 'from' => $from->toDateString(), 'to' => $to->toDateString()], $this->scope->timezone(), $definition->maxDays);
        $this->assertFiltersInScope($request, $params);

        $perPage = $request->perPage(25);
        $page = max(1, (int) $request->integer('page', 1));
        $needsEmployee = $definition->requiresEmployee && $params->employeeId === null;
        $items = [];
        $total = 0;
        $totals = [];
        $capped = false;

        if (! $needsEmployee) {
            $dataset = $exporter->dataset($definition, $params, $user, $this->current->require(), withIntegrity: false);
            $limit = (int) config('reports.preview_max_rows', 5000);
            $offset = ($page - 1) * $perPage;
            foreach ($dataset->rows() as $row) {
                if ($row->kind !== DatasetRow::ROW) {
                    continue;
                }
                if ($total >= $offset && $total < $offset + $perPage) {
                    $items[] = array_filter($row->values, fn ($v, $k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_BOTH);
                }
                $total++;
                if ($total >= $limit) {
                    $capped = true;
                    break;
                }
            }
            if (! $capped) {
                $totals = $dataset->totals();
            }
        }

        $rows = new LengthAwarePaginator($items, $total, $perPage, $page, ['path' => $request->url(), 'query' => $request->query()]);

        return Inertia::render('reportes/Show', [
            'report' => $definition->toArray(),
            'rows' => $rows,
            'totals' => $totals,
            'capped' => $capped,
            'needs_employee' => $needsEmployee,
            'filters' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'branch_id' => isset($filters['branch_id']) ? (string) $filters['branch_id'] : null,
                'department_id' => isset($filters['department_id']) ? (string) $filters['department_id'] : null,
                'position_id' => isset($filters['position_id']) ? (string) $filters['position_id'] : null,
                'region' => $filters['region'] ?? null,
                'employee_id' => isset($filters['employee_id']) ? (string) $filters['employee_id'] : null,
                'status' => $filters['status'] ?? null,
                'period_unit' => $filters['period_unit'] ?? null,
                'group' => $filters['group'] ?? null,
                'employee_ids' => array_map('strval', $params->employeeIds),
                'employee_status' => $params->employeeStatus,
            ],
            'options' => [
                ...$this->commonOptions($request),
                'regions' => $this->regionOptions($request),
                'statuses' => $definition->statusOptions,
                'period_units' => [
                    ['value' => 'week', 'label' => 'Semanal'],
                    ['value' => 'fortnight', 'label' => 'Quincenal'],
                    ['value' => 'month', 'label' => 'Mensual'],
                ],
            ],
            'exports' => $this->recentExports($request, $report),
            'sheet_control' => $definition->builder === 'weekly' ? $this->sheetControl($user, $params) : null,
            'can' => ['export' => $user->can('reports.export'), 'signed_sheets' => $user->can('reports.signed_sheets')],
            'timezone' => $this->scope->timezone(),
        ]);
    }

    /**
     * Registra la lista semanal entregada firmada (escaneo PDF o imagen).
     */
    public function registerSigned(Request $request, SignedSheets $sheets, int $sheet): RedirectResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], ['file' => 'lista firmada', 'notes' => 'observaciones']);
        $model = AttendanceSheet::query()->findOrFail($sheet);
        abort_unless($this->scope->canAccessEmployee($request->user(), $model->employee_id), 404);

        $sheets->registerSigned($model, $request->file('file'), $request->user(), $data['notes'] ?? null);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Lista {$model->folio} registrada como firmada."]);

        return back();
    }

    /**
     * Descarga el escaneo de una lista firmada.
     */
    public function signedScan(Request $request, AuditLogger $audit, int $sheet): StreamedResponse
    {
        $model = AttendanceSheet::query()->findOrFail($sheet);
        abort_unless($this->scope->canAccessEmployee($request->user(), $model->employee_id), 404);
        $file = $model->signedAttachment;
        abort_unless($file !== null && Storage::disk($file->disk)->exists($file->path), 404);
        $audit->log('attendance_sheet.scan_downloaded', $model, "Descargó la lista firmada {$model->folio}", ['folio' => $model->folio, 'sha256' => $file->sha256]);

        return Storage::disk($file->disk)->download($file->path, $model->folio.'-firmada.'.pathinfo($file->original_name, PATHINFO_EXTENSION));
    }

    public function export(ExportReportRequest $request, ReportSources $sources, AuditLogger $audit): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validated();
        $organization = $this->current->require();
        $definition = ReportCatalog::definition($data['report']);
        abort_if($definition === null, 404);
        $params = ReportParameters::fromArray($data, $this->scope->timezone(), $definition->maxDays);
        $this->assertFiltersInScope($request, $params);

        $export = ReportExport::query()->create([
            'uuid' => (string) Str::uuid7(),
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'report' => $data['report'],
            'format' => $data['format'],
            'parameters' => $params->toArray(),
            'status' => 'queued',
        ]);
        $export->forceFill(['folio' => sprintf('REP-%s-%06d', now()->format('Y'), $export->id)])->save();
        $audit->log('report.requested', $export, "Solicitó {$export->folio}: {$definition->title} (".strtoupper($data['format']).')', [
            'folio' => $export->folio, 'report' => $definition->key, 'format' => $data['format'], ...$params->toArray(),
        ]);

        $estimate = $sources->estimate($definition, $params, $user);
        $job = new GenerateReportExport($export->id, $organization->id, $user->id);
        if ($estimate <= (int) config('reports.sync_max_rows', 2000)) {
            dispatch_sync($job);
        } else {
            dispatch($job);
        }

        $export->refresh();
        Inertia::flash('toast', match ($export->status) {
            'completed' => ['type' => 'success', 'message' => "Reporte {$export->folio} listo para descargar."],
            'failed' => ['type' => 'error', 'message' => 'No fue posible generar el reporte: '.$export->error],
            default => ['type' => 'info', 'message' => "Generando {$export->folio} en segundo plano; se descargará al terminar."],
        });

        return back();
    }

    public function download(ListFiltersRequest $request, AuditLogger $audit, int $export): StreamedResponse
    {
        $user = $request->user();
        $model = ReportExport::query()->findOrFail($export);
        abort_unless($model->user_id === $user->id || $user->is_super_admin, 404);
        abort_unless($model->status === 'completed' && $model->path && Storage::disk('local')->exists($model->path), 404);

        $audit->log('report.downloaded', $model, "Descargó {$model->folio}: {$model->report} ({$model->format})", ['folio' => $model->folio, 'sha256' => $model->sha256]);
        $name = Str::slug(ReportCatalog::definition($model->report)->title ?? $model->report).'-'.($model->folio ?? substr((string) $model->uuid, 0, 8)).'.'.$model->format;

        return Storage::disk('local')->download($model->path, $name, [
            'Content-Type' => match ($model->format) {
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'pdf' => 'application/pdf',
                default => 'text/csv; charset=UTF-8',
            },
            'X-Report-Id' => (string) $model->uuid,
            'X-Report-Folio' => (string) $model->folio,
            'X-Report-Sha256' => (string) $model->sha256,
        ]);
    }

    /**
     * Un colaborador indicado debe estar en el alcance del usuario.
     */
    private function assertFiltersInScope(ListFiltersRequest|ExportReportRequest $request, ReportParameters $params): void
    {
        if ($params->employeeId !== null) {
            abort_unless($this->scope->canAccessEmployee($request->user(), $params->employeeId), 404);
        }
        if ($params->employeeIds !== []) {
            $allowed = $this->scope->employees($request->user())->withTrashed()->whereIn('employees.id', $params->employeeIds)->count();
            abort_unless($allowed === count($params->employeeIds), 404);
        }
    }

    /**
     * Opciones de los filtros comunes a todos los reportes (ficha 05): sucursal,
     * departamento, puesto, grupo, colaboradores y estado del colaborador.
     *
     * @return array<string, mixed>
     */
    private function commonOptions(ListFiltersRequest $request): array
    {
        $user = $request->user();

        return [
            'branches' => $this->scope->branchOptions($user),
            'departments' => $this->scope->departmentOptions(),
            'positions' => array_values(Position::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Position $p) => ['value' => (string) $p->id, 'label' => (string) $p->name])->all()),
            'groups' => EmployeeGroups::options($this->current->id()),
            'employees' => $this->scope->employeeOptions($user, 1000),
            'employee_total' => $this->scope->employees($user)->where('status', 'active')->count(),
            'employee_statuses' => [
                ['value' => 'active', 'label' => 'Activos'],
                ['value' => 'inactive', 'label' => 'Bajas e inactivos'],
            ],
        ];
    }

    /**
     * Control de firma de la lista semanal: resumen y hojas emitidas del periodo.
     *
     * @return array<string, mixed>
     */
    private function sheetControl(User $user, ReportParameters $params): array
    {
        $today = $this->scope->today();
        $lastClosed = $today->startOfWeek(CarbonImmutable::MONDAY)->subWeek()->toDateString();
        $weeks = WeeklySheets::fullWeeks($params);
        $service = app(SignedSheets::class);
        $rows = $service->query($user, $weeks)->with(['employee:id,first_name,last_name,second_last_name,employee_number'])
            ->orderByRaw("FIELD(status, 'pending', 'signed')")->orderBy('week_start')->orderBy('folio')
            ->limit(300)->get();

        return [
            'summary' => $service->summary($user, $weeks, $today),
            'sheets' => array_values($rows->map(fn (AttendanceSheet $s) => [
                'id' => $s->id,
                'folio' => $s->folio,
                'employee' => $s->employee?->fullName() ?? '—',
                'employee_number' => (string) ($s->employee->employee_number ?? ''),
                'week' => WeeklySheets::weekLabel(CarbonImmutable::parse($s->week_start->toDateString())),
                'status' => $s->status,
                'overdue' => $s->status === AttendanceSheet::PENDING && $s->week_start->toDateString() <= $lastClosed,
                'generations' => $s->generations,
                'signed_at' => OperacionScope::iso($s->signed_received_at),
                'scan_url' => $s->signed_attachment_id !== null ? route('reportes.listas.scan', $s->id) : null,
                'register_url' => route('reportes.listas.signed', $s->id),
            ])->all()),
        ];
    }

    /**
     * Regiones de las sucursales dentro del alcance del usuario.
     *
     * @return list<array{value:string,label:string}>
     */
    private function regionOptions(ListFiltersRequest $request): array
    {
        $ids = array_map(fn ($b) => (int) $b['value'], $this->scope->branchOptions($request->user()));

        return array_values(Branch::query()->whereKey($ids)->whereNotNull('region')->where('region', '!=', '')
            ->distinct()->orderBy('region')->pluck('region')
            ->map(fn ($r) => ['value' => (string) $r, 'label' => (string) $r])->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentExports(ListFiltersRequest $request, ?string $report = null): array
    {
        return array_values(ReportExport::query()->where('user_id', $request->user()->id)
            ->when($report, fn ($q) => $q->where('report', $report))
            ->latest('id')->limit(10)->get()
            ->map(fn (ReportExport $e) => [
                'id' => $e->id,
                'uuid' => $e->uuid,
                'folio' => $e->folio,
                'report' => $e->report,
                'title' => ReportCatalog::definition($e->report)->title ?? $e->report,
                'format' => $e->format,
                'status' => $e->status,
                'row_count' => $e->row_count,
                'sha256' => $e->sha256,
                'error' => $e->error,
                'parameters' => $e->parameters,
                'created_at' => OperacionScope::iso($e->created_at),
                'completed_at' => OperacionScope::iso($e->completed_at),
                'download_url' => $e->status === 'completed' ? route('reportes.download', $e->id) : null,
            ])->all());
    }
}
