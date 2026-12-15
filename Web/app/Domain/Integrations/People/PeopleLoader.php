<?php

namespace App\Domain\Integrations\People;

use App\Domain\Audit\AuditLogger;
use App\Models\IntegrationRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * «Cargar desde API» (ficha 03 de RH): carga inicial de la plantilla activa y
 * actualización de altas y bajas, con vista previa antes de confirmar.
 *
 * Orden: catálogos (sucursales, departamentos, áreas, grupos, puestos) y bajas
 * con PeopleStructureSynchronizer; después expedientes (altas y datos de
 * contacto) con PeopleSynchronizer, que ya encuentra los catálogos nuevos.
 *
 *  - Vista previa: ambos pasos se ejecutan dentro de una transacción que se
 *    revierte por completo; sólo queda la corrida `people_load` simulada.
 *  - Confirmación: se aplican los dos pasos (cada uno con su corrida) y se
 *    registra la corrida combinada `people_load`.
 */
final class PeopleLoader
{
    public const RUN_SOURCE = 'people_load';

    public function __construct(
        private readonly PeopleStructureSynchronizer $structure,
        private readonly PeopleSynchronizer $people,
        private readonly AuditLogger $audit,
    ) {}

    public function isConfigured(PeopleStructureSource $structureSource, PeopleSource $peopleSource): bool
    {
        return $structureSource->isConfigured() && $peopleSource->isAvailable();
    }

    public function preview(User $by, PeopleStructureSource $structureSource, PeopleSource $peopleSource): IntegrationRun
    {
        return $this->execute($by, $structureSource, $peopleSource, true);
    }

    public function apply(User $by, PeopleStructureSource $structureSource, PeopleSource $peopleSource): IntegrationRun
    {
        return $this->execute($by, $structureSource, $peopleSource, false);
    }

    private function execute(User $by, PeopleStructureSource $structureSource, PeopleSource $peopleSource, bool $dryRun): IntegrationRun
    {
        $startedAt = now();

        if (! $this->isConfigured($structureSource, $peopleSource)) {
            return $this->record($by, $startedAt, 'failed', $dryRun, [], [
                ['line' => null, 'entity' => 'source', 'employee_number' => null, 'external_id' => null, 'name' => null, 'type' => 'source_error', 'message' => 'La API de personal no está configurada.'],
            ]);
        }

        if ($dryRun) {
            DB::beginTransaction();
        }
        try {
            $structureRun = $this->structure->run($by, $structureSource);
            $peopleRun = $structureRun->status === 'failed' ? null : $this->people->run($by, $peopleSource);
        } catch (Throwable $e) {
            if ($dryRun) {
                DB::rollBack();
            }
            throw $e;
        }
        // Copia en memoria antes de revertir la simulación.
        $structureStats = (array) $structureRun->stats;
        $structureIssues = array_values((array) $structureRun->conflicts);
        $structureFailed = $structureRun->status === 'failed';
        $peopleStats = $peopleRun ? (array) $peopleRun->stats : [];
        $peopleIssues = $peopleRun ? array_values((array) $peopleRun->conflicts) : [];
        $peopleFailed = $peopleRun?->status === 'failed';
        if ($dryRun) {
            DB::rollBack();
        }

        $stats = [
            'total' => (int) ($peopleStats['total'] ?? 0),
            'created' => (int) ($peopleStats['created'] ?? 0),
            'updated' => (int) ($peopleStats['updated'] ?? 0),
            'unchanged' => (int) ($peopleStats['unchanged'] ?? 0),
            'terminated' => (int) ($structureStats['terminated'] ?? 0),
            'catalogs_created' => (int) ($structureStats['created'] ?? 0),
            'catalogs_updated' => (int) ($structureStats['updated'] ?? 0) + (int) ($structureStats['linked'] ?? 0),
            'conflicts' => 0,
            'seniority_set' => (int) ($peopleStats['seniority_set'] ?? 0),
            'vacation_balances' => (int) ($peopleStats['vacation_balances'] ?? 0),
        ];

        $issues = [];
        foreach ($structureIssues as $issue) {
            $issues[] = [
                'line' => null,
                'entity' => $issue['entity'] ?? null,
                'employee_number' => null,
                'external_id' => $issue['external_id'] ?? null,
                'name' => null,
                'type' => ($issue['type'] ?? '') === 'not_configured' ? 'source_error' : ($issue['type'] ?? 'invalid'),
                'message' => (string) ($issue['message'] ?? ''),
            ];
        }
        foreach ($peopleIssues as $issue) {
            $issues[] = ['entity' => 'colaborador'] + $issue;
        }
        $stats['conflicts'] = count($issues);

        $status = match (true) {
            $structureFailed || $peopleFailed => 'failed',
            $dryRun => 'simulated',
            $issues !== [] => 'partial',
            default => 'completed',
        };

        return $this->record($by, $startedAt, $status, $dryRun, $stats, $issues, (array) ($peopleStats['vacation_details'] ?? []));
    }

    /**
     * @param  array<string, int>  $stats
     * @param  list<array<string, mixed>>  $issues
     * @param  array<int, mixed>  $details  antigüedad y saldos iniciales de vacaciones recibidos
     */
    private function record(User $by, mixed $startedAt, string $status, bool $dryRun, array $stats, array $issues, array $details = []): IntegrationRun
    {
        $run = IntegrationRun::query()->create([
            'source' => self::RUN_SOURCE,
            'kind' => 'sync',
            'status' => $status,
            'stats' => $stats + ['dry_run' => $dryRun] + ($details !== [] ? ['vacation_details' => $details] : []),
            'conflicts' => array_slice($issues, 0, 500),
            'started_by' => $by->id,
            'started_at' => $startedAt,
            'finished_at' => now(),
        ]);

        $this->audit->log('employees.people_loaded', $run, sprintf(
            '%s de carga desde la API de personal: %d altas, %d actualizados, %d bajas, %d errores',
            $dryRun ? 'Vista previa' : 'Carga',
            $stats['created'] ?? 0, $stats['updated'] ?? 0, $stats['terminated'] ?? 0, $stats['conflicts'] ?? count($issues),
        ), ['run_id' => $run->id, 'status' => $status, 'dry_run' => $dryRun] + $stats);

        return $run;
    }
}
