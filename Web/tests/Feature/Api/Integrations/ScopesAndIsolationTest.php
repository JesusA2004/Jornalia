<?php

use App\Domain\Security\PermissionCatalog;
use App\Enums\PunchType;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\WorkdaySummary;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Api\Concerns\IntegrationApi;

uses(IntegrationApi::class);

beforeEach(function () {
    $this->setUpIntegration();
    $this->emp = $this->employee($this->org, schedule: $this->schedule());
    $this->emp->forceFill(['curp' => 'PEGJ800101HDFRRN09', 'rfc' => 'PEGJ800101AB1', 'nss' => '12345678901'])->save();
});

it('niega con 403 los recursos fuera de los scopes del sistema', function () {
    ['token' => $token] = $this->integrationClient(['employees:read']);

    $this->integration('GET', '/colaboradores', $token)->assertOk();
    foreach (['/jornadas?desde=2026-11-01&hasta=2026-11-30', '/marcajes?desde=2026-11-01&hasta=2026-11-30', '/incidencias', '/festivos', '/vacaciones/saldos', '/nomina/noi?desde=2026-11-01&hasta=2026-11-15', '/catalogos/sucursales'] as $uri) {
        $this->integration('GET', $uri, $token)->assertStatus(403)->assertJsonPath('code', 'insufficient_scope');
    }
    $this->integration('POST', '/incidencias', $token, [])->assertStatus(403)->assertJsonPath('code', 'insufficient_scope');
    $this->integration('POST', '/colaboradores', $token, ['employees' => [['employee_number' => 'X1']]])->assertStatus(403);
});

it('nunca otorga más que los permisos del responsable', function () {
    $platform = $this->userIn($this->org, PermissionCatalog::ROLE_PLATFORM_ADMIN, allBranches: true);

    expect(fn () => $this->integrationClient(['incidences:write'], $platform))
        ->toThrow(ValidationException::class);

    // Si el responsable pierde el permiso, el scope deja de servir aunque el cliente lo tenga.
    ['client' => $client, 'token' => $token] = $this->integrationClient(['attendance:read']);
    $this->actingInOrganization($this->org);
    $this->hr->syncRoles([PermissionCatalog::ROLE_EMPLOYEE]);
    $this->integration('GET', '/jornadas?desde=2026-11-01&hasta=2026-11-30', $token)->assertStatus(403)->assertJsonPath('code', 'insufficient_scope');
});

it('aísla los datos por organización', function () {
    ['token' => $token] = $this->integrationClient(['employees:read', 'punches:read', 'catalogs:read']);

    $orgB = $this->organization('Empresa B');
    $empB = $this->employee($orgB, schedule: $this->schedule());
    Branch::query()->create(['code' => 'SOLO-B', 'name' => 'Sucursal de B']);
    $this->punchAt($empB, PunchType::ClockIn, '2026-11-17 15:00:00');
    $this->travelTo(now()->parse('2026-11-17 16:00:00'));

    $numbers = collect($this->integration('GET', '/colaboradores', $token)->assertOk()->json('data'))->pluck('employee_number');
    expect($numbers->all())->toBe([$this->emp->employee_number]);

    $this->integration('GET', '/colaboradores/'.$empB->employee_number, $token)->assertNotFound();
    expect($this->integration('GET', '/marcajes?desde=2026-11-17&hasta=2026-11-17', $token)->assertOk()->json('data'))->toBe([]);
    expect(collect($this->integration('GET', '/catalogos/sucursales', $token)->assertOk()->json('data'))->pluck('code'))->not->toContain('SOLO-B');
});

it('oculta CURP, RFC y NSS salvo con el scope sensible, y lo audita', function () {
    ['token' => $plain] = $this->integrationClient(['employees:read']);
    $body = $this->integration('GET', '/colaboradores/'.$this->emp->employee_number.'?include=sensitive', $plain)->getContent();
    expect($body)->not->toContain('PEGJ800101HDFRRN09');
    $this->integration('GET', '/colaboradores/'.$this->emp->employee_number.'?include=sensitive', $plain)->assertStatus(403);

    $list = $this->integration('GET', '/colaboradores', $plain)->assertOk();
    expect($list->getContent())->not->toContain('PEGJ800101HDFRRN09')->not->toContain('12345678901')
        ->and($list->json('data.0'))->not->toHaveKey('sensitive');

    ['token' => $sensitive] = $this->integrationClient(['employees:read', 'employees:sensitive']);
    $this->integration('GET', '/colaboradores/'.$this->emp->employee_number, $sensitive)->assertOk()->assertJsonMissingPath('data.sensitive');
    $this->integration('GET', '/colaboradores/'.$this->emp->employee_number.'?include=sensitive', $sensitive)->assertOk()
        ->assertJsonPath('data.sensitive.curp', 'PEGJ800101HDFRRN09')
        ->assertJsonPath('data.sensitive.nss', '12345678901');

    expect(AuditLog::query()->where('action', 'integration.sensitive_read')->count())->toBe(1);
});

it('entrega colaboradores con asignación, paginación por cursor y jornadas', function () {
    $others = collect(range(1, 3))->map(fn () => $this->employee($this->org));
    ['token' => $token] = $this->integrationClient(['employees:read', 'attendance:read']);

    $first = $this->integration('GET', '/colaboradores?per_page=2', $token)->assertOk();
    expect($first->json('data'))->toHaveCount(2)
        ->and($first->json('data.0.assignment.branch.code'))->toBe('MATRIZ')
        ->and($first->json('meta.next_cursor'))->toBeString();
    $second = $this->integration('GET', '/colaboradores?per_page=2&cursor='.$first->json('meta.next_cursor'), $token)->assertOk();
    expect($second->json('data'))->toHaveCount(2)
        ->and($second->json('meta.next_cursor'))->toBeNull();

    $this->punchAt($this->emp, PunchType::ClockIn, '2026-11-17 15:00:00');
    $this->travelTo(now()->parse('2026-11-17 16:00:00'));
    expect(WorkdaySummary::query()->where('employee_id', $this->emp->id)->exists())->toBeTrue();

    $this->integration('GET', '/jornadas?desde=2026-11-17&hasta=2026-11-17&employee_number='.$this->emp->employee_number, $token)->assertOk()
        ->assertJsonPath('data.0.employee_number', $this->emp->employee_number)
        ->assertJsonPath('data.0.date', '2026-11-17');
    $this->integration('GET', '/jornadas/resumen?desde=2026-11-16&hasta=2026-11-22', $token)->assertOk()
        ->assertJsonPath('data.0.employee_number', $this->emp->employee_number);
    $this->integration('GET', '/jornadas?desde=2026-01-01&hasta=2026-12-31', $token)->assertStatus(422);
});
