<?php

use App\Domain\Incidences\IncidenceService;
use App\Domain\Security\PermissionCatalog;
use App\Enums\ApprovalStatus;
use App\Enums\EmployeeStatus;
use App\Enums\PunchType;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Incidence;
use App\Models\Punch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Api\Concerns\IntegrationApi;

uses(IntegrationApi::class);

beforeEach(function () {
    Storage::fake('local');
    $this->setUpIntegration();
    $this->emp = $this->employee($this->org, schedule: $this->schedule());
});

it('no existe ningún endpoint para crear, editar o borrar marcajes', function () {
    ['token' => $token] = $this->integrationClient(['punches:read', 'attendance:read', 'incidences:write', 'employees:write']);
    $this->punchAt($this->emp, PunchType::ClockIn, '2026-11-17 15:00:00');
    $this->travelTo(now()->parse('2026-11-17 16:00:00'));
    $before = Punch::query()->count();

    foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
        foreach (['/marcajes', '/marcajes/1', '/jornadas'] as $uri) {
            $status = $this->integration($method, $uri, $token, ['type' => 'clock_out'])->getStatusCode();
            expect($status)->toBeIn([404, 405]);
        }
    }
    expect(Punch::query()->count())->toBe($before);

    $writes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => str_starts_with($r->uri(), 'api/integraciones/'))
        ->filter(fn ($r) => array_diff($r->methods(), ['GET', 'HEAD']) !== [])
        ->map(fn ($r) => $r->uri())->values()->all();
    expect($writes)->toBe(['api/integraciones/v1/colaboradores', 'api/integraciones/v1/colaboradores/{numero}', 'api/integraciones/v1/incidencias']);
});

it('registra incidencias como solicitud pendiente y la API no puede aprobarlas', function () {
    ['client' => $client, 'token' => $token] = $this->integrationClient(['incidences:write', 'incidences:read']);

    $response = $this->integration('POST', '/incidencias', $token, [
        'employee_number' => $this->emp->employee_number,
        'type_code' => 'PERMISO_CON_GOCE',
        'starts_on' => '2026-11-19',
        'ends_on' => '2026-11-19',
        'reason' => 'Trámite personal',
        'evidence' => [UploadedFile::fake()->create('permiso.pdf', 40, 'application/pdf')],
    ])->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.type_code', 'PERMISO_CON_GOCE')
        ->assertJsonPath('data.has_evidence', true);

    $incidence = Incidence::query()->findOrFail($response->json('data.id'));
    expect($incidence->status)->toBe(ApprovalStatus::Pending)
        ->and($incidence->requested_by)->toBe($this->hr->id)
        ->and(AuditLog::query()->where('action', 'integration.incidence_submitted')->exists())->toBeTrue();

    // Quien responde por el sistema capturó la solicitud: no puede autorizarla.
    expect(fn () => app(IncidenceService::class)->decide($this->hr, $incidence, true, 'ok'))->toThrow(AuthorizationException::class);
    expect($incidence->fresh()->status)->toBe(ApprovalStatus::Pending);

    $this->integration('GET', '/incidencias/'.$incidence->id, $token)->assertOk()->assertJsonPath('data.status', 'pending');
});

it('exige la evidencia del tipo y rechaza omisiones de checada', function () {
    ['token' => $token] = $this->integrationClient(['incidences:write']);
    $base = ['employee_number' => $this->emp->employee_number, 'starts_on' => '2026-11-19', 'ends_on' => '2026-11-19'];

    $this->integration('POST', '/incidencias', $token, $base + ['type_code' => 'PERMISO_CON_GOCE'])
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('evidence');
    $this->integration('POST', '/incidencias', $token, $base + ['type_code' => 'OMISION_ENTRADA'])
        ->assertStatus(422)->assertJsonValidationErrors('type_code');
    $this->integration('POST', '/incidencias', $token, $base + ['type_code' => 'NO_EXISTE'])->assertStatus(422);
    $this->integration('POST', '/incidencias', $token, ['employee_number' => 'NOEXISTE'] + $base + ['type_code' => 'LUTO'])->assertNotFound();

    expect(Incidence::query()->count())->toBe(0);
});

it('carga colaboradores por lote: altas, cambios de asignación y bajas lógicas', function () {
    ['token' => $token] = $this->integrationClient(['employees:write', 'employees:read']);
    Branch::query()->create(['code' => 'CORDOBA', 'name' => 'Córdoba']);

    $response = $this->integration('POST', '/colaboradores', $token, ['employees' => [
        ['employee_number' => 'API-001', 'first_name' => 'Luis', 'last_name' => 'Torres', 'starts_on' => '2026-11-17', 'branch_code' => 'MATRIZ'],
        ['employee_number' => 'API-002', 'first_name' => 'Sin', 'starts_on' => '2026-11-17'],
        ['employee_number' => 'API-003', 'first_name' => 'Ana', 'last_name' => 'Ruiz', 'starts_on' => '2026-11-17', 'branch_code' => 'NO-EXISTE'],
        ['employee_number' => 'API-001', 'first_name' => 'Repetido'],
    ]])->assertOk();

    expect($response->json('meta.summary'))->toMatchArray(['total' => 4, 'created' => 1, 'errors' => 3])
        ->and($response->json('data.0.status'))->toBe('created')
        ->and($response->json('data.1.errors'))->toHaveKey('last_name')
        ->and($response->json('data.2.errors'))->toHaveKey('branch_code')
        ->and($response->json('data.3.code'))->toBe('duplicate_in_batch');

    // Cambio de asignación con vigencia de hoy.
    $this->integration('PUT', '/colaboradores/API-001', $token, ['branch_code' => 'CORDOBA', 'phone' => '7771234567'])
        ->assertOk()->assertJsonPath('data.status', 'updated');
    $this->integration('GET', '/colaboradores/API-001', $token)->assertJsonPath('data.assignment.branch.code', 'CORDOBA');

    // Baja lógica: el expediente se conserva.
    $this->integration('PUT', '/colaboradores/API-001', $token, ['action' => 'terminate', 'ends_on' => '2026-11-17', 'reason' => 'Renuncia voluntaria'])
        ->assertOk()->assertJsonPath('data.status', 'terminated');
    $employee = Employee::query()->where('employee_number', 'API-001')->firstOrFail();
    expect($employee->status)->toBe(EmployeeStatus::Terminated)->and($employee->trashed())->toBeFalse();
});

it('no otorga employees:write a un responsable sin permiso de altas', function () {
    $manager = $this->userIn($this->org, PermissionCatalog::ROLE_BRANCH_MANAGER);
    expect(fn () => $this->integrationClient(['employees:write'], $manager))
        ->toThrow(ValidationException::class);
});

it('respeta Idempotency-Key en escrituras', function () {
    ['token' => $token] = $this->integrationClient(['employees:write']);
    $payload = ['employees' => [['employee_number' => 'IDEM-1', 'first_name' => 'Eva', 'last_name' => 'Luna', 'starts_on' => '2026-11-17']]];

    $first = $this->integration('POST', '/colaboradores', $token, $payload, ['Idempotency-Key' => 'carga-2026-11-17'])->assertOk();
    $second = $this->integration('POST', '/colaboradores', $token, $payload, ['Idempotency-Key' => 'carga-2026-11-17'])->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true');

    expect($second->json())->toBe($first->json())
        ->and(Employee::query()->where('employee_number', 'IDEM-1')->count())->toBe(1);

    $payload['employees'][0]['first_name'] = 'Otra';
    $this->integration('POST', '/colaboradores', $token, $payload, ['Idempotency-Key' => 'carga-2026-11-17'])
        ->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reused');
});
