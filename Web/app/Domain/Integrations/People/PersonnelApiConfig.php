<?php

namespace App\Domain\Integrations\People;

use App\Domain\Audit\AuditLogger;
use App\Models\PersonnelApiConnection;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Configuración de la API de personal (contrato de People) por organización.
 *
 *  - Si la organización activa tiene conexión guardada, manda ella (aunque esté
 *    desactivada: entonces queda «Sin configurar»).
 *  - Si no, se usa `services.people.url` / `services.people.token` (.env) por
 *    compatibilidad.
 *
 * El token nunca sale de aquí hacia el navegador ni hacia la bitácora.
 */
final class PersonnelApiConfig
{
    /** Campos de colaborador que se aceptan (mismos nombres que People). */
    public const EMPLOYEE_FIELDS = [
        'external_id', 'employee_number', 'first_name', 'last_name', 'second_last_name',
        'email', 'phone', 'birth_date', 'curp', 'rfc', 'nss', 'starts_on',
        'seniority_starts_on', 'vacation_days_used',
        'branch_code', 'department_code', 'subdepartment_code', 'area_code', 'group_code',
        'position_code', 'schedule_code', 'contract_type', 'work_modality',
    ];

    public function __construct(
        private readonly CurrentOrganization $current,
        private readonly AuditLogger $audit,
        private readonly OutboundUrlGuard $guard,
    ) {}

    public function connection(): ?PersonnelApiConnection
    {
        $organizationId = $this->current->id();
        if ($organizationId === null) {
            return null;
        }

        return PersonnelApiConnection::query()->withoutGlobalScopes()
            ->where('organization_id', $organizationId)->first();
    }

    /**
     * `guarded`: la URL la capturó un usuario (no el .env) y pasa por la protección SSRF.
     *
     * @return array{url:string, token:string, guarded:bool}|null
     */
    public function credentials(): ?array
    {
        $connection = $this->connection();
        if ($connection !== null) {
            return $connection->is_active && filled($connection->base_url) && filled($connection->token)
                ? ['url' => rtrim($connection->base_url, '/'), 'token' => (string) $connection->token, 'guarded' => true]
                : null;
        }

        $url = config('services.people.url');
        $token = config('services.people.token');

        return filled($url) && filled($token) ? ['url' => rtrim((string) $url, '/'), 'token' => (string) $token, 'guarded' => false] : null;
    }

    /**
     * URL capturada por el usuario: sin redirecciones y con la IP validada fijada.
     *
     * @param  array{url:string, token:string, guarded:bool}  $credentials
     *
     * @throws PeopleSourceException
     */
    private function client(array $credentials, int $timeout): PendingRequest
    {
        $request = Http::withToken($credentials['token'])->acceptJson()->timeout($timeout);
        if (! $credentials['guarded']) {
            return $request;
        }

        $pinned = $this->guard->check($credentials['url']);
        $request = $request->withoutRedirecting();
        if ($pinned !== null) {
            $ip = str_contains($pinned['ip'], ':') ? '['.$pinned['ip'].']' : $pinned['ip'];
            $request = $request->withOptions(['curl' => [CURLOPT_RESOLVE => [$pinned['host'].':'.$pinned['port'].':'.$ip]]]);
        }

        return $request;
    }

    /**
     * Valida la URL antes de guardarla (esquema y que no apunte a una red interna).
     *
     * @throws PeopleSourceException
     */
    public function assertAllowedUrl(string $url): void
    {
        $this->guard->check($url, requireResolvable: false);
    }

    public function isConfigured(): bool
    {
        return $this->credentials() !== null;
    }

    /**
     * Petición GET autenticada a `{url}/{resource}`.
     *
     * @param  array<string, mixed>  $query
     */
    public function get(string $resource, array $query = [], int $timeout = 20): Response
    {
        $credentials = $this->credentials() ?? throw new PeopleSourceException('La API de personal no está configurada.');

        try {
            return $this->client($credentials, $timeout)->retry(2, 500, throw: false)
                ->get($credentials['url'].'/'.ltrim($resource, '/'), $query);
        } catch (ConnectionException $e) {
            throw new PeopleSourceException("No fue posible conectar con la API de personal ({$resource}).", previous: $e);
        }
    }

    /**
     * Estado para la pantalla (sin token).
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $c = $this->connection();
        $envConfigured = filled(config('services.people.url')) && filled(config('services.people.token'));

        return [
            'configured' => $this->isConfigured(),
            'origin' => $c !== null ? 'organization' : ($envConfigured ? 'environment' : null),
            'base_url' => $c?->base_url,
            'has_token' => $c !== null && filled($c->token),
            'is_active' => $c?->is_active ?? false,
            'updated_at' => $c?->updated_at?->toIso8601String(),
            'last_test' => $c?->last_tested_at ? [
                'at' => $c->last_tested_at->toIso8601String(),
                'ok' => (bool) $c->last_test_ok,
                'message' => $c->last_test_message,
                'count' => $c->last_test_count,
                'fields' => $c->last_test_fields ?? [],
            ] : null,
            'accepted_fields' => self::EMPLOYEE_FIELDS,
        ];
    }

    /**
     * Guarda la conexión de la organización activa. Token vacío = se conserva el actual.
     */
    public function save(User $by, string $baseUrl, ?string $token, bool $active): PersonnelApiConnection
    {
        $organizationId = $this->current->require()->id;
        $connection = $this->connection() ?? new PersonnelApiConnection(['organization_id' => $organizationId]);
        $before = $connection->exists ? ['base_url' => $connection->base_url, 'is_active' => $connection->is_active] : null;
        $tokenReplaced = filled($token);

        $connection->fill([
            'base_url' => rtrim(trim($baseUrl), '/'),
            'is_active' => $active,
            'updated_by' => $by->id,
        ]);
        if ($tokenReplaced) {
            $connection->token = trim((string) $token);
        }
        if ($connection->isDirty(['base_url', 'token'])) {
            $connection->forceFill(['last_tested_at' => null, 'last_test_ok' => null, 'last_test_message' => null, 'last_test_count' => null, 'last_test_fields' => null]);
        }
        $connection->save();

        $this->audit->log('integrations.personnel_api_saved', $connection, 'Configuración de la API de personal actualizada', [
            'token_replaced' => $tokenReplaced,
        ], $organizationId, $before, ['base_url' => $connection->base_url, 'is_active' => $connection->is_active]);

        return $connection;
    }

    /**
     * Prueba de conexión: GET {url}/employees?page=1 con tiempo de espera corto.
     *
     * @return array{ok:bool, message:string, count:int|null, fields:list<string>}
     */
    public function test(User $by): array
    {
        $result = ['ok' => false, 'message' => '', 'count' => null, 'fields' => []];
        $credentials = $this->credentials();

        if ($credentials === null) {
            $result['message'] = 'Sin configurar o desactivada.';
        } else {
            try {
                $response = $this->client($credentials, 8)
                    ->get($credentials['url'].'/employees', ['page' => 1]);
                $data = $response->json('data');
                if ($response->redirect()) {
                    $result['message'] = 'La API respondió con una redirección: usa la URL final.';
                } elseif (! $response->successful()) {
                    $result['message'] = 'La API respondió con estado '.$response->status().'.';
                } elseif (! is_array($data)) {
                    $result['message'] = 'La respuesta no trae el arreglo «data».';
                } else {
                    $fields = [];
                    foreach (array_slice($data, 0, 50) as $row) {
                        if (is_array($row)) {
                            $fields += array_fill_keys(array_map('strval', array_keys($row)), true);
                        }
                    }
                    $result = [
                        'ok' => true,
                        'message' => count($data).' registro(s) en la primera página'.($response->json('next_page_url') ? '; hay más páginas.' : '.'),
                        'count' => count($data),
                        'fields' => array_keys($fields),
                    ];
                }
            } catch (Throwable $e) {
                $result['message'] = match (true) {
                    $e instanceof PeopleSourceException => $e->getMessage(),
                    $e instanceof ConnectionException => 'No fue posible conectar (tiempo agotado o dirección inválida).',
                    default => 'Error al leer la respuesta.',
                };
            }
        }

        $connection = $this->connection();
        if ($connection !== null) {
            $connection->forceFill([
                'last_tested_at' => now(),
                'last_test_ok' => $result['ok'],
                'last_test_message' => mb_substr($result['message'], 0, 255),
                'last_test_count' => $result['count'],
                'last_test_fields' => array_slice($result['fields'], 0, 100),
            ])->save();
        }

        $this->audit->log('integrations.personnel_api_tested', $connection, 'Prueba de conexión con la API de personal: '.($result['ok'] ? 'correcta' : 'fallida'), [
            'ok' => $result['ok'], 'count' => $result['count'],
        ]);

        return $result;
    }
}
