<?php

namespace App\Console\Commands;

use App\Domain\Compliance\HolidayCoverageMonitor;
use App\Models\Organization;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Alerta en Cumplimiento si en diciembre no están cargados los festivos del año siguiente.
 */
#[Signature('cumplimiento:festivos {--organizacion= : ID de organización (todas si se omite)}')]
#[Description('Alerta si a partir del 1 de diciembre faltan los días festivos del año siguiente')]
final class HolidayCoverageCommand extends Command
{
    public function handle(HolidayCoverageMonitor $monitor): int
    {
        $orgs = Organization::query()
            ->when($this->option('organizacion'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        foreach ($orgs as $org) {
            $r = $monitor->evaluate($org);
            $this->info("{$org->name}: ".($r['missing'] === [] ? 'festivos completos.' : count($r['missing']).' día(s) por cargar.'));
        }

        return self::SUCCESS;
    }
}
