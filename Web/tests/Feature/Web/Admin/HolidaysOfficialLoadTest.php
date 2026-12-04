<?php

use App\Domain\Attendance\WorkdayCalculator;
use App\Domain\Compliance\HolidayCoverageMonitor;
use App\Domain\Scheduling\ScheduleResolver;
use App\Enums\PunchType;
use App\Enums\WorkdayStatus;
use App\Models\AuditLog;
use App\Models\ComplianceAlert;
use App\Models\Holiday;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsWorkforce;

/*
| Ficha 07 · Configuración › Días festivos: «Cargar días oficiales LFT» por año,
| jornada electoral «Por confirmar» que no se aplica hasta confirmarse, festivo
| sin falta ni retardo, festivo laborado y alerta de Cumplimiento si al 1 de
| diciembre falta el año siguiente. Todo con bitácora.
*/

uses(BuildsWorkforce::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seedLegal();
    $this->org = $this->organization();
    $this->hr = $this->userIn($this->org, 'Administrador RH', allBranches: true);
    $this->platform = $this->userIn($this->org, 'Administrador de plataforma', allBranches: true);
});

it('carga los días oficiales del art. 74 y la jornada electoral por confirmar, sin duplicar', function () {
    $this->actingAs($this->platform)->post('/configuracion/festivos/cargar-oficiales', ['year' => 2027])->assertForbidden();

    $this->actingAs($this->hr)->post('/configuracion/festivos/cargar-oficiales', ['year' => 2027])
        ->assertRedirect('/configuracion/festivos?year=2027');
    $this->actingAs($this->hr)->post('/configuracion/festivos/cargar-oficiales', ['year' => 2027]);

    $dates = Holiday::query()->effectiveFor($this->org->id)->whereYear('date', 2027)->orderBy('date')->get();
    expect($dates->pluck('date')->map->toDateString()->all())->toBe([
        '2027-01-01', '2027-02-01', '2027-03-15', '2027-05-01', '2027-06-06', '2027-09-16', '2027-11-15', '2027-12-25',
    ]);

    $electoral = $dates->firstWhere('code', 'ELECTORAL_FEDERAL');
    expect($electoral->pending_confirmation)->toBeTrue()
        ->and($electoral->organization_id)->toBe($this->org->id)
        ->and($electoral->legal_basis)->toBe('LFT art. 74 fr. IX')
        ->and(AuditLog::query()->where('action', 'holiday.official_loaded')->count())->toBe(2);

    $this->actingAs($this->hr)->get('/configuracion/festivos?year=2027')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('configuracion/Holidays')
            ->has('holidays', 8)
            ->where('holidays.4.pending_confirmation', true));
});

it('un festivo por confirmar no se aplica hasta que RH lo confirma', function () {
    $this->actingAs($this->hr)->post('/configuracion/festivos/cargar-oficiales', ['year' => 2027]);
    $employee = $this->employee($this->org, schedule: $this->schedule(days: [0, 1, 2, 3, 4, 5, 6]));
    $electoral = Holiday::query()->where('code', 'ELECTORAL_FEDERAL')->firstOrFail();
    $resolver = app(ScheduleResolver::class);

    expect($resolver->holidayOn($employee, '2027-06-06'))->toBeNull();

    $this->actingAs($this->platform)->post("/configuracion/festivos/{$electoral->id}/confirmar")->assertForbidden();
    $this->actingAs($this->hr)->post("/configuracion/festivos/{$electoral->id}/confirmar")->assertSessionHasNoErrors();

    expect($electoral->fresh()->pending_confirmation)->toBeFalse()
        ->and($resolver->holidayOn($employee->fresh(), '2027-06-06')?->id)->toBe($electoral->id)
        ->and(AuditLog::query()->where('action', 'holiday.confirmed')->exists())->toBeTrue();
});

it('el festivo no genera falta ni retardo y, si se trabaja, queda como festivo laborado', function () {
    $this->actingAs($this->hr)->post('/configuracion/festivos/cargar-oficiales', ['year' => 2026]);
    $employee = $this->employee($this->org, schedule: $this->schedule(), hiredOn: '2023-01-10');
    $other = $this->employee($this->org, schedule: $this->schedule(), hiredOn: '2023-01-10');
    $calc = app(WorkdayCalculator::class);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 18:00:00', 'UTC'));

    // 16-nov-2026 (tercer lunes de noviembre, art. 74 fr. VI).
    expect($calc->compute($employee->fresh(), '2026-11-16')->status)->toBe(WorkdayStatus::Holiday);

    $this->punchAt($other, PunchType::ClockIn, '2026-11-16 15:30:00');
    $this->punchAt($other, PunchType::ClockOut, '2026-11-17 00:00:00');
    $worked = $calc->compute($other->fresh(), '2026-11-16');
    expect($worked->status)->toBe(WorkdayStatus::HolidayWorked)
        ->and($worked->status->label())->toBe('Festivo laborado')
        ->and($worked->late_minutes)->toBe(0)
        ->and(ComplianceAlert::query()->where('rule_code', 'holiday_worked')->where('employee_id', $other->id)->exists())->toBeTrue();
});

it('alerta en Cumplimiento si al 1 de diciembre falta el año siguiente y se cierra al cargarlo', function () {
    $monitor = app(HolidayCoverageMonitor::class);
    // Instalación sin el año siguiente cargado (la precarga mensual aún no corre).
    DB::table('holidays')->whereYear('date', 2027)->delete();

    // Antes de diciembre no se alerta.
    expect($monitor->evaluate($this->org, CarbonImmutable::parse('2026-11-30 18:00:00', 'UTC'))['opened'])->toBeFalse();

    $result = $monitor->evaluate($this->org, CarbonImmutable::parse('2026-12-02 18:00:00', 'UTC'));
    expect($result['opened'])->toBeTrue()
        ->and($result['missing'])->toContain('ANIO_NUEVO', 'NAVIDAD');
    $alert = ComplianceAlert::query()->where('rule_code', HolidayCoverageMonitor::RULE)->sole();
    expect($alert->employee_id)->toBeNull()->and($alert->status)->toBe('open');

    // Idempotente.
    $monitor->evaluate($this->org, CarbonImmutable::parse('2026-12-03 18:00:00', 'UTC'));
    expect(ComplianceAlert::query()->where('rule_code', HolidayCoverageMonitor::RULE)->count())->toBe(1);

    $this->actingAs($this->hr)->post('/configuracion/festivos/cargar-oficiales', ['year' => 2027]);
    expect($monitor->evaluate($this->org, CarbonImmutable::parse('2026-12-04 18:00:00', 'UTC'))['resolved'])->toBeTrue()
        ->and($alert->fresh()->status)->toBe('resolved');

    $this->artisan('cumplimiento:festivos')->assertSuccessful();
});
