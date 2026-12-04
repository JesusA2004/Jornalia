<?php

namespace App\Domain\Integrations\Clients;

use App\Domain\Audit\AuditLogger;
use App\Models\IntegrationClient;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Alta y ciclo de vida de los sistemas conectados (tokens por sistema).
 *
 *  - El token se muestra UNA vez (alta y rotación); en BD queda su SHA-256 y un prefijo.
 *  - Cada scope exige que el usuario responsable Y quien da de alta tengan el permiso
 *    equivalente: nadie entrega a un sistema lo que él mismo no puede hacer.
 *  - Revocar y reactivar exigen motivo y quedan en bitácora. No hay borrado físico.
 */
final class IntegrationClientService
{
    public const TOKEN_PREFIX = 'mrc_';

    public const WEBHOOK_SECRET_PREFIX = 'whsec_';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{name:string, description?:?string, scopes:list<string>, responsible_user_id:int, allowed_ips?:list<string>|string|null, rate_limit_per_minute?:?int, expires_at?:?string}  $data
     * @return array{client: IntegrationClient, token: string}
     */
    public function create(User $by, Organization $organization, array $data): array
    {
        $responsible = $this->resolveResponsible($organization, (int) $data['responsible_user_id']);
        $scopes = $this->assertScopes($by, $responsible, $data['scopes']);
        $ips = $this->normalizeIps($data['allowed_ips'] ?? null);

        return DB::transaction(function () use ($by, $organization, $data, $responsible, $scopes, $ips) {
            [$token, $prefix] = self::generateToken();
            $client = IntegrationClient::query()->create([
                'organization_id' => $organization->id,
                'uuid' => (string) Str::uuid(),
                'name' => trim($data['name']),
                'description' => self::blankToNull($data['description'] ?? null),
                'scopes' => $scopes,
                'status' => IntegrationClient::STATUS_ACTIVE,
                'token_prefix' => $prefix,
                'token_hash' => self::hash($token),
                'allowed_ips' => $ips,
                'rate_limit_per_minute' => $this->rateLimit($data['rate_limit_per_minute'] ?? null),
                'expires_at' => $this->expiry($data['expires_at'] ?? null),
                'responsible_user_id' => $responsible->id,
                'created_by' => $by->id,
            ]);

            $this->audit->log('integration_client.created', $client, "Sistema conectado dado de alta: {$client->name}", [
                'scopes' => $scopes,
                'responsible_user_id' => $responsible->id,
                'allowed_ips' => $ips,
                'token_prefix' => $prefix,
            ], $organization->id);

            return ['client' => $client, 'token' => $token];
        });
    }

    /**
     * @param  array{name:string, description?:?string, scopes:list<string>, responsible_user_id:int, allowed_ips?:list<string>|string|null, rate_limit_per_minute?:?int, expires_at?:?string}  $data
     */
    public function update(User $by, IntegrationClient $client, array $data): IntegrationClient
    {
        $organization = Organization::query()->findOrFail($client->organization_id);
        $responsible = $this->resolveResponsible($organization, (int) $data['responsible_user_id']);
        $scopes = $this->assertScopes($by, $responsible, $data['scopes']);

        $before = $client->only(['name', 'description', 'scopes', 'allowed_ips', 'rate_limit_per_minute', 'expires_at', 'responsible_user_id']);
        $client->forceFill([
            'name' => trim($data['name']),
            'description' => self::blankToNull($data['description'] ?? null),
            'scopes' => $scopes,
            'allowed_ips' => $this->normalizeIps($data['allowed_ips'] ?? null),
            'rate_limit_per_minute' => $this->rateLimit($data['rate_limit_per_minute'] ?? null),
            'expires_at' => $this->expiry($data['expires_at'] ?? null),
            'responsible_user_id' => $responsible->id,
        ]);
        // Un evento suscrito sin el scope de lectura correspondiente deja de enviarse.
        $client->webhook_events = array_values(array_filter($client->webhook_events ?? [], fn (string $e) => in_array(IntegrationScopes::EVENT_SCOPES[$e] ?? '', $scopes, true)));
        $client->save();

        $this->audit->log('integration_client.updated', $client, "Sistema conectado modificado: {$client->name}", [], $client->organization_id,
            self::jsonable($before), self::jsonable($client->only(array_keys($before))));

        return $client;
    }

    /**
     * Nuevo token; el anterior deja de funcionar de inmediato.
     */
    public function rotate(User $by, IntegrationClient $client): string
    {
        if (! $client->isActive()) {
            throw ValidationException::withMessages(['client' => 'Reactiva el sistema antes de rotar su token.']);
        }
        [$token, $prefix] = self::generateToken();
        $old = $client->token_prefix;
        $client->forceFill(['token_hash' => self::hash($token), 'token_prefix' => $prefix, 'token_rotated_at' => now()])->save();
        $this->audit->log('integration_client.token_rotated', $client, "Token rotado: {$client->name}", ['old_prefix' => $old, 'new_prefix' => $prefix, 'by' => $by->id], $client->organization_id);

        return $token;
    }

    public function revoke(User $by, IntegrationClient $client, string $reason): IntegrationClient
    {
        if (! $client->isActive()) {
            throw ValidationException::withMessages(['reason' => 'El sistema ya está revocado.']);
        }
        $client->forceFill([
            'status' => IntegrationClient::STATUS_REVOKED,
            'revoked_at' => now(),
            'revoked_by' => $by->id,
            'revoke_reason' => trim($reason),
        ])->save();
        $this->audit->log('integration_client.revoked', $client, "Sistema conectado revocado: {$client->name}", ['reason' => $reason], $client->organization_id);

        return $client;
    }

    /**
     * Reactiva con motivo. Por seguridad emite un token nuevo: el anterior no vuelve a servir.
     */
    public function reactivate(User $by, IntegrationClient $client, string $reason): string
    {
        if ($client->isActive()) {
            throw ValidationException::withMessages(['reason' => 'El sistema ya está activo.']);
        }
        $organization = Organization::query()->findOrFail($client->organization_id);
        $responsible = $this->resolveResponsible($organization, $client->responsible_user_id);
        $this->assertScopes($by, $responsible, $client->scopes ?? []);

        [$token, $prefix] = self::generateToken();
        $client->forceFill([
            'status' => IntegrationClient::STATUS_ACTIVE,
            'token_hash' => self::hash($token),
            'token_prefix' => $prefix,
            'token_rotated_at' => now(),
            'revoked_at' => null,
            'revoked_by' => null,
            'revoke_reason' => null,
        ])->save();
        $this->audit->log('integration_client.reactivated', $client, "Sistema conectado reactivado: {$client->name}", ['reason' => $reason, 'new_prefix' => $prefix], $client->organization_id);

        return $token;
    }

    /**
     * Configura el webhook saliente. Devuelve el secreto de firma sólo cuando se genera
     * (primera vez o a petición); en otro caso, null.
     *
     * @param  array<int, mixed>  $events
     */
    public function configureWebhook(User $by, IntegrationClient $client, bool $enabled, ?string $url, array $events, bool $regenerateSecret = false): ?string
    {
        $url = self::blankToNull($url);
        if ($enabled && $url === null) {
            throw ValidationException::withMessages(['webhook_url' => 'Indica la URL que recibirá los avisos.']);
        }
        if ($url !== null) {
            $this->assertWebhookUrl($url);
        }
        $events = array_values(array_unique(array_filter($events, fn ($e) => is_string($e) && isset(IntegrationScopes::WEBHOOK_EVENTS[$e]))));
        foreach ($events as $event) {
            if (! $client->hasScope(IntegrationScopes::EVENT_SCOPES[$event])) {
                throw ValidationException::withMessages(['webhook_events' => 'El evento «'.IntegrationScopes::WEBHOOK_EVENTS[$event].'» requiere el permiso '.IntegrationScopes::EVENT_SCOPES[$event].'.']);
            }
        }
        if ($enabled && $events === []) {
            throw ValidationException::withMessages(['webhook_events' => 'Selecciona al menos un evento.']);
        }

        $secret = null;
        if ($regenerateSecret || $client->webhook_secret === null) {
            $secret = self::WEBHOOK_SECRET_PREFIX.Str::random(40);
            $client->webhook_secret = $secret;
        }
        $before = $client->only(['webhook_enabled', 'webhook_url', 'webhook_events']);
        $client->forceFill(['webhook_enabled' => $enabled, 'webhook_url' => $url, 'webhook_events' => $events])->save();

        $this->audit->log('integration_client.webhook_configured', $client, "Webhook configurado: {$client->name}", [
            'secret_regenerated' => $secret !== null,
        ], $client->organization_id, $before, $client->only(array_keys($before)));

        return $secret;
    }

    /**
     * Cliente activo para el token recibido. Sólo se compara el SHA-256.
     */
    public function authenticate(?string $token): ?IntegrationClient
    {
        if ($token === null || ! str_starts_with($token, self::TOKEN_PREFIX) || strlen($token) > 120) {
            return null;
        }

        /** @var IntegrationClient|null $client */
        $client = IntegrationClient::query()->withoutGlobalScopes()->where('token_hash', self::hash($token))->first();

        return $client;
    }

    public function ipAllowed(IntegrationClient $client, ?string $ip): bool
    {
        $allowed = $client->allowed_ips ?? [];

        return $allowed === [] || ($ip !== null && IpUtils::checkIp($ip, $allowed));
    }

    /**
     * Contador de uso por cliente y por día (sin registro detallado de peticiones).
     */
    public function recordUse(IntegrationClient $client, ?string $ip, bool $write, bool $error): void
    {
        DB::table('integration_clients')->where('id', $client->id)->update([
            'last_used_at' => now(),
            'last_used_ip' => $ip,
            'request_count' => DB::raw('request_count + 1'),
        ]);
        DB::table('integration_client_usage')->upsert(
            [['integration_client_id' => $client->id, 'date' => now()->toDateString(), 'requests' => 1, 'errors' => (int) $error, 'writes' => (int) $write]],
            ['integration_client_id', 'date'],
            [
                'requests' => DB::raw('requests + 1'),
                'errors' => DB::raw('errors + '.(int) $error),
                'writes' => DB::raw('writes + '.(int) $write),
            ],
        );
    }

    /**
     * Usuarios que pueden responder por un sistema conectado: activos en la organización,
     * nunca el superadministrador técnico.
     *
     * @return list<array{value:string, label:string, description:?string}>
     */
    public function responsibleOptions(Organization $organization): array
    {
        return array_values(User::query()
            ->where('is_super_admin', false)
            ->whereHas('organizations', fn ($q) => $q->where('organizations.id', $organization->id)->where('organization_user.status', 'active'))
            ->whereHas('roles')
            ->orderBy('name')->limit(300)->get(['id', 'name', 'email'])
            ->map(fn (User $u) => ['value' => (string) $u->id, 'label' => (string) $u->name, 'description' => $u->email])
            ->all());
    }

    /**
     * ¿El responsable sigue habilitado? (activo, miembro activo de la organización).
     */
    public function responsibleIsValid(IntegrationClient $client, ?User $user): bool
    {
        return $user !== null && $user->isActive() && ! $user->is_super_admin && $user->belongsToOrganization($client->organization_id);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return array{0:string, 1:string} token completo y prefijo visible
     */
    private static function generateToken(): array
    {
        $prefix = self::TOKEN_PREFIX.Str::lower(Str::random(8));

        return [$prefix.'_'.Str::random(40), $prefix];
    }

    private function resolveResponsible(Organization $organization, int $userId): User
    {
        $user = User::query()->find($userId);
        if ($user === null || ! $user->isActive() || $user->is_super_admin || ! $user->belongsToOrganization($organization->id)) {
            throw ValidationException::withMessages(['responsible_user_id' => 'Selecciona un usuario activo de la organización como responsable.']);
        }

        return $user;
    }

    /**
     * @param  array<int, mixed>  $scopes
     * @return list<string>
     */
    private function assertScopes(User $by, User $responsible, array $scopes): array
    {
        $scopes = array_values(array_unique(array_filter($scopes, fn ($s) => is_string($s) && isset(IntegrationScopes::SCOPES[$s]))));
        if ($scopes === []) {
            throw ValidationException::withMessages(['scopes' => 'Selecciona al menos un permiso.']);
        }
        if (in_array('employees:sensitive', $scopes, true) && ! in_array('employees:read', $scopes, true)) {
            throw ValidationException::withMessages(['scopes' => 'Los identificadores oficiales requieren también «Consultar colaboradores».']);
        }

        $responsible->unsetRelation('roles')->unsetRelation('permissions');
        foreach ($scopes as $scope) {
            $permission = (string) IntegrationScopes::permissionFor($scope);
            if (! $responsible->can($permission)) {
                throw ValidationException::withMessages(['scopes' => "El responsable no tiene el permiso que exige «{$scope}»."]);
            }
            if ($by->id !== $responsible->id && ! $by->can($permission)) {
                throw ValidationException::withMessages(['scopes' => "No puedes otorgar «{$scope}»: tú no tienes ese permiso."]);
            }
        }

        return $scopes;
    }

    /**
     * @param  list<string>|string|null  $ips
     * @return list<string>|null
     */
    private function normalizeIps(array|string|null $ips): ?array
    {
        if (is_string($ips)) {
            $ips = preg_split('/[\s,;]+/', $ips) ?: [];
        }
        $ips = array_values(array_unique(array_filter(array_map(fn ($ip) => trim((string) $ip), $ips ?? []), fn ($ip) => $ip !== '')));
        foreach ($ips as $ip) {
            [$address, $bits] = array_pad(explode('/', $ip, 2), 2, null);
            $valid = filter_var($address, FILTER_VALIDATE_IP) !== false
                && ($bits === null || (ctype_digit($bits) && (int) $bits <= (str_contains($address, ':') ? 128 : 32)));
            if (! $valid) {
                throw ValidationException::withMessages(['allowed_ips' => "«{$ip}» no es una IP ni un rango CIDR válido."]);
            }
        }

        return $ips === [] ? null : $ips;
    }

    private function rateLimit(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $limit = (int) $value;
        $max = (int) config('integrations.rate_limit_max', 600);
        if ($limit < 1 || $limit > $max) {
            throw ValidationException::withMessages(['rate_limit_per_minute' => "El límite debe estar entre 1 y {$max} peticiones por minuto."]);
        }

        return $limit;
    }

    private function expiry(?string $value): ?CarbonImmutable
    {
        if (blank($value)) {
            return null;
        }
        $date = CarbonImmutable::parse((string) $value)->endOfDay();
        if ($date->isPast()) {
            throw ValidationException::withMessages(['expires_at' => 'La vigencia debe ser una fecha futura.']);
        }

        return $date;
    }

    private function assertWebhookUrl(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $allowHttp = (bool) config('integrations.webhooks.allow_http', false);
        $invalid = filter_var($url, FILTER_VALIDATE_URL) === false || $host === ''
            || ! ($scheme === 'https' || ($allowHttp && $scheme === 'http'))
            || isset($parts['user']) || isset($parts['pass'])
            || strlen($url) > 500;
        if ($invalid) {
            throw ValidationException::withMessages(['webhook_url' => 'Usa una URL https:// válida, sin usuario ni contraseña.']);
        }
        // Nunca hacia el propio servidor ni a direcciones de metadatos de la nube.
        $blocked = in_array($host, ['localhost', '0.0.0.0', '[::1]', '::1'], true)
            || str_starts_with($host, '127.') || str_starts_with($host, '169.254.');
        if ($blocked && ! $allowHttp) {
            throw ValidationException::withMessages(['webhook_url' => 'La URL no puede apuntar a este servidor.']);
        }
    }

    private static function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function jsonable(array $values): array
    {
        return array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format(DATE_ATOM) : $v, $values);
    }
}
