<?php

use App\Domain\Security\KioskRollCallService;
use App\Domain\Security\KioskService;
use App\Domain\Security\PermissionCatalog;
use App\Domain\Signatures\SignaturePinService;
use App\Enums\AuthMethod;
use App\Enums\PunchSource;
use App\Enums\PunchType;
use App\Exceptions\ImmutableRecordException;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\KioskRollCall;
use App\Models\PolicyDocument;
use App\Models\Punch;
use App\Notifications\KioskRollCallRecorded;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsWorkforce;

uses(BuildsWorkforce::class);

/*
| Kiosco web: identificación por código y lista del gerente con aviso de
| responsabilidad obligatorio, separación de funciones y constancia inmutable.
*/

beforeEach(function () {
    $this->seedLegal();
    $this->org = $this->organization();
    $this->branch = Branch::query()->create(['code' => 'SUC1', 'name' => 'Sucursal Centro']);
    $admin = $this->userIn($this->org, PermissionCatalog::ROLE_PLATFORM_ADMIN, allBranches: true);

    $this->employee = $this->employee($this->org, branch: $this->branch);
    app(SignaturePinService::class)->set($this->employee->user, '4826');

    $managerUser = $this->userIn($this->org, PermissionCatalog::ROLE_BRANCH_MANAGER);
    $managerUser->branches()->attach($this->branch->id, ['organization_id' => $this->org->id]);
    $this->manager = $this->employee($this->org, user: $managerUser, branch: $this->branch);
    app(SignaturePinService::class)->set($managerUser, '1593');

    $code = app(KioskService::class)->create($admin, $this->branch, 'PC Centro')['activation_code'];
    $this->kioskToken = (string) $this->postJson('/api/v1/kiosk/activate', [
        'activation_code' => $code,
        'device' => ['device_uuid' => (string) Str::uuid(), 'platform' => 'web', 'os_version' => null, 'app_version' => 'web-1', 'model' => 'Chrome'],
    ])->assertCreated()->json('data.token');
});

/**
 * @param  array<string, mixed>  $overrides
 */
function rollCallPunch($test, array $overrides = [])
{
    $notice = app(KioskRollCallService::class)->notice($test->org->id);

    return $test->withToken($test->kioskToken)->postJson('/api/v1/kiosk/roll-call/punches', array_merge([
        'employee_number' => $test->manager->employee_number,
        'pin' => '1593',
        'employee_id' => $test->employee->id,
        'type' => PunchType::ClockIn->value,
        'client_uuid' => (string) Str::uuid(),
        'device_time' => now()->utc()->toIso8601String(),
        'timezone' => 'America/Mexico_City',
        'notice_accepted' => true,
        'notice_sha256' => $notice['sha256'],
    ], $overrides));
}

it('identifica al colaborador por código y devuelve el siguiente marcaje', function () {
    $this->withToken($this->kioskToken)->postJson('/api/v1/kiosk/identify', [
        'employee_number' => $this->employee->employee_number, 'pin' => '4826',
    ])->assertOk()
        ->assertJsonPath('data.employee_name', $this->employee->fullName())
        ->assertJsonPath('data.next_type', 'clock_in')
        ->assertJsonPath('data.face_required', false);

    $this->withToken($this->kioskToken)->postJson('/api/v1/kiosk/identify', [
        'employee_number' => $this->employee->employee_number, 'pin' => '0000',
    ])->assertStatus(401)->assertJsonPath('code', 'kiosk_invalid_credentials');
});

it('el gerente ve la lista de su sucursal sin incluirse y con el aviso vigente', function () {
    $response = $this->withToken($this->kioskToken)->postJson('/api/v1/kiosk/roll-call/roster', [
        'employee_number' => $this->manager->employee_number, 'pin' => '1593',
    ])->assertOk();

    $ids = collect($response->json('data.employees'))->pluck('id')->all();
    expect($ids)->toContain($this->employee->id)->not->toContain($this->manager->id)
        ->and($response->json('data.notice.text'))->toBe(KioskRollCallService::DEFAULT_NOTICE)
        ->and($response->json('data.notice.sha256'))->toBe(hash('sha256', KioskRollCallService::DEFAULT_NOTICE));
});

it('registra por lista con aviso aceptado: marcaje del gerente, constancia inmutable y avisos', function () {
    Notification::fake();
    $hr = $this->userIn($this->org, PermissionCatalog::ROLE_HR_ADMIN, allBranches: true);

    rollCallPunch($this)->assertCreated()
        ->assertJsonPath('data.recorded_by_manager', true)
        ->assertJsonPath('data.type', 'clock_in');

    $punch = Punch::query()->where('employee_id', $this->employee->id)->sole();
    expect($punch->auth_method)->toBe(AuthMethod::ManagerRollCall)
        ->and($punch->source)->toBe(PunchSource::Kiosk)
        ->and($punch->recorded_by)->toBe($this->manager->user_id);

    $rollCall = KioskRollCall::query()->where('punch_id', $punch->id)->sole();
    expect($rollCall->manager_user_id)->toBe($this->manager->user_id)
        ->and($rollCall->notice_sha256)->toBe(hash('sha256', KioskRollCallService::DEFAULT_NOTICE))
        ->and(fn () => $rollCall->update(['notice_text' => 'otro']))->toThrow(ImmutableRecordException::class);

    Notification::assertSentTo($this->employee->user, KioskRollCallRecorded::class);
    Notification::assertSentTo($hr, KioskRollCallRecorded::class);
});

it('rechaza el registro por lista sin aviso aceptado o con un aviso desactualizado', function () {
    rollCallPunch($this, ['notice_accepted' => false])->assertStatus(422);

    // RH publica un aviso nuevo: el hash anterior ya no sirve.
    $text = 'Aviso actualizado por RH.';
    PolicyDocument::query()->create([
        'code' => KioskRollCallService::NOTICE_CODE, 'title' => 'Aviso', 'version' => '2', 'body_markdown' => $text,
        'sha256' => hash('sha256', $text), 'requires_acknowledgement' => false, 'published_at' => now()->subMinute(),
    ]);
    rollCallPunch($this, ['notice_sha256' => hash('sha256', KioskRollCallService::DEFAULT_NOTICE)])
        ->assertStatus(409)->assertJsonPath('code', 'roll_call_notice_outdated');

    expect(Punch::query()->count())->toBe(0)->and(KioskRollCall::query()->count())->toBe(0);
});

it('nadie se registra a sí mismo ni a su superior por lista', function () {
    rollCallPunch($this, ['employee_id' => $this->manager->id])->assertStatus(403)->assertJsonPath('code', 'roll_call_self');

    // El colaborador es jefe inmediato del gerente.
    EmploymentAssignment::query()
        ->whereIn('employment_id', $this->manager->employments()->pluck('id'))
        ->update(['supervisor_employee_id' => $this->employee->id]);
    rollCallPunch($this)->assertStatus(403)->assertJsonPath('code', 'roll_call_superior');

    expect(Punch::query()->count())->toBe(0);
});

it('sin permiso kiosk.roll_call (colaborador o plataforma) no toma lista', function () {
    $this->withToken($this->kioskToken)->postJson('/api/v1/kiosk/roll-call/roster', [
        'employee_number' => $this->employee->employee_number, 'pin' => '4826',
    ])->assertStatus(403)->assertJsonPath('code', 'roll_call_forbidden');

    $platform = $this->userIn($this->org, PermissionCatalog::ROLE_PLATFORM_ADMIN, allBranches: true);
    $platformEmployee = $this->employee($this->org, user: $platform, branch: $this->branch);
    app(SignaturePinService::class)->set($platform, '7531');
    $this->withToken($this->kioskToken)->postJson('/api/v1/kiosk/roll-call/roster', [
        'employee_number' => $platformEmployee->employee_number, 'pin' => '7531',
    ])->assertStatus(403)->assertJsonPath('code', 'roll_call_forbidden');
});

it('el gerente de otra sucursal no toma lista en este kiosco', function () {
    $other = Branch::query()->create(['code' => 'SUC2', 'name' => 'Norte']);
    $this->manager->user->branches()->sync([$other->id => ['organization_id' => $this->org->id]]);

    rollCallPunch($this)->assertStatus(403)->assertJsonPath('code', 'roll_call_forbidden');
});

it('kiosk.roll_call es operativo y lo tiene el gerente de sucursal', function () {
    expect(PermissionCatalog::isOperational(KioskRollCallService::PERMISSION))->toBeTrue()
        ->and(PermissionCatalog::defaultRoles()[PermissionCatalog::ROLE_BRANCH_MANAGER])->toContain(KioskRollCallService::PERMISSION)
        ->and(PermissionCatalog::defaultRoles()[PermissionCatalog::ROLE_PLATFORM_ADMIN])->not->toContain(KioskRollCallService::PERMISSION);
});

it('la página del kiosco web se sirve sin sesión', function () {
    $this->get('/kiosco')->assertOk()->assertInertia(fn ($page) => $page->component('kiosco/Index'));
});

it('el colaborador sólo kiosco marca en el kiosco sin convenio', function () {
    $body = "# Convenio\n\nTexto.";
    PolicyDocument::query()->create([
        'code' => 'CONVENIO_REGISTRO', 'title' => 'Convenio', 'version' => '1', 'body_markdown' => $body,
        'sha256' => hash('sha256', $body), 'requires_acknowledgement' => true, 'published_at' => now()->subMinute(),
    ]);
    $payload = fn () => [
        'employee_number' => $this->employee->employee_number, 'pin' => '4826', 'type' => 'clock_in',
        'client_uuid' => (string) Str::uuid(), 'device_time' => now()->utc()->toIso8601String(),
    ];

    $this->withToken($this->kioskToken)->postJson('/api/v1/kiosk/punches', $payload())->assertStatus(409)->assertJsonPath('code', 'documents_pending');

    Employee::query()->whereKey($this->employee->id)->update(['attendance_channel' => Employee::CHANNEL_KIOSK]);
    $this->withToken($this->kioskToken)->postJson('/api/v1/kiosk/punches', $payload())->assertCreated();
});
