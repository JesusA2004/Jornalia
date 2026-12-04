<?php

use App\Domain\Attendance\WorkdayCalculator;
use App\Enums\ApprovalStatus;
use App\Enums\PunchType;
use App\Enums\WorkdayStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Incidence;
use App\Models\IncidenceType;
use App\Models\Punch;
use App\Models\RectificationRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsWorkforce;

uses(BuildsWorkforce::class);

/*
| Fichas 01 y 02 de RH: «Nueva incidencia» (incapacidad, permiso, falta
| justificada, falta por sanción y omisión de checada), persona que autoriza,
| ST-7, tope de 8 días de la suspensión y permiso por hora que justifica el
| retardo sin tocar el marcaje original.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->seedLegal();
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-11-18 18:00:00', 'UTC'));
    $this->org = $this->organization();
    $this->hr = $this->userIn($this->org, 'Recursos Humanos', allBranches: true);
    $this->employee = $this->employee($this->org, schedule: $this->schedule(), hiredOn: '2023-01-10');
    $this->manager = $this->userIn($this->org, 'Gerente de sucursal');
    $this->manager->branches()->attach(Branch::query()->where('code', 'MATRIZ')->value('id'), ['organization_id' => $this->org->id]);
});

function f01Type(string $code): IncidenceType
{
    return IncidenceType::query()->where('code', $code)->firstOrFail();
}

function f01Pdf(string $name = 'archivo.pdf'): UploadedFile
{
    return UploadedFile::fake()->create($name, 30, 'application/pdf');
}

it('agrega al catálogo los permisos por hora y la falta por sanción con su justificante', function () {
    expect(f01Type('PERMISO_LLEGAR_TARDE')->time_window)->toBe('arrival')
        ->and(f01Type('PERMISO_SALIR_TEMPRANO')->time_window)->toBe('departure')
        ->and(f01Type('PERMISO_TARDE_Y_TEMPRANO')->time_window)->toBe('both')
        ->and(f01Type('PERMISO_LLEGAR_TARDE')->evidence_description)->toBe('Constancia de cita, trámite o formato de permiso firmado.')
        ->and(f01Type('FALTA_SANCION')->max_days)->toBe(8)
        ->and(f01Type('FALTA_SANCION')->evidence_kind)->toBe('administrative_record')
        ->and(f01Type('FALTA_SANCION')->employee_requestable)->toBeFalse()
        ->and(f01Type('INCAPACIDAD_RT')->group())->toBe('disability');
});

it('registra una incapacidad con folio, archivo y persona que autoriza', function () {
    $base = [
        'employee_id' => $this->employee->id, 'incidence_type_id' => f01Type('INCAPACIDAD_EG')->id,
        'starts_on' => '2026-12-01', 'ends_on' => '2026-12-03', 'folio' => 'LT 123456',
    ];

    // Sin persona que autoriza ni archivo: no se guarda.
    $this->actingAs($this->manager)->post('/incidencias', $base)->assertSessionHasErrors('authorizer_user_id');
    $this->actingAs($this->manager)->post('/incidencias', $base + ['authorizer_user_id' => $this->hr->id])->assertSessionHasErrors('evidence');
    // Quien captura no puede ser quien autoriza.
    $this->actingAs($this->manager)->post('/incidencias', $base + ['authorizer_user_id' => $this->manager->id, 'evidence' => [f01Pdf()]])
        ->assertSessionHasErrors('authorizer_user_id');
    // Un usuario sin permiso de autorizar tampoco.
    $this->actingAs($this->manager)->post('/incidencias', $base + ['authorizer_user_id' => $this->employee->user_id, 'evidence' => [f01Pdf()]])
        ->assertSessionHasErrors('authorizer_user_id');

    $this->actingAs($this->manager)->post('/incidencias', $base + ['authorizer_user_id' => $this->hr->id, 'evidence' => [f01Pdf('incapacidad_LT123456.pdf')]])
        ->assertRedirect()->assertSessionHasNoErrors();

    $incidence = Incidence::query()->sole();
    expect($incidence->folio)->toBe('LT 123456')
        ->and($incidence->authorizer_user_id)->toBe($this->hr->id)
        ->and($incidence->status)->toBe(ApprovalStatus::Pending)
        ->and($incidence->attachments()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'incidence.submitted')->exists())->toBeTrue();
});

it('exige el formato ST-7 en la incapacidad por riesgo de trabajo', function () {
    $base = [
        'employee_id' => $this->employee->id, 'incidence_type_id' => f01Type('INCAPACIDAD_RT')->id,
        'starts_on' => '2026-12-01', 'ends_on' => '2026-12-05', 'folio' => 'RT998877',
        'authorizer_user_id' => $this->hr->id, 'evidence' => [f01Pdf('incapacidad.pdf')],
    ];

    $this->actingAs($this->manager)->post('/incidencias', $base)->assertSessionHasErrors('st7');
    $this->actingAs($this->manager)->post('/incidencias', $base + ['st7' => [f01Pdf('st7.pdf')]])->assertSessionHasNoErrors();

    $incidence = Incidence::query()->sole();
    expect($incidence->attachments()->pluck('category')->sort()->values()->all())->toBe(['evidence', 'st7']);
});

it('limita la falta por sanción a 8 días con acta administrativa', function () {
    $base = [
        'employee_id' => $this->employee->id, 'incidence_type_id' => f01Type('FALTA_SANCION')->id,
        'starts_on' => '2026-12-01', 'authorizer_user_id' => $this->hr->id,
    ];

    $this->actingAs($this->manager)->post('/incidencias', $base + ['ends_on' => '2026-12-05'])->assertSessionHasErrors('evidence');
    $this->actingAs($this->manager)->post('/incidencias', $base + ['ends_on' => '2026-12-09', 'evidence' => [f01Pdf('acta.pdf')]])
        ->assertSessionHasErrors(['ends_on' => 'La suspensión no puede exceder 8 días (LFT art. 423, fr. X).']);
    $this->actingAs($this->manager)->post('/incidencias', $base + ['ends_on' => '2026-12-08', 'evidence' => [f01Pdf('acta.pdf')]])
        ->assertSessionHasNoErrors();

    expect(Incidence::query()->sole()->ends_on->toDateString())->toBe('2026-12-08');
});

it('el permiso por hora exige la hora autorizada', function () {
    $base = [
        'employee_id' => $this->employee->id, 'starts_on' => '2026-12-04', 'ends_on' => '2026-12-04',
        'authorizer_user_id' => $this->hr->id, 'evidence' => [f01Pdf('constancia_cita.pdf')],
    ];

    $this->actingAs($this->manager)->post('/incidencias', $base + ['incidence_type_id' => f01Type('PERMISO_LLEGAR_TARDE')->id])
        ->assertSessionHasErrors('authorized_arrival');
    $this->actingAs($this->manager)->post('/incidencias', $base + ['incidence_type_id' => f01Type('PERMISO_TARDE_Y_TEMPRANO')->id, 'authorized_arrival' => '11:00', 'authorized_departure' => '10:00'])
        ->assertSessionHasErrors('authorized_departure');
    $this->actingAs($this->manager)->post('/incidencias', $base + ['incidence_type_id' => f01Type('PERMISO_LLEGAR_TARDE')->id, 'authorized_arrival' => '10:30'])
        ->assertSessionHasNoErrors();

    expect(substr((string) Incidence::query()->sole()->authorized_arrival, 0, 5))->toBe('10:30');
});

it('el permiso aprobado justifica el retardo sin modificar el marcaje original', function () {
    $in = $this->punchAt($this->employee, PunchType::ClockIn, '2026-11-17 16:25:00');  // 10:25 local
    $this->punchAt($this->employee, PunchType::ClockOut, '2026-11-18 00:00:00');      // 18:00 local
    $calc = app(WorkdayCalculator::class);
    $original = $in->fresh()->getAttributes();

    $before = $calc->compute($this->employee->fresh(), '2026-11-17');
    expect($before->status)->toBe(WorkdayStatus::Late)->and($before->late_minutes)->toBe(85);

    $incidence = Incidence::query()->create([
        'employee_id' => $this->employee->id, 'incidence_type_id' => f01Type('PERMISO_LLEGAR_TARDE')->id,
        'starts_on' => '2026-11-17', 'ends_on' => '2026-11-17', 'authorized_arrival' => '10:30',
        'status' => ApprovalStatus::Approved, 'source' => 'manager', 'requested_by' => $this->manager->id,
    ]);

    $after = $calc->compute($this->employee->fresh(), '2026-11-17');
    expect($after->status)->toBe(WorkdayStatus::Present)
        ->and($after->late_minutes)->toBe(0)
        ->and($after->justification)->toBe('late')
        ->and($after->justified_incidence_id)->toBe($incidence->id)
        ->and($after->resultLabel())->toBe('Retardo justificado')
        ->and($in->fresh()->getAttributes())->toBe($original)
        ->and(Punch::query()->count())->toBe(2);

    // Más allá de la hora autorizada (+ tolerancia) sí hay retardo, contado desde esa hora.
    $incidence->forceFill(['authorized_arrival' => '10:00'])->save();
    $late = $calc->compute($this->employee->fresh(), '2026-11-17');
    expect($late->status)->toBe(WorkdayStatus::Late)
        ->and($late->late_minutes)->toBe(25)
        ->and($late->justification)->toBeNull();
});

it('el permiso por hora no cubre una ausencia de día completo', function () {
    Incidence::query()->create([
        'employee_id' => $this->employee->id, 'incidence_type_id' => f01Type('PERMISO_SALIR_TEMPRANO')->id,
        'starts_on' => '2026-11-13', 'ends_on' => '2026-11-13', 'authorized_departure' => '15:00',
        'status' => ApprovalStatus::Approved, 'source' => 'manager', 'requested_by' => $this->manager->id,
    ]);

    expect(app(WorkdayCalculator::class)->compute($this->employee->fresh(), '2026-11-13')->status)->toBe(WorkdayStatus::Absent);
});

it('la omisión de checada desde el formulario abre la rectificación para firma', function () {
    $punches = Punch::query()->count();
    $this->actingAs($this->manager)->post('/incidencias', [
        'employee_id' => $this->employee->id, 'incidence_type_id' => f01Type('OMISION_ENTRADA')->id,
        'starts_on' => '2026-11-17', 'ends_on' => '2026-11-17', 'proposed_time' => '09:02',
        'authorizer_user_id' => $this->hr->id, 'evidence' => [f01Pdf('bitacora.pdf')],
    ])->assertSessionHasNoErrors();

    $incidence = Incidence::query()->sole();
    expect($incidence->rectification_request_id)->toBe(RectificationRequest::query()->sole()->id)
        ->and($incidence->authorizer_user_id)->toBe($this->hr->id)
        ->and(Punch::query()->count())->toBe($punches);
});

it('abre el formulario prellenado desde la URL', function () {
    $this->actingAs($this->manager)
        ->get("/incidencias?nueva=1&employee={$this->employee->id}&date=2026-11-17&kind=permiso")
        ->assertInertia(fn (AssertableInertia $page) => $page->component('incidencias/Index')
            ->where('prefill.open', true)
            ->where('prefill.employee_id', (string) $this->employee->id)
            ->where('prefill.date', '2026-11-17')
            ->where('prefill.group', 'permission')
            ->where('prefill.type_id', null)
            ->loadDeferredProps(fn (AssertableInertia $reload) => $reload
                ->has('form.employees', 1)
                ->where('form.employees.0.value', (string) $this->employee->id)
                ->where('form.authorizers', fn ($list) => collect($list)->pluck('value')->contains((string) $this->hr->id)
                    && ! collect($list)->pluck('value')->contains((string) $this->manager->id))));

    $this->actingAs($this->manager)
        ->get('/incidencias?nueva=1&kind=PERMISO_LLEGAR_TARDE&date=2026-02-31&employee=999999')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('prefill.group', 'permission')
            ->where('prefill.type_id', (string) f01Type('PERMISO_LLEGAR_TARDE')->id)
            ->where('prefill.date', null)
            ->where('prefill.employee_id', null));
});
