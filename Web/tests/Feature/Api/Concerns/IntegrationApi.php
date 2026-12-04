<?php

namespace Tests\Feature\Api\Concerns;

use App\Domain\Integrations\Clients\IntegrationClientService;
use App\Domain\Security\PermissionCatalog;
use App\Models\IntegrationClient;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsWorkforce;

/**
 * Utilidades para probar la API de integración como lo haría otro sistema de Mr. Lana:
 * token Bearer por sistema con scopes y un usuario responsable (RH con todas las sucursales).
 */
trait IntegrationApi
{
    use BuildsWorkforce;

    protected Organization $org;

    protected User $hr;

    protected function setUpIntegration(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-17 16:00:00', 'UTC'));
        $this->seedLegal();
        $this->org = $this->organization('Empresa A');
        $this->hr = $this->userIn($this->org, PermissionCatalog::ROLE_HR_ADMIN, allBranches: true);
    }

    /**
     * @param  list<string>  $scopes
     * @param  array<string, mixed>  $extra
     * @return array{client: IntegrationClient, token: string}
     */
    protected function integrationClient(array $scopes, ?User $responsible = null, array $extra = [], ?Organization $org = null): array
    {
        $org ??= $this->org;
        $responsible ??= $this->hr;
        $this->actingInOrganization($org);

        return app(IntegrationClientService::class)->create($responsible, $org, [
            'name' => 'Sistema de prueba',
            'scopes' => $scopes,
            'responsible_user_id' => $responsible->id,
        ] + $extra);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    protected function integration(string $method, string $uri, string $token, array $data = [], array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        $this->flushHeaders();

        return $this->withHeaders($headers)->withToken($token)->json($method, '/api/integraciones/v1'.$uri, $data);
    }
}
