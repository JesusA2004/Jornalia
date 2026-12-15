<?php

use App\Enums\DeviceStatus;
use App\Models\AuditLog;
use App\Models\DocumentAcknowledgement;
use App\Models\FaceEnrollment;
use App\Models\PolicyDocument;
use App\Models\User;
use App\Notifications\FaceEnrollmentReviewed;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\MobileApi;
use Tests\Feature\Biometrics\Concerns\FakesFaceService;

uses(MobileApi::class, FakesFaceService::class);

beforeEach(function () {
    $this->setUpMobile();
    $this->configureFaceService();
    $this->fakeFaceService();
    Notification::fake();
    $this->consent = PolicyDocument::query()->create([
        'organization_id' => $this->org->id,
        'code' => 'BIOMETRIA', 'title' => 'Consentimiento biométrico', 'version' => '1.0',
        'body_markdown' => 'Texto del consentimiento', 'sha256' => hash('sha256', 'Texto del consentimiento'), 'published_at' => now()->subDay(),
    ]);
    $this->rh = $this->userIn($this->org, 'Recursos Humanos', allBranches: true);

    // POST multipart /face-enrollment como la app.
    $this->submit = function (array $extra = []): TestResponse {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token)->post('/api/v1/face-enrollment', array_merge([
            'client_uuid' => (string) Str::uuid(),
            'consent_document_id' => $this->consent->id,
            'consent' => '1',
            'frames' => $this->jpegFrames(3),
        ], $extra), ['Accept' => 'application/json']);
    };

    $this->pending = fn ($employee, User $submitter): FaceEnrollment => FaceEnrollment::query()->create([
        'organization_id' => $employee->organization_id,
        'employee_id' => $employee->id,
        'provider' => 'opencv-open-source',
        'external_subject_id' => (string) Str::uuid(),
        'template' => self::fakeTemplate(),
        'consent_at' => now(),
        'status' => FaceEnrollment::STATUS_PENDING,
        'source' => FaceEnrollment::SOURCE_APP,
        'submitted_by' => $submitter->id,
        'review_photo' => base64_encode("\xFF\xD8\xFFfoto"),
    ]);
});

it('informa el estado inicial con el consentimiento publicado', function () {
    $this->mobile('GET', '/face-enrollment')->assertOk()
        ->assertJsonPath('data.available', true)
        ->assertJsonPath('data.state', 'none')
        ->assertJsonPath('data.consent_document.id', $this->consent->id)
        ->assertJsonPath('data.consent_document.body_markdown', 'Texto del consentimiento')
        ->assertJsonPath('data.min_frames', 3);
});

it('registra desde el dispositivo aprobado y queda pendiente de revisión', function () {
    ($this->submit)()->assertCreated()->assertJsonPath('data.state', 'pending_review');

    $enrollment = FaceEnrollment::query()->where('employee_id', $this->emp->id)->sole();
    expect($enrollment->status)->toBe(FaceEnrollment::STATUS_PENDING)
        ->and($enrollment->source)->toBe('app')
        ->and($enrollment->identity_verified_by)->toBeNull()
        ->and($enrollment->device_id)->toBe($this->device->id)
        ->and(str_starts_with((string) base64_decode((string) $enrollment->review_photo), "\xFF\xD8\xFF"))->toBeTrue();

    // Foto y plantilla cifradas en reposo.
    $raw = DB::table('face_enrollments')->where('id', $enrollment->id)->first(['template', 'review_photo']);
    expect($raw->template)->not->toBe(self::fakeTemplate())
        ->and(str_contains((string) $raw->review_photo, base64_encode("\xFF\xD8\xFF")))->toBeFalse();

    expect(DocumentAcknowledgement::query()->where('policy_document_id', $this->consent->id)->where('employee_id', $this->emp->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'biometrics.face.self_submitted')->exists())->toBeTrue();
    Http::assertSent(fn (HttpRequest $r) => $r->url() === self::SERVICE.'/enroll' && count($r['frames']) === 3);
});

it('no verifica con un registro pendiente', function () {
    ($this->submit)()->assertCreated();

    $this->mobile('GET', '/face-verification/status')->assertOk()->assertJsonPath('data.enrolled', false);
    $this->assertApiError($this->mobile('POST', '/face-verification/challenge'), 409, 'face_not_enrolled');
});

it('rechaza el envío desde un dispositivo no aprobado', function () {
    $this->device->forceFill(['status' => DeviceStatus::Pending])->save();

    $this->assertApiError(($this->submit)(), 423, 'device_pending');
    expect(FaceEnrollment::query()->count())->toBe(0);
});

it('exige el consentimiento vigente', function () {
    $res = ($this->submit)(['consent_document_id' => $this->consent->id + 999]);
    expect($res->status())->toBe(409)->and($res->json('code'))->toBe('face_consent_outdated');

    ($this->submit)(['consent' => '0'])->assertStatus(422);
    expect(FaceEnrollment::query()->count())->toBe(0);
});

it('rechaza si no pasa la prueba de vida', function () {
    $this->fakeFaceService(enroll: ['result' => 'liveness_failed', 'liveness_score' => 0.2], enrollStatus: 422);

    $res = ($this->submit)()->assertStatus(422);
    expect($res->json('code'))->toBe('face_enrollment_failed')
        ->and($res->json('result'))->toBe('liveness_failed');
    expect(FaceEnrollment::query()->count())->toBe(0);
});

it('es idempotente por client_uuid', function () {
    $uuid = (string) Str::uuid();
    ($this->submit)(['client_uuid' => $uuid])->assertCreated();
    ($this->submit)(['client_uuid' => $uuid])->assertCreated()->assertJsonPath('data.state', 'pending_review');

    expect(FaceEnrollment::query()->count())->toBe(1);
    Http::assertSentCount(2); // /health + un solo /enroll
});

it('RH aprueba: reemplaza el registro anterior, borra la foto y avisa', function () {
    $previous = $this->enrollDirectly($this->emp, $this->rh);
    ($this->submit)()->assertCreated();
    $pending = FaceEnrollment::query()->where('status', FaceEnrollment::STATUS_PENDING)->sole();
    $url = "/colaboradores/{$this->emp->id}/rostro";

    $this->actingAs($this->rh)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('biometria/Rostro')
        ->where('review.id', $pending->id)
        ->where('review.has_photo', true)
        ->where('review.blocker', null));
    $this->actingAs($this->rh)->get("{$url}/{$pending->id}/foto")->assertOk()->assertHeader('Content-Type', 'image/jpeg');

    $this->actingAs($this->rh)->post("{$url}/{$pending->id}/aprobar", ['identity_confirmed' => '1'])->assertSessionHasNoErrors();

    $pending->refresh();
    expect($pending->status)->toBe(FaceEnrollment::STATUS_ACTIVE)
        ->and($pending->identity_verified_by)->toBe($this->rh->id)
        ->and($pending->reviewed_by)->toBe($this->rh->id)
        ->and($pending->review_photo)->toBeNull()
        ->and($pending->review_photo_purged_at)->not->toBeNull()
        ->and($previous->refresh()->status)->toBe(FaceEnrollment::STATUS_REVOKED);
    expect(AuditLog::query()->where('action', 'biometrics.face.self_approved')->exists())->toBeTrue();
    Notification::assertSentTo($this->user, FaceEnrollmentReviewed::class, fn ($n) => $n->result === 'approved');

    $this->actingAs($this->rh)->get("{$url}/{$pending->id}/foto")->assertNotFound();
    $this->mobile('GET', '/face-enrollment')->assertOk()->assertJsonPath('data.state', 'active');
    $this->mobile('GET', '/face-verification/status')->assertOk()->assertJsonPath('data.enrolled', true);
});

it('nadie aprueba su propio rostro', function () {
    $selfEmployee = $this->employee($this->org, $this->rh);
    $pending = ($this->pending)($selfEmployee, $this->rh);

    $this->actingAs($this->rh)
        ->post("/colaboradores/{$selfEmployee->id}/rostro/{$pending->id}/aprobar", ['identity_confirmed' => '1'])
        ->assertSessionHasErrors('identity_confirmed');

    expect($pending->refresh()->status)->toBe(FaceEnrollment::STATUS_PENDING);
});

it('sin employees.update no revisa', function () {
    $pending = ($this->pending)($this->emp, $this->user);
    $supervisor = $this->userIn($this->org, 'Supervisor');

    $this->actingAs($supervisor)
        ->post("/colaboradores/{$this->emp->id}/rostro/{$pending->id}/aprobar", ['identity_confirmed' => '1'])
        ->assertForbidden();
    $this->actingAs($supervisor)->get("/colaboradores/{$this->emp->id}/rostro/{$pending->id}/foto")->assertForbidden();
});

it('RH rechaza con motivo y el colaborador lo ve en la app', function () {
    $pending = ($this->pending)($this->emp, $this->user);
    $url = "/colaboradores/{$this->emp->id}/rostro/{$pending->id}/rechazar";

    $this->actingAs($this->rh)->post($url, ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($this->rh)->post($url, ['reason' => 'La foto no coincide con el expediente.'])->assertSessionHasNoErrors();

    $pending->refresh();
    expect($pending->status)->toBe(FaceEnrollment::STATUS_REJECTED)
        ->and($pending->review_photo)->toBeNull()
        ->and($pending->rejection_reason)->toBe('La foto no coincide con el expediente.');
    Notification::assertSentTo($this->user, FaceEnrollmentReviewed::class, fn ($n) => $n->result === 'rejected');

    $this->mobile('GET', '/face-enrollment')->assertOk()
        ->assertJsonPath('data.state', 'rejected')
        ->assertJsonPath('data.rejection_reason', 'La foto no coincide con el expediente.');
    $this->mobile('GET', '/face-verification/status')->assertOk()->assertJsonPath('data.enrolled', false);

    // Ya revisado: no se vuelve a decidir.
    $this->actingAs($this->rh)->post("/colaboradores/{$this->emp->id}/rostro/{$pending->id}/aprobar", ['identity_confirmed' => '1'])
        ->assertSessionHasErrors('identity_confirmed');
});
