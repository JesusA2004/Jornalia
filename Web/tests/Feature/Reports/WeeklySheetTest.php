<?php

use App\Domain\Attendance\WorkdayCalculator;
use App\Domain\Organization\OfficialCompanyData;
use App\Domain\Reports\Builders\WeeklySheets;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Reports\ReportExporter;
use App\Domain\Reports\ReportParameters;
use App\Enums\PunchType;
use App\Models\AttendanceSheet;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LegalEntity;
use App\Models\Position;
use App\Models\ReportExport;
use App\Models\WorkdaySummary;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkforce;

uses(BuildsWorkforce::class);

/**
 * Lista semanal de asistencia para firma (ficha 06) con la semana de la
 * captura de referencia: lunes 23 a domingo 29 de noviembre de 2026.
 */
beforeEach(function () {
    $this->withoutVite();
    $this->seedLegal();
    $root = storage_path('framework/testing/disks/weekly-'.getmypid());
    (new Filesystem)->cleanDirectory($root);
    config(['filesystems.disks.local.root' => $root]);
    Storage::forgetDisk('local');

    $this->org = $this->organization('Mr. Lana');
    $this->org->forceFill(['timezone' => 'America/Mexico_City'])->save();
    $this->hr = $this->userIn($this->org, 'Recursos Humanos', allBranches: true);
    LegalEntity::query()->create(['legal_name' => OfficialCompanyData::LEGAL_NAME, 'rfc' => OfficialCompanyData::RFC, 'fiscal_address' => OfficialCompanyData::FISCAL_ADDRESS, 'active' => true]);

    $branch = Branch::query()->create(['name' => 'Orizaba', 'code' => 'ORI']);
    $dept = Department::query()->create(['name' => 'Subgerencia de sucursal', 'code' => 'SUB']);
    $position = Position::query()->create(['name' => 'Subgerente', 'code' => 'SUBG', 'department_id' => $dept->id]);
    $managerPosition = Position::query()->create(['name' => 'Gerente de sucursal', 'code' => 'GER', 'department_id' => $dept->id]);

    $schedule = $this->schedule('09:00', '19:00', 60);
    $schedule->segments()->create(['day_index' => 5, 'ordinal' => 1, 'starts_at' => '09:00', 'ends_at' => '12:00', 'break_minutes' => 0]);

    $this->boss = $this->employee($this->org, schedule: $schedule, branch: $branch);
    $this->boss->update(['first_name' => 'Jefe', 'last_name' => 'Inmediato', 'employee_number' => '0100']);
    $this->boss->employments()->first()->assignments()->update(['department_id' => $dept->id, 'position_id' => $managerPosition->id]);

    $this->employee = $this->employee($this->org, schedule: $schedule, branch: $branch);
    $this->employee->update(['first_name' => 'Lizette Alejandra', 'last_name' => 'Aguilar', 'second_last_name' => 'Rivas', 'employee_number' => '177']);
    $this->employee->employments()->first()->assignments()->update(['department_id' => $dept->id, 'position_id' => $position->id, 'supervisor_employee_id' => $this->boss->id]);

    // Lunes a viernes con comida; el sábado no se presenta (falta); domingo descanso.
    $days = [
        '2026-11-23' => ['08:55', '14:03', '15:03', '19:00'],
        '2026-11-24' => ['08:51', '13:55', '14:55', '19:00'],
        '2026-11-25' => ['09:00', '14:42', '15:42', '19:00'],
        '2026-11-26' => ['08:55', '13:58', '14:58', '19:00'],
        '2026-11-27' => ['08:59', '13:55', '14:55', '19:00'],
    ];
    foreach ($days as $date => $times) {
        foreach ([PunchType::ClockIn, PunchType::BreakStart, PunchType::BreakEnd, PunchType::ClockOut] as $i => $type) {
            $utc = CarbonImmutable::parse("{$date} {$times[$i]}", 'America/Mexico_City')->utc();
            $this->punchAt($this->employee, $type, $utc->format('Y-m-d H:i:s'));
        }
    }
    $this->travelTo(CarbonImmutable::parse('2026-11-30 09:12:00', 'America/Mexico_City')->utc());

    $this->params = fn (array $extra = []) => ReportParameters::fromArray(['from' => '2026-11-23', 'to' => '2026-11-29', ...$extra], 'America/Mexico_City');
});

it('arma la hoja semanal con marcajes, totales, folio y sello de integridad', function () {
    $sheets = iterator_to_array(app(WeeklySheets::class)->sheets(($this->params)(['employee_ids' => [$this->employee->id]]), $this->hr), false);

    expect($sheets)->toHaveCount(1);
    $sheet = $sheets[0];
    $days = collect($sheet['days'])->keyBy('day_label');

    expect($sheet['week_label'])->toBe('Semana del 23 al 29 de noviembre de 2026')
        ->and($sheet['folio'])->toBe('LSA-2026-48-0177')
        ->and($sheet['seal'])->toHaveLength(64)
        ->and($sheet['short_seal'])->toMatch('/^[0-9a-f]{5}…[0-9a-f]{4}$/u')
        ->and($sheet['boss'])->toBe('Gerente de sucursal Orizaba')
        ->and($days['Lun 23']['clock_in'])->toBe('8:55')
        ->and($days['Lun 23']['meal_out'])->toBe('14:03')
        ->and($days['Lun 23']['meal_back'])->toBe('15:03')
        ->and($days['Lun 23']['clock_out'])->toBe('19:00')
        ->and($days['Lun 23']['incidence'])->toBe('Asistió')
        ->and($days['Sáb 28']['incidence'])->toBe('Falta')
        ->and($days['Sáb 28']['worked_label'])->toBe('0:00')
        ->and($days['Dom 29']['incidence'])->toBe('Descanso')
        ->and($days['Dom 29']['worked_label'])->toBe('—')
        ->and($sheet['totals']['absences'])->toBe('1 falta')
        ->and($sheet['totals']['late'])->toBe('0 min');

    // El sello depende del contenido: la misma hoja produce el mismo sello.
    $again = iterator_to_array(app(WeeklySheets::class)->sheets(($this->params)(['employee_ids' => [$this->employee->id]]), $this->hr), false);
    expect($again[0]['seal'])->toBe($sheet['seal']);
});

it('genera el PDF por lote (una hoja por colaborador) y registra cada hoja para el control de firma', function () {
    $this->actingAs($this->hr)->post('/reportes/exportar', [
        'report' => 'lista_semanal', 'format' => 'pdf', 'from' => '2026-11-23', 'to' => '2026-11-29',
    ])->assertRedirect();

    $export = ReportExport::query()->latest('id')->firstOrFail();
    expect($export->status)->toBe('completed')
        ->and($export->row_count)->toBe(2);

    $path = Storage::disk('local')->path($export->path);
    expect(file_get_contents($path))->toStartWith('%PDF');
    if ($copy = env('WEEKLY_SHEET_SAMPLE')) {
        copy($path, $copy);
    }

    $sheets = AttendanceSheet::query()->orderBy('folio')->get();
    expect($sheets)->toHaveCount(2)
        ->and($sheets->pluck('folio')->all())->toContain('LSA-2026-48-0177')
        ->and($sheets->every(fn ($s) => $s->status === AttendanceSheet::PENDING))->toBeTrue();

    // Reimprimir no duplica: cuenta la generación.
    $this->actingAs($this->hr)->post('/reportes/exportar', [
        'report' => 'lista_semanal', 'format' => 'pdf', 'from' => '2026-11-23', 'to' => '2026-11-29', 'employee_ids' => [$this->employee->id],
    ])->assertRedirect();
    expect(AttendanceSheet::query()->count())->toBe(2)
        ->and(AttendanceSheet::query()->where('employee_id', $this->employee->id)->value('generations'))->toBe(2);
});

it('registra la lista entregada firmada con su escaneo y la quita de pendientes', function () {
    $this->actingAs($this->hr)->post('/reportes/exportar', [
        'report' => 'lista_semanal', 'format' => 'pdf', 'from' => '2026-11-23', 'to' => '2026-11-29', 'employee_ids' => [$this->employee->id],
    ]);
    $sheet = AttendanceSheet::query()->firstOrFail();

    $this->actingAs($this->hr)->get('/reportes/lista_semanal?from=2026-11-23&to=2026-11-29')
        ->assertInertia(fn (Assert $page) => $page
            ->where('sheet_control.summary.pending', 1)
            ->where('sheet_control.summary.signed', 0)
            ->where('sheet_control.sheets.0.folio', 'LSA-2026-48-0177')
            ->where('sheet_control.sheets.0.overdue', true));

    $this->actingAs($this->hr)->post("/reportes/listas-semanales/{$sheet->id}/firmada", [
        'file' => UploadedFile::fake()->create('lista.pdf', 120, 'application/pdf'),
    ])->assertRedirect()->assertSessionHasNoErrors();

    $sheet->refresh();
    expect($sheet->status)->toBe(AttendanceSheet::SIGNED)
        ->and($sheet->signed_attachment_id)->not->toBeNull()
        ->and($sheet->signed_seal)->toBe($sheet->seal)
        ->and(AuditLog::query()->where('action', 'attendance_sheet.signed_registered')->exists())->toBeTrue();

    $this->actingAs($this->hr)->get('/reportes/lista_semanal?from=2026-11-23&to=2026-11-29')
        ->assertInertia(fn (Assert $page) => $page->where('sheet_control.summary.pending', 0)->where('sheet_control.summary.signed', 1));
    $this->actingAs($this->hr)->get("/reportes/listas-semanales/{$sheet->id}/escaneo")->assertOk();
});

it('sin el permiso no se registran listas firmadas', function () {
    $this->actingAs($this->hr)->post('/reportes/exportar', [
        'report' => 'lista_semanal', 'format' => 'pdf', 'from' => '2026-11-23', 'to' => '2026-11-29', 'employee_ids' => [$this->employee->id],
    ]);
    $sheet = AttendanceSheet::query()->firstOrFail();
    $viewer = $this->userIn($this->org, 'Dirección', allBranches: true);

    $this->actingAs($viewer)->post("/reportes/listas-semanales/{$sheet->id}/firmada", [
        'file' => UploadedFile::fake()->create('lista.pdf', 10, 'application/pdf'),
    ])->assertForbidden();
    expect($sheet->refresh()->status)->toBe(AttendanceSheet::PENDING);
});

it('Excel y CSV de la lista semanal llevan el encabezado institucional con domicilio fiscal', function () {
    $dataset = app(ReportExporter::class)->dataset(ReportCatalog::definition('lista_semanal'), ($this->params)(), $this->hr, app(CurrentOrganization::class)->require(), 'REP-PRUEBA');
    $lines = collect($dataset->header->lines())->mapWithKeys(fn ($l) => [$l[0] => $l[1]]);

    expect($lines['Razón social'])->toBe(OfficialCompanyData::LEGAL_NAME)
        ->and($lines['RFC'])->toBe(OfficialCompanyData::RFC)
        ->and($lines['Domicilio fiscal'])->toBe(OfficialCompanyData::FISCAL_ADDRESS)
        ->and($dataset->header->systemLogoPath)->toEndWith('mrclock.png');

    $rows = [];
    foreach ($dataset->rows() as $row) {
        if ($row->kind === 'row') {
            $rows[] = $row->values;
        }
    }
    expect($rows)->toHaveCount(14)
        ->and(collect($rows)->where('employee_id', $this->employee->id)->firstWhere('day_label', 'Lun 23')['meal_out'])->toBe('14:03');
});

it('filtra por selección múltiple de colaboradores y por estado del colaborador', function () {
    $only = iterator_to_array(app(WeeklySheets::class)->sheets(($this->params)(['employee_ids' => [$this->boss->id]]), $this->hr), false);
    expect($only)->toHaveCount(1)->and($only[0]['employee_id'])->toBe($this->boss->id);

    Employee::query()->whereKey($this->boss->id)->update(['status' => 'inactive']);
    $active = iterator_to_array(app(WeeklySheets::class)->sheets(($this->params)(['employee_status' => 'active']), $this->hr), false);
    $inactive = iterator_to_array(app(WeeklySheets::class)->sheets(($this->params)(['employee_status' => 'inactive']), $this->hr), false);
    expect(array_column($active, 'employee_id'))->toBe([$this->employee->id])
        ->and(array_column($inactive, 'employee_id'))->toBe([$this->boss->id]);
});

it('un día con permiso por hora aprobado aparece como «Retardo justificado» en la columna INCIDENCIA', function () {
    // Proyección del día con la justificación que deja el permiso aprobado.
    app(WorkdayCalculator::class)->compute($this->employee, '2026-11-24');
    WorkdaySummary::query()->where('employee_id', $this->employee->id)->whereDate('date', '2026-11-24')->update(['justification' => 'late']);

    $sheets = iterator_to_array(app(WeeklySheets::class)->sheets(($this->params)(['employee_ids' => [$this->employee->id]]), $this->hr), false);
    $days = collect($sheets[0]['days'])->keyBy('day_label');

    expect($days['Mar 24']['incidence'])->toBe('Retardo justificado')
        ->and($days['Lun 23']['incidence'])->toBe('Asistió');
});
