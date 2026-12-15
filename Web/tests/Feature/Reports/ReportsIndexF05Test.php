<?php

use App\Domain\Reports\ReportCatalog;
use App\Domain\Reports\ReportExporter;
use App\Domain\Reports\ReportParameters;
use App\Domain\Reports\Support\EmployeeGroups;
use App\Enums\PunchType;
use App\Models\Punch;
use App\Models\ReportExport;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkforce;

uses(BuildsWorkforce::class);

/**
 * Ficha 05: índice de Reportes, «Entradas y salidas del día», «Reporte para
 * inspección laboral» y filtros comunes.
 */
beforeEach(function () {
    $this->withoutVite();
    $this->seedLegal();
    $root = storage_path('framework/testing/disks/reports-f05-'.getmypid());
    (new Filesystem)->cleanDirectory($root);
    config(['filesystems.disks.local.root' => $root]);
    Storage::forgetDisk('local');
    $this->org = $this->organization('Comercial Lana');
    $this->org->forceFill(['timezone' => 'America/Mexico_City'])->save();
    $this->hr = $this->userIn($this->org, 'Recursos Humanos', allBranches: true);
    $this->employee = $this->employee($this->org, schedule: $this->schedule());

    // Martes 17/11/2026: 09:25 entrada (retardo), 14:00–15:00 comida, 18:00 salida.
    $this->punchAt($this->employee, PunchType::ClockIn, '2026-11-17 15:25:00');
    $this->punchAt($this->employee, PunchType::BreakStart, '2026-11-17 20:00:00');
    $this->punchAt($this->employee, PunchType::BreakEnd, '2026-11-17 21:00:00');
    $this->punchAt($this->employee, PunchType::ClockOut, '2026-11-18 00:00:00');
    $this->travelTo(CarbonImmutable::parse('2026-11-23 18:00:00', 'UTC'));

    $this->dataset = fn (string $key, array $extra = []) => app(ReportExporter::class)->dataset(
        ReportCatalog::definition($key),
        ReportParameters::fromArray(['from' => '2026-11-17', 'to' => '2026-11-17', ...$extra], 'America/Mexico_City'),
        $this->hr, app(CurrentOrganization::class)->require(), 'REP-PRUEBA',
    );
    $this->rows = function ($dataset): array {
        $out = [];
        foreach ($dataset->rows() as $row) {
            if ($row->kind === 'row') {
                $out[] = $row->values;
            }
        }

        return $out;
    };
});

it('el índice muestra las 8 tarjetas en orden (Registro de asistencia primero) y los filtros comunes', function () {
    $this->actingAs($this->hr)->get('/reportes')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('reportes/Index')
            ->where('catalog.0.title', 'Registro de asistencia')
            ->where('catalog.1.title', 'Asistencias')
            ->where('catalog.1.description', 'Entradas, salidas y tiempo trabajado por día · equivale a «Hojas de asistencia»')
            ->where('catalog.2.title', 'Entradas y salidas del día')
            ->where('catalog.3.title', 'Lista semanal para firma')
            ->where('catalog.4.title', 'Incidencias')
            ->where('catalog.5.title', 'Horas extra')
            ->where('catalog.6.title', 'Nómina NOI')
            ->where('catalog.7.title', 'Reporte para inspección laboral')
            ->has('catalog', 8)
            ->has('options.branches')->has('options.departments')->has('options.positions')
            ->has('options.groups')->has('options.employees')->has('options.employee_statuses', 2)
            ->where('options.employee_total', 1));
});

it('«Entradas y salidas del día» lista cada marcaje con tipo, origen, hora y puntualidad', function () {
    $rows = ($this->rows)(($this->dataset)('entradas_salidas'));

    expect(array_column($rows, 'punch_type'))->toBe(['Entrada', 'Salida a comer', 'Regreso', 'Salida'])
        ->and($rows[0]['origin'])->toBe('Web')
        ->and($rows[0]['time'])->toBe('2026-11-17T15:25:00Z')
        ->and($rows[0]['punctuality'])->toStartWith('Retardo')
        ->and($rows[3]['punctuality'])->toBe('En horario')
        ->and($rows[1]['punctuality'])->toBe('—');
});

it('el reporte para inspección laboral lee los marcajes originales y verifica la integridad sin modificarlos', function () {
    $before = Punch::query()->count();
    $dataset = ($this->dataset)('inspeccion_laboral');
    $rows = ($this->rows)($dataset);

    expect($rows)->toHaveCount(4)
        ->and($rows[0]['hash'])->toHaveLength(64)
        ->and($dataset->integrity)->not->toBeNull()
        ->and(collect($dataset->integrity['chains'])->every(fn ($c) => $c['valid'] === true))->toBeTrue()
        ->and(Punch::query()->count())->toBe($before);
});

it('filtra por grupo del colaborador (y no restringe si el esquema aún no tiene grupo)', function () {
    EmployeeGroups::flush();
    if (EmployeeGroups::source() === null) {
        expect(($this->rows)(($this->dataset)('entradas_salidas', ['group' => 'A'])))->toHaveCount(4)
            ->and(EmployeeGroups::options($this->org->id))->toBe([]);

        return;
    }

    $group = DB::table('employee_groups')->insertGetId(['organization_id' => $this->org->id, 'name' => 'Grupo Norte', 'code' => 'GN', 'created_at' => now(), 'updated_at' => now()]);
    $other = DB::table('employee_groups')->insertGetId(['organization_id' => $this->org->id, 'name' => 'Grupo Sur', 'code' => 'GS', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('employment_assignments')->where('employment_id', $this->employee->employments()->value('id'))->update(['employee_group_id' => $group]);

    expect(($this->rows)(($this->dataset)('entradas_salidas', ['group' => (string) $group])))->toHaveCount(4)
        ->and(($this->rows)(($this->dataset)('entradas_salidas', ['group' => (string) $other])))->toHaveCount(0)
        ->and(($this->rows)(($this->dataset)('asistencia_detallada', ['group' => (string) $other])))->toHaveCount(0)
        ->and(array_column(EmployeeGroups::options($this->org->id), 'label'))->toBe(['Grupo Norte', 'Grupo Sur']);
});

it('la vista previa acepta la selección múltiple y rechaza colaboradores fuera del alcance', function () {
    $this->actingAs($this->hr)->get("/reportes/entradas_salidas?from=2026-11-17&to=2026-11-17&employee_ids[]={$this->employee->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('filters.employee_ids', [(string) $this->employee->id])->where('rows.total', 4));

    $this->actingAs($this->hr)->get('/reportes/entradas_salidas?from=2026-11-17&to=2026-11-17&employee_ids[]=999999')->assertNotFound();
});

it('el PDF y el Excel llevan el encabezado institucional sólo con el logotipo de Mr. Clock', function () {
    $this->actingAs($this->hr)->post('/reportes/exportar', ['report' => 'entradas_salidas', 'format' => 'pdf', 'from' => '2026-11-17', 'to' => '2026-11-17'])->assertRedirect();
    $this->actingAs($this->hr)->post('/reportes/exportar', ['report' => 'entradas_salidas', 'format' => 'xlsx', 'from' => '2026-11-17', 'to' => '2026-11-17'])->assertRedirect();

    $pdf = ReportExport::query()->where('format', 'pdf')->latest('id')->firstOrFail();
    expect($pdf->status)->toBe('completed');
    if ($copy = env('REPORT_PDF_SAMPLE')) {
        copy(Storage::disk('local')->path($pdf->path), $copy);
    }

    $dataset = ($this->dataset)('entradas_salidas');
    // No se repiten logotipos: ningún formato muestra el de Mr. Lana.
    foreach (['institutional', 'weekly-sheet', 'attendance-record'] as $view) {
        expect(file_get_contents(resource_path("views/reports/{$view}.blade.php")))->not->toContain('alt="Mr. Lana"');
    }
    expect($dataset->header->systemLogoDataUri())->toStartWith('data:image/png')
        ->and($dataset->header->systemName)->toBe('Mr. Clock')
        ->and(collect($dataset->header->lines())->pluck(0)->all())->toContain('Domicilio fiscal');
});
