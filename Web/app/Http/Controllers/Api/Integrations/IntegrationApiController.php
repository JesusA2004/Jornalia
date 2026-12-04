<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Domain\Audit\AuditLogger;
use App\Domain\Security\AccessScope;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateIntegrationClient;
use App\Models\Employee;
use App\Models\IntegrationClient;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Base de la API de integración (`/api/integraciones/v1`): envoltorio `{ data, meta }`,
 * paginación por cursor y filtros comunes. Toda consulta de personal pasa por el
 * alcance (`AccessScope`) del usuario responsable del cliente.
 */
abstract class IntegrationApiController extends Controller
{
    protected function client(Request $request): IntegrationClient
    {
        return AuthenticateIntegrationClient::client($request);
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    protected function scope(): AccessScope
    {
        return app(AccessScope::class);
    }

    protected function timezone(): string
    {
        return app(CurrentOrganization::class)->require()->timezone ?? (string) config('app.timezone', 'UTC');
    }

    protected function perPage(Request $request): int
    {
        $max = (int) config('integrations.per_page_max', 200);

        return max(1, min($max, (int) $request->integer('per_page', (int) config('integrations.per_page', 50))));
    }

    /**
     * @param  CursorPaginator<int, mixed>  $page
     * @param  class-string<JsonResource>  $resource
     */
    protected function cursor(Request $request, CursorPaginator $page, string $resource): JsonResponse
    {
        return response()->json([
            'data' => array_values($resource::collection($page->items())->resolve($request)),
            'meta' => [
                'per_page' => $page->perPage(),
                'next_cursor' => $page->nextCursor()?->encode(),
                'prev_cursor' => $page->previousCursor()?->encode(),
            ],
        ]);
    }

    /**
     * Rango `desde`/`hasta` (YYYY-MM-DD) obligatorio y acotado.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    protected function range(Request $request, ?int $maxDays = null): array
    {
        $request->validate([
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ]);
        $from = CarbonImmutable::parse((string) $request->query('desde'));
        $to = CarbonImmutable::parse((string) $request->query('hasta'));
        $max = $maxDays ?? (int) config('integrations.max_range_days', 62);
        if ($from->diffInDays($to) + 1 > $max) {
            throw ValidationException::withMessages(['hasta' => "El rango máximo es de {$max} días."]);
        }

        return [$from, $to];
    }

    /**
     * Filtro `updated_since` (ISO-8601). Devuelve la fecha en UTC o null.
     */
    protected function updatedSince(Request $request): ?CarbonImmutable
    {
        $value = $request->query('updated_since');
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value)->utc();
        } catch (Throwable) {
            throw ValidationException::withMessages(['updated_since' => 'Usa una fecha y hora ISO-8601, p. ej. 2026-12-01T00:00:00Z.']);
        }
    }

    /**
     * Colaborador por número dentro del alcance del responsable (404 si no existe o no lo ve).
     */
    protected function employeeByNumber(Request $request, string $number): Employee
    {
        $employee = $this->scope()->employees($this->user($request))->where('employee_number', $number)->first();
        if ($employee === null) {
            abort(404);
        }

        return $employee;
    }

    /**
     * Filtro opcional `employee_number` restringido al alcance; null si no se envió.
     */
    protected function employeeFilter(Request $request): ?int
    {
        $number = $request->query('employee_number');

        return $number === null || $number === '' ? null : $this->employeeByNumber($request, (string) $number)->id;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function audit(Request $request, string $action, string $description, array $context = []): void
    {
        $client = $this->client($request);
        app(AuditLogger::class)->log($action, $client, $description." ({$client->name})", [
            'integration_client_id' => $client->id,
            'token_prefix' => $client->token_prefix,
        ] + $context, $client->organization_id);
    }
}
