<?php

use App\Domain\Biometrics\Fingerprint\FingerprintEnrollmentService;
use App\Domain\Biometrics\Fingerprint\FingerprintTemplate;
use App\Domain\Biometrics\Fingerprint\KioskFingerprintKeys;
use App\Domain\Security\KioskService;
use App\Domain\Security\PermissionCatalog;
use App\Domain\Signatures\SignaturePinService;
use App\Enums\AuthMethod;
use App\Enums\PunchSource;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\FingerprintEnrollment;
use App\Models\Kiosk;
use App\Models\PolicyDocument;
use App\Models\Punch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsWorkforce;

uses(BuildsWorkforce::class);

/*
| Huella en el kiosco: consentimiento expreso, autorización con permiso, plantillas
| cifradas y no expuestas, descarga sólo de la sucursal del kiosco, revocación, ARCO
| y marcaje sin conexión firmado e idempotente.
*/

function fpTemplate(int $minutiae = 30, int $seed = 1): string
{
    mt_srand($seed);
    $bin = 'MCM1'.pack('vvCCv', 384, 290, 80, 0, $minutiae);
    for ($i = 0; $i < $minutiae; $i++) {
        $bin .= pack('vvCC', mt_rand(20, 360), mt_rand(20, 270), mt_rand(0, 255), mt_rand(0, 1) << 7 | 90);
    }

    return base64_encode($bin);
}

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

    $this->consent = PolicyDocument::query()->create([
        'organization_id' => $this->org->id,
        'code' => 'HUELLA', 'title' => 'Consentimiento de huella', 'version' => '1.0',
        'body_markdown' => 'Acepto el uso de mi huella.', 'sha256' => hash('sha256', 'Acepto el uso de mi huella.'), 'published_at' => now()->subDay(),
    ]);

    $created = app(KioskService::class)->create($admin, $this->branch, 'PC Centro');
    $this->kiosk = $created['kiosk'];
    $this->kioskToken = (string) $this->postJson('/api/v1/kiosk/activate', [
        'activation_code' => $created['activation_code'],
        'device' => ['device_uuid' => (string) Str::uuid(), 'platform' => 'web', 'os_version' => null, 'app_version' => 'web-1', 'model' => 'Chrome'],
    ])->assertCreated()->json('data.token');
});

function fpEnroll($test, array $overrides = [])
{
    return $test->withToken($test->kioskToken)->postJson('/api/v1/kiosk/fingerprints/enrollments', array_merge([
        'employee_number' => $test->employee->employee_number,
        'pin' => '4826',
        'consent_accepted' => true,
        'consent_sha256' => $test->consent->sha256,
        'authorizer_number' => $test->manager->employee_number,
        'authorizer_pin' => '1593',
        'finger' => 2,
        'templates' => [fpTemplate(30, 1), fpTemplate(32, 2), fpTemplate(28, 3)],
        'quality' => ['reader' => 'U.are.U 4500'],
    ], $overrides));
}

function fpSecret($test): string
{
    return (string) $test->withToken($test->kioskToken)->postJson('/api/v1/kiosk/fingerprints/key')->assertCreated()->json('data.secret');
}

function fpPunch($test, string $secret, string $enrollmentId, array $overrides = [])
{
    $item = array_merge([
        'client_uuid' => (string) Str::uuid(),
        'enrollment_id' => $enrollmentId,
        'type' => 'clock_in',
        'device_time' => now()->subMinutes(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        'timezone' => 'America/Mexico_City',
        'captured_offline' => true,
        'score' => 72,
    ], $overrides);
    $item['signature'] ??= KioskFingerprintKeys::sign($secret, KioskFingerprintKeys::canonical(
        $item['client_uuid'], $item['type'], $item['device_time'], $item['enrollment_id'], $test->kiosk->uuid, (int) $item['score'],
    ));

    return $test->withToken($test->kioskToken)->postJson('/api/v1/kiosk/fingerprints/punches', ['punches' => [$item]]);
}

it('valida la forma de la plantilla de minucias', function () {
    expect(FingerprintTemplate::inspect(fpTemplate(20)))->toMatchArray(['width' => 384, 'height' => 290, 'minutiae' => 20])
        ->and(FingerprintTemplate::acceptable(fpTemplate(5)))->toBeFalse()
        ->and(FingerprintTemplate::inspect(base64_encode('XXXX'.str_repeat("\0", 20))))->toBeNull()
        ->and(FingerprintTemplate::inspect('no-es-base64!'))->toBeNull();
});

it('muestra el consentimiento y registra la huella con autorización del gerente', function () {
    $this->withToken($this->kioskToken)->postJson('/api/v1/kiosk/fingerprints/consent', [
        'employee_number' => $this->employee->employee_number, 'pin' => '4826',
    ])->assertOk()
        ->assertJsonPath('data.document.sha256', $this->consent->sha256)
        ->assertJsonPath('data.fingers', [])
        ->assertJsonPath('data.captures_per_finger', 3);

    fpEnroll($this)->assertCreated()->assertJsonPath('data.finger', 2)->assertJsonPath('data.status', 'active');

    $enrollment = FingerprintEnrollment::query()->sole();
    expect($enrollment->consent_document_sha256)->toBe($this->consent->sha256)
        ->and($enrollment->authorized_by)->toBe($this->manager->user_id)
        ->and($enrollment->templates)->toHaveCount(3)
        ->and($enrollment->toArray())->not->toHaveKey('templates');

    // En BD la plantilla está cifrada (no aparece el binario en claro).
    $raw = (string) DB::table('fingerprint_enrollments')->value('templates');
    expect($raw)->not->toContain('MCM1')->not->toContain(substr(fpTemplate(30, 1), 0, 16));

    expect(AuditLog::query()->where('action', 'biometrics.fingerprint.enrolled')->exists())->toBeTrue();
});

it('exige consentimiento vigente, permiso y que nadie autorice lo propio', function () {
    fpEnroll($this, ['consent_accepted' => false])->assertStatus(422);
    fpEnroll($this, ['consent_sha256' => str_repeat('a', 64)])->assertStatus(409)->assertJsonPath('code', 'fingerprint_consent_outdated');

    // El colaborador no puede autorizarse a sí mismo (además no tiene el permiso).
    fpEnroll($this, ['authorizer_number' => $this->employee->employee_number, 'authorizer_pin' => '4826'])
        ->assertStatus(403)->assertJsonPath('code', 'fingerprint_forbidden');

    // Sin documento publicado no hay enrolamiento.
    $this->consent->forceFill(['published_at' => null])->save();
    fpEnroll($this)->assertStatus(409)->assertJsonPath('code', 'fingerprint_consent_missing');

    expect(FingerprintEnrollment::query()->count())->toBe(0);
});

it('admite máximo 2 dedos y sustituye el mismo dedo', function () {
    fpEnroll($this, ['finger' => 2])->assertCreated();
    fpEnroll($this, ['finger' => 7])->assertCreated();
    fpEnroll($this, ['finger' => 3])->assertStatus(409)->assertJsonPath('code', 'fingerprint_limit');
    fpEnroll($this, ['finger' => 2])->assertCreated();

    expect(FingerprintEnrollment::query()->where('status', 'active')->count())->toBe(2)
        ->and(FingerprintEnrollment::query()->where('status', 'revoked')->count())->toBe(1);
});

it('rechaza capturas de baja calidad', function () {
    fpEnroll($this, ['templates' => [fpTemplate(30), fpTemplate(4), fpTemplate(30)]])->assertStatus(422);
});

it('entrega la clave del kiosco una sola vez por activación', function () {
    $secret = fpSecret($this);
    expect(strlen((string) base64_decode($secret, true)))->toBe(32);
    $this->withToken($this->kioskToken)->postJson('/api/v1/kiosk/fingerprints/key')->assertStatus(409)->assertJsonPath('code', 'fingerprint_key_already_issued');
});

it('descarga sólo las plantillas activas de la sucursal del kiosco', function () {
    fpEnroll($this)->assertCreated();
    // Sin clave entregada no se descarga nada.
    $this->withToken($this->kioskToken)->getJson('/api/v1/kiosk/fingerprints')->assertStatus(409);
    fpSecret($this);

    // Colaborador de otra sucursal con huella activa: no debe bajar a este kiosco.
    $other = Branch::query()->create(['code' => 'SUC2', 'name' => 'Sucursal Norte']);
    $foreign = $this->employee($this->org, branch: $other);
    FingerprintEnrollment::query()->create([
        'uuid' => (string) Str::uuid(), 'organization_id' => $this->org->id, 'employee_id' => $foreign->id, 'branch_id' => $other->id,
        'finger' => 2, 'templates' => [fpTemplate()], 'template_format' => 'mrclock-minutiae-v1', 'capture_count' => 1,
        'consent_at' => now(), 'authorized_by' => $this->manager->user_id, 'status' => 'active',
    ]);

    $roster = $this->withToken($this->kioskToken)->getJson('/api/v1/kiosk/fingerprints')->assertOk();
    expect($roster->json('data.enrollments'))->toHaveCount(1)
        ->and($roster->json('data.enrollments.0.employee_number'))->toBe($this->employee->employee_number)
        ->and($roster->json('data.enrollments.0.templates'))->toHaveCount(3);

    // Revocada en la web: desaparece de la siguiente descarga.
    $enrollment = FingerprintEnrollment::query()->where('employee_id', $this->employee->id)->sole();
    app(FingerprintEnrollmentService::class)->revoke($this->manager->user, $enrollment, 'Cambio de dedo');
    expect($this->withToken($this->kioskToken)->getJson('/api/v1/kiosk/fingerprints')->json('data.enrollments'))->toBe([]);
});

it('registra el marcaje por huella sin conexión, firmado e idempotente', function () {
    fpEnroll($this)->assertCreated();
    $secret = fpSecret($this);
    $enrollment = FingerprintEnrollment::query()->sole();
    $uuid = (string) Str::uuid();

    fpPunch($this, $secret, $enrollment->uuid, ['client_uuid' => $uuid])->assertOk()->assertJsonPath('data.results.0.result', 'created');
    fpPunch($this, $secret, $enrollment->uuid, ['client_uuid' => $uuid])->assertOk()->assertJsonPath('data.results.0.result', 'duplicate');

    $punch = Punch::query()->sole();
    expect($punch->auth_method)->toBe(AuthMethod::KioskFingerprint)
        ->and($punch->source)->toBe(PunchSource::Kiosk)
        ->and($punch->kiosk_id)->toBe($this->kiosk->id)
        ->and((bool) $punch->captured_offline)->toBeTrue();
});

it('rechaza firmas inválidas, puntajes bajos y huellas revocadas', function () {
    fpEnroll($this)->assertCreated();
    $secret = fpSecret($this);
    $enrollment = FingerprintEnrollment::query()->sole();

    fpPunch($this, $secret, $enrollment->uuid, ['signature' => str_repeat('0', 64)])
        ->assertJsonPath('data.results.0.result', 'rejected')->assertJsonPath('data.results.0.error.code', 'invalid_signature');
    fpPunch($this, $secret, $enrollment->uuid, ['score' => 5])
        ->assertJsonPath('data.results.0.error.code', 'fingerprint_no_match');

    // Revocada: lo capturado sin conexión ANTES de la revocación vale; lo posterior no.
    app(FingerprintEnrollmentService::class)->revoke($this->manager->user, $enrollment, 'Baja del dedo');
    fpPunch($this, $secret, $enrollment->uuid, ['device_time' => now()->subHour()->utc()->format('Y-m-d\TH:i:s\Z')])
        ->assertJsonPath('data.results.0.result', 'created');
    fpPunch($this, $secret, $enrollment->uuid, ['type' => 'break_start', 'device_time' => now()->addSecond()->utc()->format('Y-m-d\TH:i:s\Z')])
        ->assertJsonPath('data.results.0.error.code', 'fingerprint_revoked');
    fpPunch($this, $secret, $enrollment->uuid, ['type' => 'break_start', 'captured_offline' => false, 'device_time' => now()->subMinutes(5)->utc()->format('Y-m-d\TH:i:s\Z')])
        ->assertJsonPath('data.results.0.error.code', 'fingerprint_revoked');

    expect(Punch::query()->count())->toBe(1);
});

it('tras reactivar el kiosco la clave anterior sólo vale para la cola capturada antes', function () {
    fpEnroll($this)->assertCreated();
    $secret = fpSecret($this);
    $enrollment = FingerprintEnrollment::query()->sole();

    $this->travel(1)->hours();
    $admin = $this->userIn($this->org, PermissionCatalog::ROLE_PLATFORM_ADMIN, allBranches: true);
    $code = app(KioskService::class)->regenerateCode($admin, Kiosk::query()->findOrFail($this->kiosk->id));
    $this->kioskToken = (string) $this->postJson('/api/v1/kiosk/activate', [
        'activation_code' => $code,
        'device' => ['device_uuid' => (string) Str::uuid(), 'platform' => 'web', 'os_version' => null, 'app_version' => 'web-1', 'model' => 'Chrome'],
    ])->assertCreated()->json('data.token');

    // Capturado antes de la reactivación (cola pendiente): se acepta con la clave anterior.
    fpPunch($this, $secret, $enrollment->uuid)->assertJsonPath('data.results.0.result', 'created');
    // Capturado después: la clave anterior ya no vale.
    $this->travel(1)->minutes();
    fpPunch($this, $secret, $enrollment->uuid, ['type' => 'break_start', 'device_time' => now()->utc()->format('Y-m-d\TH:i:s\Z')])
        ->assertJsonPath('data.results.0.error.code', 'invalid_signature');
});

it('cancela la plantilla por derecho ARCO desde la web sin borrar el registro', function () {
    fpEnroll($this)->assertCreated();
    $enrollment = FingerprintEnrollment::query()->sole();
    $rh = $this->userIn($this->org, PermissionCatalog::ROLE_HR_ADMIN, allBranches: true);

    $this->actingAs($rh)->get("/colaboradores/{$this->employee->id}/huella")->assertOk();
    $this->actingAs($rh)->post("/colaboradores/{$this->employee->id}/huella/{$enrollment->id}/cancelar", ['reason' => 'Solicitud ARCO 15', 'confirm' => true])
        ->assertRedirect();

    $fresh = FingerprintEnrollment::query()->findOrFail($enrollment->id);
    expect($fresh->templates)->toBeNull()
        ->and($fresh->template_erased_at)->not->toBeNull()
        ->and($fresh->status)->toBe('revoked')
        ->and(AuditLog::query()->where('action', 'biometrics.fingerprint.template_erased')->exists())->toBeTrue();
});

it('reporta el estado del lector y protege el diagnóstico con devices.kiosk', function () {
    $this->withToken($this->kioskToken)->postJson('/api/v1/kiosk/fingerprints/status', [
        'status' => 'ready', 'product' => 'U.are.U 4500', 'firmware' => '0102', 'pending' => 3, 'templates' => 8, 'app_version' => 'web-1',
    ])->assertNoContent();
    expect(Kiosk::query()->findOrFail($this->kiosk->id)->fingerprint_reader)->toMatchArray(['status' => 'ready', 'pending' => 3]);

    $this->actingAs($this->employee->user)->get('/kiosco/diagnostico-huella')->assertForbidden();
    $admin = $this->userIn($this->org, PermissionCatalog::ROLE_PLATFORM_ADMIN, allBranches: true);
    $this->actingAs($admin)->get('/kiosco/diagnostico-huella')->assertOk();
});

it('sirve el manifiesto de la PWA del kiosco con alcance sólo /kiosco', function () {
    $this->get('/kiosco.webmanifest')->assertOk()->assertJsonPath('scope', '/kiosco')->assertJsonPath('start_url', '/kiosco');
});
