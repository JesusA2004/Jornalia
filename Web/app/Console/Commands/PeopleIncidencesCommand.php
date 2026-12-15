<?php

namespace App\Console\Commands;

use App\Domain\Integrations\People\HttpPeopleIncidenceSource;
use App\Domain\Integrations\People\PeopleIncidenceReceiver;
use App\Models\IntegrationRun;
use App\Models\Organization;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('people:incidencias {--organizacion= : ID de organización (por defecto, las que tienen API de personal o colaboradores vinculados)}')]
#[Description('Recibe de la API de personal las incidencias, permisos, incapacidades y vacaciones aprobados (idempotente)')]
final class PeopleIncidencesCommand extends Command
{
    public function handle(PeopleIncidenceReceiver $receiver, HttpPeopleIncidenceSource $source, CurrentOrganization $current): int
    {
        // Organizaciones con API de personal propia o con colaboradores ya vinculados.
        $orgs = Organization::query()
            ->when($this->option('organizacion'), fn ($q, $id) => $q->whereKey($id),
                fn ($q) => $q->where(fn ($w) => $w
                    ->whereIn('id', fn ($s) => $s->select('organization_id')->from('employees')->where('external_source', 'people'))
                    ->orWhereIn('id', fn ($s) => $s->select('organization_id')->from('personnel_api_connections')->where('is_active', true))))
            ->get();

        foreach ($orgs as $org) {
            if (! $current->runAs($org, fn () => $source->isConfigured())) {
                $this->warn("{$org->name}: API de personal sin configurar; no se ejecutó nada.");

                continue;
            }
            $run = $current->runAs($org, fn () => $receiver->run($source));
            if (! $run instanceof IntegrationRun) {
                continue;
            }
            /** @var array<string, int> $stats */
            $stats = (array) $run->stats;
            $this->line("{$org->name}: {$run->status} · nuevas ".($stats['created'] ?? 0).', canceladas '.($stats['cancelled'] ?? 0).', errores '.($stats['errors'] ?? 0));
        }

        return self::SUCCESS;
    }
}
