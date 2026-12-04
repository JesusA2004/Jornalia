<?php

use App\Domain\Reports\ReportCatalog;
use App\Domain\Reports\ReportExporter;
use App\Domain\Reports\ReportParameters;
use App\Enums\PunchType;
use App\Models\Holiday;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Tests\Concerns\BuildsWorkforce;

uses(BuildsWorkforce::class);

/**
 * Ficha 07, punto 5: el festivo laborado se envía a NOI como pago adicional
 * doble (art. 75 LFT), un movimiento por día con estado `holiday_worked`.
 */
it('exporta a NOI el festivo laborado con su concepto', function () {
    $this->seedLegal();
    $org = $this->organization('Comercial Lana');
    $org->forceFill(['timezone' => 'America/Mexico_City'])->save();
    $hr = $this->userIn($org, 'Recursos Humanos', allBranches: true);
    $employee = $this->employee($org, schedule: $this->schedule());
    Holiday::query()->create(['organization_id' => $org->id, 'date' => '2026-11-18', 'code' => 'EMPRESA', 'name' => 'Aniversario', 'kind' => 'company', 'is_mandatory_rest' => true]);

    // Miércoles festivo trabajado 09:00–18:00.
    $this->punchAt($employee, PunchType::ClockIn, '2026-11-18 15:00:00');
    $this->punchAt($employee, PunchType::ClockOut, '2026-11-19 00:00:00');
    $this->travelTo(CarbonImmutable::parse('2026-11-23 18:00:00', 'UTC'));

    $dataset = app(ReportExporter::class)->dataset(
        ReportCatalog::definition('noi_incidencias'),
        ReportParameters::fromArray(['from' => '2026-11-18', 'to' => '2026-11-18'], 'America/Mexico_City'),
        $hr, app(CurrentOrganization::class)->require(), 'REP-PRUEBA',
    );
    $rows = [];
    foreach ($dataset->rows() as $row) {
        if ($row->kind === 'row') {
            $rows[] = $row->values;
        }
    }

    $holiday = collect($rows)->firstWhere('concept_code', 'FESTIVO_LABORADO');
    expect($holiday)->not->toBeNull()
        ->and($holiday['date'])->toBe('2026-11-18')
        ->and($holiday['unit'])->toBe('Días')
        ->and($holiday['quantity'])->toBe('1')
        ->and(collect($rows)->where('concept_code', 'FESTIVO_LABORADO'))->toHaveCount(1);
});
