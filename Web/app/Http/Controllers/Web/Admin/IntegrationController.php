<?php

namespace App\Http\Controllers\Web\Admin;

use App\Domain\Integrations\People\PeopleIncidenceReceiver;
use App\Domain\Integrations\People\PeopleIncidenceSource;
use App\Domain\Integrations\People\PeopleSourceException;
use App\Domain\Integrations\People\PeopleStructureSource;
use App\Domain\Integrations\People\PeopleStructureSynchronizer;
use App\Domain\Integrations\People\PersonnelApiConfig;
use App\Models\IntegrationRun;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * API de personal (contrato de People, configurable por organización) y
 * sincronización manual autorizada (`integrations.sync`). Sin credenciales:
 * «Sin configurar». El token nunca se envía al navegador.
 *
 * Muestra las ejecuciones de estructura y bajas, colaboradores y la recepción
 * de incidencias, permisos y vacaciones aprobados.
 */
class IntegrationController extends AdminController
{
    /** Orígenes de `integration_runs` de la API de personal (y archivo). */
    private const SOURCES = [
        PeopleStructureSynchronizer::RUN_SOURCE,
        PeopleIncidenceReceiver::RUN_SOURCE,
        'people_api',
        'csv',
    ];

    public function index(Request $request, PeopleStructureSource $source, PeopleIncidenceSource $incidenceSource, PeopleIncidenceReceiver $incidences, PersonnelApiConfig $config): Response
    {
        $runs = IntegrationRun::query()->with('startedBy:id,name')->whereIn('source', self::SOURCES)
            ->latest('started_at')->limit(20)->get()
            ->map(fn (IntegrationRun $r) => [
                'id' => $r->id,
                'source' => $r->source,
                'kind' => $r->kind,
                'status' => $r->status,
                'stats' => $r->stats ?? [],
                'issues' => array_slice(self::issues($r), 0, 50),
                'issues_count' => count(self::issues($r)),
                'started_by' => $r->startedBy?->name,
                'started_at' => $r->started_at->toIso8601String(),
                'finished_at' => $r->finished_at?->toIso8601String(),
            ]);

        $lastSuccess = IntegrationRun::query()->where('source', PeopleStructureSynchronizer::RUN_SOURCE)
            ->whereIn('status', ['completed', 'partial'])->latest('started_at')->value('finished_at');

        return Inertia::render('integraciones/Index', [
            'people' => [
                'configured' => $source->isConfigured(),
                'last_success_at' => $lastSuccess ? Carbon::parse($lastSuccess)->toIso8601String() : null,
            ],
            'personnel_api' => $config->status(),
            'people_incidences' => $incidences->status($incidenceSource),
            'runs' => $runs,
            'can' => ['sync' => $request->user()?->can('integrations.sync') ?? false],
            // Pestaña «Sistemas conectados» (API de integración); null sin `api_clients.view`.
            'api_clients' => app(IntegrationClientController::class)->props($request),
        ]);
    }

    /**
     * Guarda URL, token (cifrado; vacío = conservar el actual) e interruptor.
     */
    public function saveApi(Request $request, PersonnelApiConfig $config): RedirectResponse
    {
        $hasToken = $config->connection()?->token !== null;
        $data = $request->validate([
            'base_url' => ['required', 'string', 'max:500', 'url:http,https'],
            'token' => [$hasToken ? 'nullable' : 'required', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
        ], [], ['base_url' => 'URL base', 'token' => 'token', 'is_active' => 'activa']);

        try {
            $config->assertAllowedUrl($data['base_url']);
        } catch (PeopleSourceException $e) {
            throw ValidationException::withMessages(['base_url' => $e->getMessage()]);
        }

        $config->save($this->actor($request), $data['base_url'], $data['token'] ?? null, (bool) $data['is_active']);
        $this->toast('API de personal guardada.');

        return back();
    }

    /**
     * Prueba de conexión: GET {url}/employees?page=1 con tiempo de espera corto.
     */
    public function testApi(Request $request, PersonnelApiConfig $config): RedirectResponse
    {
        $result = $config->test($this->actor($request));
        $this->toast($result['ok'] ? 'Conexión correcta: '.$result['message'] : 'Sin conexión: '.$result['message'], $result['ok'] ? 'success' : 'error');

        return back();
    }

    public function sync(Request $request, PeopleStructureSource $source, PeopleStructureSynchronizer $synchronizer): RedirectResponse
    {
        $dryRun = $request->boolean('dry_run');
        $run = $synchronizer->run($this->actor($request), $source, $dryRun);

        $stats = $run->stats ?? [];
        $message = match ($run->status) {
            'failed' => $source->isConfigured() ? 'No se pudo sincronizar con la API de personal. Revisa el detalle.' : 'API de personal sin configurar.',
            'simulated' => 'Simulación lista: no se guardó ningún cambio.',
            'partial' => sprintf('Sincronizado con %d error(es). Revisa el detalle.', $stats['errors'] ?? 0),
            default => 'Sincronización completa.',
        };
        $this->toast($message, in_array($run->status, ['failed', 'partial'], true) ? 'warning' : 'success');

        return back();
    }

    /**
     * Hallazgos de la ejecución con un formato común. La recepción de
     * incidencias guarda `{external_id, error}`; la estructura, `{type, message}`.
     *
     * @return list<array<string, mixed>>
     */
    private static function issues(IntegrationRun $run): array
    {
        $issues = [];
        foreach ((array) ($run->conflicts ?? []) as $issue) {
            if (! is_array($issue)) {
                continue;
            }
            if (! isset($issue['message']) && isset($issue['error'])) {
                $issue = [
                    'entity' => 'incidence',
                    'external_id' => $issue['external_id'] ?? null,
                    'type' => 'error',
                    'message' => (string) $issue['error'],
                ];
            }
            $issues[] = $issue;
        }

        return $issues;
    }
}
