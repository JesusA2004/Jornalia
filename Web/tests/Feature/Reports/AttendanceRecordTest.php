<?php

use App\Domain\Organization\OfficialCompanyData;
use App\Domain\Reports\Builders\AttendanceRecords;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Reports\ReportParameters;
use App\Enums\PunchType;
use App\Models\Branch;
use App\Models\Department;
use App\Models\LegalEntity;
use App\Models\Position;
use App\Models\Punch;
use App\Models\ReportExport;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsWorkforce;

uses(BuildsWorkforce::class);

/**
 * «Registro de asistencia» con el formato del registro de RH (TimeWork):
 * semana del lunes 23 al domingo 29 de noviembre de 2026.
 */
beforeEach(function () {
    $this->withoutVite();
    $this->seedLegal();
    $root = storage_path('framework/testing/disks/record-'.getmypid());
    (new Filesystem)->cleanDirectory($root);
    config(['filesystems.disks.local.root' => $root]);
    Storage::forgetDisk('local');

    $this->org = $this->organization('Mr. Lana');
    $this->org->forceFill(['timezone' => 'America/Mexico_City'])->save();
    $this->hr = $this->userIn($this->org, 'Recursos Humanos', allBranches: true);
    LegalEntity::query()->create(['legal_name' => OfficialCompanyData::LEGAL_NAME, 'rfc' => OfficialCompanyData::RFC, 'fiscal_address' => OfficialCompanyData::FISCAL_ADDRESS, 'active' => true]);

    $branch = Branch::query()->create(['name' => 'CORPORATIVO', 'code' => 'CORP']);
    $dept = Department::query()->create(['name' => 'Recursos Humanos', 'code' => 'RH']);
    $position = Position::query()->create(['name' => 'Reclutador', 'code' => 'REC', 'department_id' => $dept->id]);

    // Lunes a viernes 9:00–18:00 con una hora de comida (jornada de 8 h).
    $schedule = $this->schedule('09:00', '18:00', 60);
    $this->employee = $this->employee($this->org, schedule: $schedule, branch: $branch);
    $this->employee->update(['first_name' => 'Blanca Cecilia', 'last_name' => 'Cruz', 'second_last_name' => 'Ruiz', 'employee_number' => '4']);
    $this->employee->employments()->first()->assignments()->update(['department_id' => $dept->id, 'position_id' => $position->id]);

    $days = [
        '2026-11-23' => [[PunchType::ClockIn, '08:48'], [PunchType::BreakStart, '13:51'], [PunchType::BreakEnd, '15:06'], [PunchType::ClockOut, '18:09']],
        '2026-11-24' => [[PunchType::ClockIn, '09:16'], [PunchType::ClockOut, '14:24']],
        // Omisión de checada: sólo entrada. No se completa.
        '2026-11-25' => [[PunchType::ClockIn, '09:44']],
        // Jueves 26: falta.
        '2026-11-27' => [[PunchType::ClockIn, '09:00'], [PunchType::ClockOut, '18:00']],
    ];
    foreach ($days as $date => $punches) {
        foreach ($punches as [$type, $time]) {
            $this->punchAt($this->employee, $type, CarbonImmutable::parse("{$date} {$time}", 'America/Mexico_City')->utc()->format('Y-m-d H:i:s'));
        }
    }
    $this->travelTo(CarbonImmutable::parse('2026-11-30 09:12:00', 'America/Mexico_City')->utc());

    $this->params = fn (array $extra = []) => ReportParameters::fromArray(['from' => '2026-11-23', 'to' => '2026-11-29', ...$extra], 'America/Mexico_City');
});

it('está en el catálogo como primer reporte de asistencia', function () {
    $definition = ReportCatalog::definition('registro_asistencia');

    expect($definition)->not->toBeNull()
        ->and($definition->title)->toBe('Registro de asistencia')
        ->and($definition->builder)->toBe('record')
        ->and(array_key_first(ReportCatalog::definitions()))->toBe('registro_asistencia');
});

it('arma la tarjeta con pares de marcajes, estado, tiempo, saldo y retardo', function () {
    $records = iterator_to_array(app(AttendanceRecords::class)->records(($this->params)(['employee_ids' => [$this->employee->id]]), $this->hr), false);

    expect($records)->toHaveCount(1);
    $record = $records[0];
    $days = collect($record['days'])->keyBy('date');

    expect($record['title'])->toBe('4. Blanca Cecilia Cruz Ruiz')
        ->and($record['branch'])->toBe('CORPORATIVO')
        ->and($record['department'])->toBe('Recursos Humanos')
        ->and($record['position'])->toBe('Reclutador');

    $monday = $days['2026-11-23'];
    expect($monday['short'])->toBe('lun. 23 nov. 26')
        ->and($monday['long'])->toBe('lunes 23 noviembre 2026')
        ->and($monday['pairs'])->toBe([['8:48 am', '1:51 pm'], ['3:06 pm', '6:09 pm']])
        ->and($monday['status'])->toBe('Asistido')
        ->and($monday['worked_label'])->toBe('8:06')
        ->and($monday['balance_label'])->toBe('0:06');

    // Retardo y salida anticipada en sus dos subcolumnas.
    $tuesday = $days['2026-11-24'];
    expect($tuesday['pairs'])->toBe([['9:16 am', '2:24 pm']])
        ->and($tuesday['worked_label'])->toBe('5:08')
        ->and($tuesday['balance_label'])->toBe('-2:52')
        ->and($tuesday['late'])->toBeGreaterThan(0)
        ->and($tuesday['early_label'])->toBe('3:36');

    // Omisión de checada: entrada sin salida, tiempo vacío, saldo = − jornada.
    $wednesday = $days['2026-11-25'];
    expect($wednesday['pairs'])->toBe([['9:44 am', '']])
        ->and($wednesday['status'])->toBe('Omisión de checada')
        ->and($wednesday['worked_label'])->toBe('')
        ->and($wednesday['balance_label'])->toBe('-8:00');

    expect($days['2026-11-26']['status'])->toBe('Falta')
        ->and($days['2026-11-26']['pairs'])->toBe([])
        ->and($days['2026-11-26']['balance_label'])->toBe('')
        ->and($days['2026-11-28']['status'])->toBe('Descanso')
        ->and($days['2026-11-29']['status'])->toBe('Descanso');

    // 8:06 + 5:08 + 9:00 = 22:14; saldo 0:06 − 2:52 − 8:00 + 1:00 = −9:46.
    expect($record['totals'])->toMatchArray([
        'worked' => '22:14',
        'worked_decimal' => '22.23',
        'balance' => '-9:46',
        'balance_decimal' => '-9.77',
        'absences' => 1,
        'attendance' => '80%',
    ]);
});

it('genera el PDF por lote sin tocar los marcajes', function () {
    $before = Punch::query()->count();

    $this->actingAs($this->hr)->post('/reportes/exportar', [
        'report' => 'registro_asistencia', 'format' => 'pdf', 'from' => '2026-11-23', 'to' => '2026-11-29',
    ])->assertRedirect();

    $export = ReportExport::query()->latest('id')->firstOrFail();
    expect($export->status)->toBe('completed')
        ->and($export->row_count)->toBe(7);

    $path = Storage::disk('local')->path($export->path);
    expect(file_get_contents($path))->toStartWith('%PDF')
        ->and(Punch::query()->count())->toBe($before);
    if ($copy = env('ATTENDANCE_RECORD_SAMPLE')) {
        copy($path, $copy);
    }

    // Excel con las mismas filas día por día.
    $this->actingAs($this->hr)->post('/reportes/exportar', [
        'report' => 'registro_asistencia', 'format' => 'xlsx', 'from' => '2026-11-23', 'to' => '2026-11-29',
    ])->assertRedirect();
    expect(ReportExport::query()->latest('id')->firstOrFail()->status)->toBe('completed');
});
