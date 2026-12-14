<?php

namespace App\Http\Controllers\Web\Admin;

use App\Domain\Integrations\People\CsvPeopleSource;
use App\Domain\Integrations\People\HttpPeopleSource;
use App\Domain\Integrations\People\HttpPeopleStructureSource;
use App\Domain\Integrations\People\PeopleLoader;
use App\Domain\Integrations\People\PeopleSynchronizer;
use App\Domain\Integrations\People\XlsxPeopleSource;
use App\Domain\Workforce\EmployeeImportValidator;
use App\Domain\Workforce\ValidatedImportSource;
use App\Models\Employee;
use App\Models\IntegrationRun;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * «Cargar desde People»: carga inicial y altas y bajas con vista previa
 * (PeopleLoader). El archivo CSV exportado de People queda como alternativa.
 */
class EmployeeImportController extends AdminController
{
    public function __construct(private readonly PeopleSynchronizer $synchronizer) {}

    public function create(Request $request, HttpPeopleSource $people, HttpPeopleStructureSource $structure, PeopleLoader $loader): Response
    {
        $this->authorize('import', Employee::class);

        $runs = IntegrationRun::query()->with('startedBy:id,name')
            ->whereIn('source', [PeopleLoader::RUN_SOURCE, 'csv', $people->name()])
            ->orderByDesc('started_at')->orderByDesc('id')->limit(15)->get();
        $selected = $request->integer('run') ? IntegrationRun::query()->find($request->integer('run')) : $runs->first();
        $lastLoad = $runs->firstWhere('source', PeopleLoader::RUN_SOURCE);

        return Inertia::render('colaboradores/Import', [
            'runs' => $runs->map(fn (IntegrationRun $r) => $this->runData($r, false))->values(),
            'run' => $selected ? $this->runData($selected, true) : null,
            'people' => [
                'available' => $loader->isConfigured($structure, $people),
                // Confirmar sólo después de una vista previa vigente (la última corrida de carga).
                'can_confirm' => $lastLoad !== null && $lastLoad->status === 'simulated',
                'preview_id' => $lastLoad?->status === 'simulated' ? $lastLoad->id : null,
            ],
            'columns' => collect(CsvPeopleSource::ALIASES)->map(fn ($aliases, $key) => [
                'key' => $key,
                'header' => $aliases[0],
                'required' => in_array($key, ['employee_number', 'first_name', 'last_name', 'starts_on', 'birth_date', 'branch_code', 'position_code', 'schedule_code'], true),
            ])->values(),
        ]);
    }

    public function template(Request $request): BinaryFileResponse
    {
        $this->authorize('import', Employee::class);
        $headers = array_map(fn ($a) => $a[0], CsvPeopleSource::ALIASES);

        $path = tempnam(sys_get_temp_dir(), 'plantilla_colaboradores_').'.xlsx';
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($headers));
        $writer->close();

        return response()
            ->download($path, 'plantilla_colaboradores.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    public function store(Request $request, EmployeeImportValidator $validator): RedirectResponse
    {
        $this->authorize('import', Employee::class);
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:5120'],
            'dry_run' => ['sometimes', 'boolean'],
        ], ['file.mimes' => 'El archivo debe ser Excel (.xlsx) o CSV.'], ['file' => 'archivo']);

        // Validación por fila (fecha de nacimiento, sucursal, puesto y horario): las filas
        // con errores no se importan y se reportan en la corrida.
        $file = $request->file('file');
        $inner = strtolower($file->getClientOriginalExtension()) === 'xlsx'
            ? new XlsxPeopleSource($file->getRealPath())
            : new CsvPeopleSource($file->getRealPath());
        $source = new ValidatedImportSource($inner, $validator);
        $run = $this->synchronizer->run($this->actor($request), $source, $request->boolean('dry_run'));
        $this->mergeRejected($run, $source->rejected());
        $this->toastFor($run);

        return to_route('colaboradores.import', ['run' => $run->id]);
    }

    /**
     * Vista previa de la carga desde People: nada se guarda salvo la corrida simulada.
     */
    public function peoplePreview(Request $request, PeopleLoader $loader, HttpPeopleStructureSource $structure, HttpPeopleSource $people): RedirectResponse
    {
        $this->authorize('import', Employee::class);
        $run = $loader->preview($this->actor($request), $structure, $people);
        $this->toastForLoad($run);

        return to_route('colaboradores.import', ['run' => $run->id]);
    }

    /**
     * Confirma la carga desde People (altas, actualizaciones y bajas).
     */
    public function peopleApply(Request $request, PeopleLoader $loader, HttpPeopleStructureSource $structure, HttpPeopleSource $people): RedirectResponse
    {
        $this->authorize('import', Employee::class);
        $last = IntegrationRun::query()->where('source', PeopleLoader::RUN_SOURCE)->latest('started_at')->latest('id')->first();
        if ($last === null || $last->status !== 'simulated') {
            $this->toast('Primero genera la vista previa y revisa los errores.', 'warning');

            return to_route('colaboradores.import');
        }

        $run = $loader->apply($this->actor($request), $structure, $people);
        $this->toastForLoad($run);

        return to_route('colaboradores.import', ['run' => $run->id]);
    }

    private function toastForLoad(IntegrationRun $run): void
    {
        $s = $run->stats ?? [];
        $summary = sprintf('%d altas, %d actualizados, %d bajas', $s['created'] ?? 0, $s['updated'] ?? 0, $s['terminated'] ?? 0);
        match ($run->status) {
            'failed' => $this->toast('No se pudo leer People: '.($run->conflicts[0]['message'] ?? 'error desconocido'), 'error'),
            'simulated' => $this->toast("Vista previa: {$summary}; ".($s['conflicts'] ?? 0).' con error.', 'info'),
            'partial' => $this->toast("Carga aplicada con errores: {$summary}; ".($s['conflicts'] ?? 0).' por revisar.', 'warning'),
            default => $this->toast("Carga aplicada: {$summary}."),
        };
    }

    public function sync(Request $request, HttpPeopleSource $people): RedirectResponse
    {
        $this->authorize('import', Employee::class);
        if (! $people->isAvailable()) {
            $this->toast('La integración con People no está configurada.', 'warning');

            return back();
        }

        $run = $this->synchronizer->run($this->actor($request), $people, $request->boolean('dry_run'));
        $this->toastFor($run);

        return to_route('colaboradores.import', ['run' => $run->id]);
    }

    /**
     * Agrega a la corrida las filas rechazadas por la validación previa.
     *
     * @param  list<array<string, mixed>>  $rejected
     */
    private function mergeRejected(IntegrationRun $run, array $rejected): void
    {
        if ($rejected === [] || $run->status === 'failed') {
            return;
        }
        $stats = $run->stats ?? [];
        $stats['total'] = (int) ($stats['total'] ?? 0) + count($rejected);
        $stats['conflicts'] = (int) ($stats['conflicts'] ?? 0) + count($rejected);
        $conflicts = array_merge($rejected, array_values($run->conflicts ?? []));
        usort($conflicts, fn ($a, $b) => ($a['line'] ?? 0) <=> ($b['line'] ?? 0));

        $run->forceFill([
            'stats' => $stats,
            'conflicts' => array_slice($conflicts, 0, 500),
            'status' => $run->status === 'simulated' ? 'simulated' : 'partial',
        ])->save();
    }

    private function toastFor(IntegrationRun $run): void
    {
        $s = $run->stats ?? [];
        match ($run->status) {
            'failed' => $this->toast('La importación falló: '.($run->conflicts[0]['message'] ?? 'error desconocido'), 'error'),
            'simulated' => $this->toast("Simulación: se crearían {$s['created']} y se actualizarían {$s['updated']}; {$s['conflicts']} conflictos.", 'info'),
            'partial' => $this->toast("Importación con conflictos: {$s['created']} creados, {$s['updated']} actualizados, {$s['conflicts']} por revisar.", 'warning'),
            default => $this->toast("Importación completa: {$s['created']} creados, {$s['updated']} actualizados."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function runData(IntegrationRun $r, bool $withConflicts): array
    {
        return [
            'id' => $r->id,
            'source' => $r->source,
            'kind' => $r->kind,
            'status' => $r->status,
            'stats' => $r->stats ?? [],
            'started_at' => $r->started_at->toIso8601String(),
            'finished_at' => $r->finished_at?->toIso8601String(),
            'started_by' => $r->startedBy?->name,
            'conflicts' => $withConflicts ? array_values($r->conflicts ?? []) : [],
            'conflicts_count' => count($r->conflicts ?? []),
        ];
    }
}
