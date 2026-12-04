<?php

namespace App\Http\Middleware;

use App\Domain\Integrations\Clients\IntegrationClientService;
use App\Models\IntegrationClient;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * API de integración: autentica al sistema conectado por su token (Bearer), aplica su
 * lista de IP y su límite de peticiones por minuto, y fija como contexto la organización
 * del cliente y a su usuario responsable (sus permisos y su alcance limitan el token).
 *
 * Registra el uso (contador diario y último uso) sin guardar el detalle de cada petición.
 */
final class AuthenticateIntegrationClient
{
    public const ATTRIBUTE = 'integration_client';

    public function __construct(
        private readonly IntegrationClientService $clients,
        private readonly CurrentOrganization $current,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $client = $this->clients->authenticate($request->bearerToken());
        if ($client === null) {
            return self::error('unauthenticated', 'Token de integración no válido.', 401);
        }
        if (! $client->isActive() || $client->trashed()) {
            return self::error('client_revoked', 'El acceso de este sistema fue revocado.', 401);
        }
        if ($client->isExpired()) {
            return self::error('token_expired', 'El token de este sistema venció. Solicita uno nuevo a Recursos Humanos o Sistemas.', 401);
        }
        if (! $this->clients->ipAllowed($client, $request->ip())) {
            return self::error('ip_not_allowed', 'La dirección IP no está autorizada para este sistema.', 403);
        }

        $key = 'integration-client:'.$client->id;
        $limit = $client->rateLimit();
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $retry = RateLimiter::availableIn($key);
            $this->recordUse($client, $request, true);

            return self::error('rate_limited', 'Demasiadas solicitudes. Intenta en un momento.', 429)->withHeaders([
                'Retry-After' => $retry,
                'X-RateLimit-Limit' => $limit,
                'X-RateLimit-Remaining' => 0,
            ]);
        }
        RateLimiter::hit($key, 60);

        /** @var User|null $responsible */
        $responsible = User::query()->find($client->responsible_user_id);
        if (! $this->clients->responsibleIsValid($client, $responsible)) {
            return self::error('responsible_inactive', 'El usuario responsable de este sistema ya no está activo. Asigna otro responsable.', 403);
        }

        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($client->organization_id);
        $this->current->set($organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($organization->id);
        $responsible->unsetRelation('roles')->unsetRelation('permissions');
        Auth::setUser($responsible);
        $request->setUserResolver(fn () => $responsible);
        $request->attributes->set(self::ATTRIBUTE, $client);

        $response = $next($request);

        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) max(0, RateLimiter::remaining($key, $limit)));
        $this->recordUse($client, $request, $response->getStatusCode() >= 400);

        return $response;
    }

    public static function client(Request $request): IntegrationClient
    {
        /** @var IntegrationClient $client */
        $client = $request->attributes->get(self::ATTRIBUTE);

        return $client;
    }

    public static function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], $status);
    }

    private function recordUse(IntegrationClient $client, Request $request, bool $error): void
    {
        try {
            $this->clients->recordUse($client, $request->ip(), ! $request->isMethodSafe(), $error);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
