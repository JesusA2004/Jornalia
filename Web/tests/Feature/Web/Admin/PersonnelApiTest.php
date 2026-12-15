<?php

use App\Domain\Integrations\People\HttpPeopleSource;
use App\Domain\Integrations\People\OutboundUrlGuard;
use App\Domain\Integrations\People\PeopleSynchronizer;
use App\Domain\Vacations\VacationService;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PersonnelApiConnection;
use App\Models\VacationAdjustment;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkforce;

/*
| API de personal genérica (contrato de People): configuración por organización
| con token cifrado y nunca expuesto, respaldo en .env, prueba de conexión y
| saldo inicial de vacaciones idempotente.
*/

uses(BuildsWorkforce::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seedLegal();
    config(['services.people.url' => null, 'services.people.token' => null, 'services.people.allow_private_network' => false]);
    // DNS simulado: los dominios de prueba resuelven a una IP pública; «interno.test» a la red privada.
    app()->instance(OutboundUrlGuard::class, new OutboundUrlGuard(fn (string $host) => match ($host) {
        'interno.test' => ['10.0.0.5'],
        default => ['93.184.216.34'],
    }));
    $this->org = $this->organization('Empresa API');
    $this->admin = $this->userIn($this->org, 'Administrador RH', allBranches: true);
});

it('guarda la URL y el token cifrado sin exponerlo al navegador ni a la bitácora', function () {
    $secret = 'token-super-secreto-123';

    $this->actingAs($this->admin)->put('/integraciones/api-personal', [
        'base_url' => 'https://personal.empresa.test/api/',
        'token' => $secret,
        'is_active' => true,
    ])->assertSessionHasNoErrors()->assertRedirect();

    $connection = PersonnelApiConnection::query()->firstOrFail();
    $raw = DB::table('personnel_api_connections')->where('id', $connection->id)->value('token');
    expect($connection->base_url)->toBe('https://personal.empresa.test/api')
        ->and($connection->token)->toBe($secret)
        ->and($raw)->not->toBe($secret)
        ->and($raw)->not->toContain($secret)
        ->and($connection->toArray())->not->toHaveKey('token');

    $response = $this->actingAs($this->admin)->get('/integraciones')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('integraciones/Index')
            ->where('personnel_api.configured', true)
            ->where('personnel_api.origin', 'organization')
            ->where('personnel_api.has_token', true)
            ->where('personnel_api.base_url', 'https://personal.empresa.test/api')
            ->missing('personnel_api.token'));
    expect($response->getContent())->not->toContain($secret);

    $logs = AuditLog::query()->where('action', 'integrations.personnel_api_saved')->get();
    expect($logs)->toHaveCount(1)
        ->and(json_encode($logs->first()->toArray()))->not->toContain($secret);

    // Token vacío: se conserva el actual.
    $this->actingAs($this->admin)->put('/integraciones/api-personal', [
        'base_url' => 'https://personal.empresa.test/api',
        'token' => '',
        'is_active' => false,
    ])->assertSessionHasNoErrors();
    expect($connection->fresh()->token)->toBe($secret)
        ->and($connection->fresh()->is_active)->toBeFalse();
});

it('exige el permiso de integraciones para configurar y probar', function () {
    $viewer = $this->userIn($this->org, 'Contraloría', allBranches: true);

    $this->actingAs($viewer)->put('/integraciones/api-personal', ['base_url' => 'https://x.test', 'token' => 't', 'is_active' => true])->assertForbidden();
    $this->actingAs($viewer)->post('/integraciones/api-personal/probar')->assertForbidden();
    expect(PersonnelApiConnection::query()->count())->toBe(0);
});

it('prueba la conexión y guarda cuántos registros y qué campos llegaron', function () {
    PersonnelApiConnection::query()->create(['base_url' => 'https://personal.empresa.test/api', 'token' => 'tok-org', 'is_active' => true]);
    Http::fake([
        'personal.empresa.test/api/employees*' => Http::response(['data' => [
            ['external_id' => 'X1', 'employee_number' => '1', 'first_name' => 'Ana', 'last_name' => 'Ruiz', 'vacation_days_used' => 2, 'campo_extra' => 'z'],
        ], 'next_page_url' => null]),
    ]);

    $this->actingAs($this->admin)->post('/integraciones/api-personal/probar')->assertRedirect();

    Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://personal.empresa.test/api/employees')
        && $r->hasHeader('Authorization', 'Bearer tok-org'));
    $c = PersonnelApiConnection::query()->firstOrFail();
    expect($c->last_test_ok)->toBeTrue()
        ->and($c->last_test_count)->toBe(1)
        ->and($c->last_test_fields)->toContain('vacation_days_used', 'campo_extra');
});

it('usa la configuración de la organización y, si no existe, el .env', function () {
    config(['services.people.url' => 'https://env.test/api', 'services.people.token' => 'tok-env']);
    Http::fake(['*' => Http::response(['data' => [], 'next_page_url' => null])]);

    // Sin conexión propia: respaldo en .env.
    iterator_to_array(app(HttpPeopleSource::class)->records());
    Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://env.test/api/employees')
        && $r->hasHeader('Authorization', 'Bearer tok-env'));

    // Con conexión propia: manda la organización.
    $connection = PersonnelApiConnection::query()->create(['base_url' => 'https://org.test/api', 'token' => 'tok-org', 'is_active' => true]);
    iterator_to_array(app(HttpPeopleSource::class)->records());
    Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://org.test/api/employees')
        && $r->hasHeader('Authorization', 'Bearer tok-org'));

    // Desactivada: queda sin configurar aunque exista el .env.
    $connection->forceFill(['is_active' => false])->save();
    expect(app(HttpPeopleSource::class)->isAvailable())->toBeFalse();
});

it('registra el saldo inicial de vacaciones sin duplicar y agrega sólo la diferencia', function () {
    $employee = $this->employee($this->org, hiredOn: '2024-01-15');
    $employee->forceFill(['external_source' => 'people', 'external_id' => 'P-1'])->save();
    PersonnelApiConnection::query()->create(['base_url' => 'https://personal.empresa.test/api', 'token' => 'tok', 'is_active' => true]);

    $row = fn (int $used) => ['data' => [[
        'external_id' => 'P-1', 'employee_number' => $employee->employee_number, 'first_name' => 'Ana', 'last_name' => 'Prueba',
        'seniority_starts_on' => '2022-03-01', 'vacation_days_used' => $used,
    ]], 'next_page_url' => null];
    Http::fake(['personal.empresa.test/api/employees*' => Http::sequence()->push($row(3))->push($row(3))->push($row(5))]);

    $sync = fn () => app(PeopleSynchronizer::class)->run($this->admin, app(HttpPeopleSource::class));

    $first = $sync();
    $employment = $employee->employments()->firstOrFail();
    $serviceYear = (int) CarbonImmutable::parse('2022-03-01')->diffInYears(CarbonImmutable::today());
    expect($first->status)->toBe('completed')
        ->and($employment->fresh()->seniority_starts_on->toDateString())->toBe('2022-03-01')
        ->and($first->stats['seniority_set'])->toBe(1)
        ->and($first->stats['vacation_balances'])->toBe(1)
        ->and($first->stats['vacation_details'][0]['vacation_days_used'])->toBe(3)
        ->and(VacationAdjustment::query()->where('employment_id', $employment->id)->pluck('days')->all())->toBe([-3]);

    $second = $sync();
    expect($second->stats['vacation_balances'])->toBe(0)
        ->and($second->stats['unchanged'])->toBe(1)
        ->and(VacationAdjustment::query()->count())->toBe(1);

    $third = $sync();
    $adjustments = VacationAdjustment::query()->where('employment_id', $employment->id)->orderBy('id')->get();
    expect($third->stats['vacation_balances'])->toBe(1)
        ->and($adjustments->pluck('days')->all())->toBe([-3, -2])
        ->and($adjustments->pluck('service_year')->unique()->all())->toBe([$serviceYear])
        ->and($adjustments->first()->created_by)->toBe($this->admin->id);

    $balance = app(VacationService::class)->balance(Employee::query()->findOrFail($employee->id));
    expect($balance['service_year'])->toBe($serviceYear)
        ->and($balance['entitled_days'])->toBe($balance['legal_days'] - 5);
});

it('da de alta con antigüedad reconocida y rechaza días inválidos', function () {
    PersonnelApiConnection::query()->create(['base_url' => 'https://personal.empresa.test/api', 'token' => 'tok', 'is_active' => true]);
    Http::fake(['personal.empresa.test/api/employees*' => Http::response(['data' => [
        ['external_id' => 'N-1', 'employee_number' => '9001', 'first_name' => 'Luis', 'last_name' => 'Mora', 'starts_on' => '2025-06-01', 'seniority_starts_on' => '2020-06-01', 'vacation_days_used' => 4],
        ['external_id' => 'N-2', 'employee_number' => '9002', 'first_name' => 'Eva', 'last_name' => 'Sol', 'starts_on' => '2025-06-01', 'vacation_days_used' => 'muchos'],
    ], 'next_page_url' => null])]);

    $run = app(PeopleSynchronizer::class)->run($this->admin, app(HttpPeopleSource::class));

    $hired = Employee::query()->where('employee_number', '9001')->firstOrFail();
    $employment = $hired->employments()->firstOrFail();
    expect($run->stats['created'])->toBe(1)
        ->and($run->stats['conflicts'])->toBe(1)
        ->and($employment->starts_on->toDateString())->toBe('2025-06-01')
        ->and($employment->seniority_starts_on->toDateString())->toBe('2020-06-01')
        ->and((int) VacationAdjustment::query()->where('employment_id', $employment->id)->sum('days'))->toBe(-4)
        ->and(Employee::query()->where('employee_number', '9002')->exists())->toBeFalse();
});

it('no guarda ni consulta una URL que apunte a localhost, red privada o metadatos', function () {
    foreach (['http://127.0.0.1/api', 'http://169.254.169.254/latest', 'http://[::1]/api', 'http://interno.test/api', 'http://100.64.0.1/api', 'ftp://personal.empresa.test'] as $url) {
        $this->actingAs($this->admin)->put('/integraciones/api-personal', ['base_url' => $url, 'token' => 't', 'is_active' => true])
            ->assertSessionHasErrors('base_url');
    }
    expect(PersonnelApiConnection::query()->count())->toBe(0);

    // Aunque llegue a guardarse (p. ej. el DNS cambió después), la prueba no sale hacia la red interna.
    PersonnelApiConnection::query()->create(['base_url' => 'http://interno.test/api', 'token' => 'tok', 'is_active' => true]);
    Http::fake();
    $this->actingAs($this->admin)->post('/integraciones/api-personal/probar')->assertRedirect();
    Http::assertNothingSent();
    expect(PersonnelApiConnection::query()->firstOrFail()->last_test_ok)->toBeFalse();
});

it('no sigue redirecciones de la API capturada y permite la red privada sólo si se configura', function () {
    PersonnelApiConnection::query()->create(['base_url' => 'https://personal.empresa.test/api', 'token' => 'tok', 'is_active' => true]);
    Http::fake(['*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/'])]);
    $this->actingAs($this->admin)->post('/integraciones/api-personal/probar');
    Http::assertSentCount(1);
    expect(PersonnelApiConnection::query()->firstOrFail()->last_test_ok)->toBeFalse();

    config(['services.people.allow_private_network' => true]);
    $this->actingAs($this->admin)->put('/integraciones/api-personal', ['base_url' => 'http://interno.test/api', 'token' => 't', 'is_active' => true])
        ->assertSessionHasNoErrors();
});
