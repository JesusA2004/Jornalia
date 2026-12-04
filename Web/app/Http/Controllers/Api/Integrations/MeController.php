<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Domain\Integrations\Clients\IntegrationScopes;
use App\Http\Resources\V1\ApiFormat;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /me: identidad del sistema conectado, sus scopes y su límite.
 */
final class MeController extends IntegrationApiController
{
    public function __invoke(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $organization = app(CurrentOrganization::class)->require();

        return response()->json(['data' => [
            'client' => [
                'id' => $client->uuid,
                'name' => $client->name,
                'token_prefix' => $client->token_prefix,
                'scopes' => array_values(array_intersect(IntegrationScopes::all(), $client->scopes ?? [])),
                'rate_limit_per_minute' => $client->rateLimit(),
                'expires_at' => ApiFormat::dateTime($client->expires_at),
                'webhook' => [
                    'enabled' => (bool) $client->webhook_enabled,
                    'events' => $client->webhook_events ?? [],
                ],
            ],
            'organization' => [
                'name' => $organization->name,
                'timezone' => $organization->timezone,
            ],
            'responsible' => $this->user($request)->name,
            'server_time' => ApiFormat::dateTime(now()),
        ]]);
    }
}
