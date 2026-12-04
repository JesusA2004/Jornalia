<?php

namespace App\Http\Middleware;

use App\Domain\Integrations\Clients\IntegrationScopes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige un scope del sistema conectado y el permiso equivalente de su responsable.
 * Uso: `EnsureIntegrationScope::class.':employees:read'`.
 */
final class EnsureIntegrationScope
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $client = AuthenticateIntegrationClient::client($request);
        $permission = IntegrationScopes::permissionFor($scope);

        if (! $client->hasScope($scope)) {
            return AuthenticateIntegrationClient::error('insufficient_scope', "Este sistema no tiene el permiso «{$scope}».", 403)
                ->withHeaders(['X-MrClock-Required-Scope' => $scope]);
        }
        if ($permission === null || ! $request->user()?->can($permission)) {
            return AuthenticateIntegrationClient::error('insufficient_scope', "El usuario responsable ya no tiene el permiso que exige «{$scope}».", 403)
                ->withHeaders(['X-MrClock-Required-Scope' => $scope]);
        }

        return $next($request);
    }
}
