<?php

use App\Domain\Attendance\EmployeeAttendanceSheet;
use App\Enums\PunchType;
use App\Models\Punch;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkforce;

/*
| Ficha 04 de RH: Asistencias › Por colaborador (equivale a «Registros» de Time).
| Cálculo en backend a partir de la jornada; sin agregar ni editar marcajes.
*/

uses(BuildsWorkforce::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seedLegal();
    $this->org = $this->organization('Mr. Lana');
    $this->admin = $this->userIn($this->org, 'Administrador RH', allBranches: true);
    $this->worker = $this->employee($this->org, schedule: $this->schedule('09:00', '18:00', 60));

    // Semana lun 23 – dom 29 nov 2026 (hora local UTC-6).
    $this->punchAt($this->worker, PunchType::ClockIn, '2026-11-23 14:55:00');
    $this->punchAt($this->worker, PunchType::ClockOut, '2026-11-24 00:00:00');
    $this->punchAt($this->worker, PunchType::ClockIn, '2026-11-24 15:30:00');
    $this->punchAt($this->worker, PunchType::ClockOut, '2026-11-25 00:00:00');
    $this->travelTo(CarbonImmutable::parse('2026-11-28 18:00:00', 'UTC'));
});

it('calcula la semana por colaborador en backend con faltas, retardos y saldo', function () {
    $punches = Punch::query()->count();

    $this->actingAs($this->admin)
        ->get('/asistencias?tab=colaborador&employee_id='.$this->worker->id.'&period=week&date=2026-11-25')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('asistencias/Index')
            ->where('tab', 'colaborador')
            ->where('sheet.period', 'week')
            ->where('sheet.from', '2026-11-23')
            ->where('sheet.to', '2026-11-29')
            ->where('sheet.employee.id', $this->worker->id)
            ->has('sheet.days', 7)
            ->where('sheet.days.0.result.label', 'Asistido')
            ->where('sheet.days.0.day_type_label', 'laborable')
            ->where('sheet.days.0.punches', ['8:55', '18:00'])
            ->where('sheet.days.0.scheduled_minutes', 480)
            ->where('sheet.days.1.status', 'late')
            ->where('sheet.days.1.can_capture_incidence', true)
            ->where('sheet.days.2.result.label', 'Falta')
            ->where('sheet.days.2.attended_minutes', 0)
            ->where('sheet.days.2.balance_minutes', -480)
            ->where('sheet.days.5.day_type', 'rest')
            ->where('sheet.days.5.scheduled_minutes', null)
            ->where('sheet.totals.absences', 3)
            ->where('sheet.totals.lates', 1)
            ->where('sheet.totals.scheduled_minutes', 2400)
            ->where('sheet.schedule.summary', 'L–V 9:00–18:00 (comida 1 h)')
            ->where('sheet.schedule.tolerance_minutes', 10)
            ->where('sheet.schedule.break_minutes', 60)
            ->where('can.capture_incidence', true));

    // Sólo lectura: la consulta no crea ni modifica marcajes.
    expect(Punch::query()->count())->toBe($punches);
});

it('resuelve quincena, mes y rango libre', function () {
    $anchor = CarbonImmutable::parse('2026-11-18');

    expect(array_map(fn ($d) => $d instanceof CarbonImmutable ? $d->toDateString() : $d, EmployeeAttendanceSheet::bounds('fortnight', $anchor)))
        ->toBe(['2026-11-16', '2026-11-30', 'fortnight'])
        ->and(array_map(fn ($d) => $d instanceof CarbonImmutable ? $d->toDateString() : $d, EmployeeAttendanceSheet::bounds('fortnight', CarbonImmutable::parse('2026-11-03'))))
        ->toBe(['2026-11-01', '2026-11-15', 'fortnight'])
        ->and(array_map(fn ($d) => $d instanceof CarbonImmutable ? $d->toDateString() : $d, EmployeeAttendanceSheet::bounds('month', $anchor)))
        ->toBe(['2026-11-01', '2026-11-30', 'month'])
        ->and(array_map(fn ($d) => $d instanceof CarbonImmutable ? $d->toDateString() : $d, EmployeeAttendanceSheet::bounds('range', $anchor, '2026-11-01', '2027-03-01')))
        ->toBe(['2026-11-01', '2027-01-01', 'range']);
});

it('respeta el alcance: no muestra colaboradores fuera de la sucursal ni de otra empresa', function () {
    $manager = $this->userIn($this->org, 'Gerente de sucursal');
    $this->actingAs($manager)
        ->get('/asistencias?tab=colaborador&employee_id='.$this->worker->id)
        ->assertNotFound();

    $other = $this->organization('Otra empresa');
    $foreign = $this->employee($other);
    $this->actingInOrganization($this->org);
    $this->actingAs($this->admin)
        ->get('/asistencias?tab=colaborador&employee_id='.$foreign->id)
        ->assertNotFound();
});

it('sin colaborador elegido muestra la hoja vacía', function () {
    $this->actingAs($this->admin)->get('/asistencias?tab=colaborador')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('sheet.employee', null)->has('sheet.days', 0));
});
