<?php

use App\Domain\Security\PermissionCatalog;
use App\Models\IntegrationClient;
use Tests\Feature\Api\Concerns\IntegrationApi;

uses(IntegrationApi::class);

beforeEach(function () {
    $this->setUpIntegration();
});

it('da de alta un sistema desde la web y muestra el token una sola vez', function () {
    $this->actingAs($this->hr)->post('/integraciones/sistemas', [
        'name' => 'Nómina corporativa',
        'scopes' => ['employees:read', 'incidences:write'],
        'responsible_user_id' => $this->hr->id,
        'allowed_ips' => '10.0.0.0/8, 192.168.1.20',
        'rate_limit_per_minute' => 60,
    ])->assertRedirect()->assertSessionHas('integration_token');

    $client = IntegrationClient::query()->firstOrFail();
    $token = session('integration_token')['token'];
    expect($client->allowed_ips)->toBe(['10.0.0.0/8', '192.168.1.20'])
        ->and($client->token_hash)->toBe(hash('sha256', $token));

    $page = $this->actingAs($this->hr)->get('/integraciones')->assertOk();
    $props = $page->viewData('page')['props']['api_clients'];
    expect($props['clients'][0]['token_prefix'])->toBe($client->token_prefix)
        ->and(json_encode($props['clients']))->not->toContain($token);
});

it('revoca y reactiva con motivo; nunca borra', function () {
    ['client' => $client] = $this->integrationClient(['employees:read']);

    $this->actingAs($this->hr)->post("/integraciones/sistemas/{$client->id}/revocar", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($this->hr)->post("/integraciones/sistemas/{$client->id}/revocar", ['reason' => 'Contrato concluido'])->assertRedirect();
    expect($client->fresh()->status)->toBe('revoked');

    $this->actingAs($this->hr)->post("/integraciones/sistemas/{$client->id}/reactivar", ['reason' => 'Contrato renovado'])
        ->assertRedirect()->assertSessionHas('integration_token');
    expect($client->fresh()->status)->toBe('active')->and(IntegrationClient::withTrashed()->count())->toBe(1);
});

it('sólo administra quien tiene api_clients.manage y no otorga permisos operativos ajenos', function () {
    $supervisor = $this->userIn($this->org, 'Supervisor');
    $this->actingAs($supervisor)->post('/integraciones/sistemas', [
        'name' => 'X', 'scopes' => ['employees:read'], 'responsible_user_id' => $supervisor->id,
    ])->assertForbidden();

    $platform = $this->userIn($this->org, PermissionCatalog::ROLE_PLATFORM_ADMIN, allBranches: true);
    $this->actingAs($platform)->post('/integraciones/sistemas', [
        'name' => 'Sistema', 'scopes' => ['incidences:write'], 'responsible_user_id' => $this->hr->id,
    ])->assertSessionHasErrors('scopes');

    expect(IntegrationClient::query()->count())->toBe(0);
});
