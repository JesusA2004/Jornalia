<?php

use App\Domain\Integrations\Clients\IntegrationClientService;
use App\Models\AuditLog;
use App\Models\IntegrationClient;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Concerns\IntegrationApi;

uses(IntegrationApi::class);

beforeEach(function () {
    $this->setUpIntegration();
});

it('responde health sin token', function () {
    $this->getJson('/api/integraciones/v1/health')->assertOk()->assertJsonPath('data.status', 'ok');
});

it('rechaza peticiones sin token o con token inválido', function () {
    $this->getJson('/api/integraciones/v1/me')->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
    $this->integration('GET', '/me', 'mrc_falso_'.str_repeat('x', 40))->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
});

it('identifica al sistema con su token y guarda sólo el hash', function () {
    ['client' => $client, 'token' => $token] = $this->integrationClient(['employees:read', 'catalogs:read']);

    expect($token)->toStartWith($client->token_prefix.'_');
    $row = DB::table('integration_clients')->where('id', $client->id)->first();
    expect($row->token_hash)->toBe(hash('sha256', $token))
        ->and(json_encode($row))->not->toContain($token);

    $this->integration('GET', '/me', $token)->assertOk()
        ->assertJsonPath('data.client.name', 'Sistema de prueba')
        ->assertJsonPath('data.client.scopes', ['employees:read', 'catalogs:read'])
        ->assertJsonPath('data.responsible', $this->hr->name);

    expect($client->fresh()->request_count)->toBe(1)
        ->and($client->fresh()->last_used_at)->not->toBeNull()
        ->and((int) DB::table('integration_client_usage')->where('integration_client_id', $client->id)->value('requests'))->toBe(1);
});

it('un token revocado deja de funcionar y la reactivación emite uno nuevo', function () {
    ['client' => $client, 'token' => $token] = $this->integrationClient(['employees:read']);
    $service = app(IntegrationClientService::class);

    $service->revoke($this->hr, $client, 'Sistema dado de baja');
    $this->integration('GET', '/me', $token)->assertStatus(401)->assertJsonPath('code', 'client_revoked');

    $new = $service->reactivate($this->hr, $client->fresh(), 'Sistema reinstalado');
    $this->integration('GET', '/me', $token)->assertStatus(401);
    $this->integration('GET', '/me', $new)->assertOk();

    expect(IntegrationClient::query()->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'integration_client.revoked')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'integration_client.reactivated')->exists())->toBeTrue();
});

it('al rotar, el token anterior se invalida', function () {
    ['client' => $client, 'token' => $old] = $this->integrationClient(['employees:read']);
    $new = app(IntegrationClientService::class)->rotate($this->hr, $client);

    $this->integration('GET', '/me', $old)->assertStatus(401);
    $this->integration('GET', '/me', $new)->assertOk();
});

it('rechaza tokens vencidos e IP no autorizadas', function () {
    ['client' => $client, 'token' => $token] = $this->integrationClient(['employees:read'], extra: ['allowed_ips' => ['10.0.0.0/8']]);

    $this->integration('GET', '/me', $token)->assertStatus(403)->assertJsonPath('code', 'ip_not_allowed');

    $this->app['auth']->forgetGuards();
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])->withToken($token)->getJson('/api/integraciones/v1/me')->assertOk();

    $client->forceFill(['allowed_ips' => null, 'expires_at' => now()->subMinute()])->save();
    $this->integration('GET', '/me', $token)->assertStatus(401)->assertJsonPath('code', 'token_expired');
});

it('aplica el límite de peticiones por cliente', function () {
    ['client' => $client, 'token' => $token] = $this->integrationClient(['employees:read'], extra: ['rate_limit_per_minute' => 2]);

    $this->integration('GET', '/me', $token)->assertOk()->assertHeader('X-RateLimit-Limit', '2');
    $this->integration('GET', '/me', $token)->assertOk();
    $this->integration('GET', '/me', $token)->assertStatus(429)->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After');

    // Otro cliente no comparte el límite.
    ['token' => $other] = $this->integrationClient(['employees:read']);
    $this->integration('GET', '/me', $other)->assertOk();
});

it('deja de funcionar si el responsable se desactiva', function () {
    ['token' => $token] = $this->integrationClient(['employees:read']);
    $this->hr->forceFill(['status' => 'inactive'])->save();

    $this->integration('GET', '/me', $token)->assertStatus(403)->assertJsonPath('code', 'responsible_inactive');
});
