<?php

namespace App\Http\Controllers\Web\Admin;

use App\Domain\Integrations\Clients\IntegrationClientService;
use App\Domain\Integrations\Clients\IntegrationEvents;
use App\Domain\Integrations\Clients\IntegrationScopes;
use App\Models\IntegrationClient;
use App\Models\IntegrationWebhookDelivery;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * «Sistemas conectados» (pestaña de Integraciones): alta de sistemas externos con
 * token y permisos por recurso, rotación, revocación/reactivación con motivo y
 * webhooks salientes. El token y el secreto del webhook se muestran UNA sola vez
 * (flash de sesión); en BD sólo queda el hash del token. Sin borrado físico.
 */
class IntegrationClientController extends AdminController
{
    private const FLASH_TOKEN = 'integration_token';

    private const FLASH_SECRET = 'integration_webhook_secret';

    public function __construct(
        private readonly IntegrationClientService $clients,
        private readonly IntegrationEvents $events,
    ) {}

    /**
     * Props de la pestaña para `integraciones/Index` (las consume IntegrationController).
     *
     * @return array<string, mixed>|null
     */
    public function props(Request $request): ?array
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->can('api_clients.view')) {
            return null;
        }
        $organization = app(CurrentOrganization::class)->require();

        $clients = IntegrationClient::query()
            ->with(['responsible:id,name', 'createdBy:id,name', 'revokedBy:id,name'])
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")->orderBy('name')
            ->limit(200)->get();
        $ids = $clients->pluck('id');

        $deliveries = IntegrationWebhookDelivery::query()->whereIn('integration_client_id', $ids)
            ->latest('id')->limit(400)->get()->groupBy('integration_client_id');
        $usage = DB::table('integration_client_usage')->whereIn('integration_client_id', $ids)
            ->where('date', '>=', now()->subDays(13)->toDateString())
            ->orderBy('date')->get()->groupBy('integration_client_id');

        return [
            'can' => ['manage' => $user->can('api_clients.manage')],
            'clients' => $clients->map(fn (IntegrationClient $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'description' => $c->description,
                'status' => $c->isActive() ? ($c->isExpired() ? 'expired' : 'active') : 'revoked',
                'scopes' => $c->scopes ?? [],
                'token_prefix' => $c->token_prefix,
                'token_rotated_at' => $c->token_rotated_at?->toIso8601String(),
                'allowed_ips' => $c->allowed_ips ?? [],
                'rate_limit_per_minute' => $c->rate_limit_per_minute,
                'effective_rate_limit' => $c->rateLimit(),
                'expires_at' => $c->expires_at?->toDateString(),
                'last_used_at' => $c->last_used_at?->toIso8601String(),
                'last_used_ip' => $c->last_used_ip,
                'request_count' => (int) $c->request_count,
                'responsible' => $c->responsible ? ['id' => $c->responsible->id, 'name' => $c->responsible->name] : null,
                'created_by' => $c->createdBy?->name,
                'created_at' => $c->created_at->toIso8601String(),
                'revoked_at' => $c->revoked_at?->toIso8601String(),
                'revoked_by' => $c->revokedBy?->name,
                'revoke_reason' => $c->revoke_reason,
                'webhook' => [
                    'enabled' => (bool) $c->webhook_enabled,
                    'url' => $c->webhook_url,
                    'events' => $c->webhook_events ?? [],
                    'has_secret' => $c->webhook_secret !== null,
                ],
                'deliveries' => ($deliveries->get($c->id) ?? collect())->take(10)->map(fn (IntegrationWebhookDelivery $d) => [
                    'id' => $d->id,
                    'event' => $d->event,
                    'status' => $d->status,
                    'attempts' => $d->attempts,
                    'response_status' => $d->response_status,
                    'error' => $d->error,
                    'is_test' => $d->is_test,
                    'created_at' => $d->created_at->toIso8601String(),
                ])->values()->all(),
                'usage' => ($usage->get($c->id) ?? collect())->map(fn ($u) => [
                    'date' => (string) $u->date,
                    'requests' => (int) $u->requests,
                    'errors' => (int) $u->errors,
                ])->values()->all(),
            ])->values()->all(),
            'scopes' => IntegrationScopes::grouped(),
            'events' => collect(IntegrationScopes::WEBHOOK_EVENTS)->map(fn (string $label, string $event) => [
                'value' => $event, 'label' => $label, 'scope' => IntegrationScopes::EVENT_SCOPES[$event],
            ])->values()->all(),
            'responsible_options' => $user->can('api_clients.manage') ? $this->clients->responsibleOptions($organization) : [],
            'default_rate_limit' => (int) config('integrations.rate_limit_per_minute', 120),
            'base_url' => url('/api/integraciones/v1'),
            'token' => $request->session()->get(self::FLASH_TOKEN),
            'webhook_secret' => $request->session()->get(self::FLASH_SECRET),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $result = $this->clients->create($this->actor($request), app(CurrentOrganization::class)->require(), $data);
        $this->flashToken($request, $result['client'], $result['token']);
        $this->toast("Sistema «{$result['client']->name}» dado de alta. Copia el token ahora.");

        return back();
    }

    public function update(Request $request, IntegrationClient $client): RedirectResponse
    {
        $this->ensureOwned($client);
        $this->clients->update($this->actor($request), $client, $this->validated($request));
        $this->toast('Cambios guardados.');

        return back();
    }

    public function rotate(Request $request, IntegrationClient $client): RedirectResponse
    {
        $this->ensureOwned($client);
        $token = $this->clients->rotate($this->actor($request), $client);
        $this->flashToken($request, $client, $token);
        $this->toast('Token rotado: el anterior ya no funciona.');

        return back();
    }

    public function revoke(Request $request, IntegrationClient $client): RedirectResponse
    {
        $this->ensureOwned($client);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], [], ['reason' => 'motivo']);
        $this->clients->revoke($this->actor($request), $client, $data['reason']);
        $this->toast("Acceso de «{$client->name}» revocado.");

        return back();
    }

    public function reactivate(Request $request, IntegrationClient $client): RedirectResponse
    {
        $this->ensureOwned($client);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']], [], ['reason' => 'motivo']);
        $token = $this->clients->reactivate($this->actor($request), $client, $data['reason']);
        $this->flashToken($request, $client, $token);
        $this->toast("«{$client->name}» reactivado con un token nuevo.");

        return back();
    }

    public function webhook(Request $request, IntegrationClient $client): RedirectResponse
    {
        $this->ensureOwned($client);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'url' => ['nullable', 'string', 'max:500'],
            'events' => ['array'],
            'events.*' => ['string'],
            'regenerate_secret' => ['boolean'],
        ], [], ['url' => 'URL', 'events' => 'eventos']);

        $secret = $this->clients->configureWebhook(
            $this->actor($request), $client, (bool) $data['enabled'], $data['url'] ?? null,
            array_values($data['events'] ?? []), (bool) ($data['regenerate_secret'] ?? false),
        );
        if ($secret !== null) {
            $request->session()->flash(self::FLASH_SECRET, ['client_id' => $client->id, 'name' => $client->name, 'secret' => $secret]);
        }
        $this->toast($secret !== null ? 'Webhook guardado. Copia el secreto de firma ahora.' : 'Webhook guardado.');

        return back();
    }

    public function test(Request $request, IntegrationClient $client): RedirectResponse
    {
        $this->ensureOwned($client);
        if ($client->webhook_url === null || ! $client->isActive()) {
            $this->toast('Configura la URL del webhook de un sistema activo.', 'warning');

            return back();
        }
        $delivery = $this->events->test($client);
        $delivery->status === IntegrationWebhookDelivery::STATUS_DELIVERED
            ? $this->toast('Prueba entregada (HTTP '.$delivery->response_status.').')
            : $this->toast('La prueba no se entregó: '.($delivery->error ?? 'sin respuesta').'.', 'warning');

        return back();
    }

    /**
     * @return array{name:string, description:?string, scopes:list<string>, responsible_user_id:int, allowed_ips:string|null, rate_limit_per_minute:?int, expires_at:?string}
     */
    private function validated(Request $request): array
    {
        /** @var array{name:string, description:?string, scopes:list<string>, responsible_user_id:int, allowed_ips:?string, rate_limit_per_minute:?int, expires_at:?string} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', 'in:'.implode(',', IntegrationScopes::all())],
            'responsible_user_id' => ['required', 'integer'],
            'allowed_ips' => ['nullable', 'string', 'max:1000'],
            'rate_limit_per_minute' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('integrations.rate_limit_max', 600)],
            'expires_at' => ['nullable', 'date_format:Y-m-d'],
        ], [], [
            'name' => 'nombre', 'scopes' => 'permisos', 'responsible_user_id' => 'responsable',
            'allowed_ips' => 'IP permitidas', 'rate_limit_per_minute' => 'límite por minuto', 'expires_at' => 'vigencia',
        ]);

        return $data;
    }

    private function flashToken(Request $request, IntegrationClient $client, string $token): void
    {
        $request->session()->flash(self::FLASH_TOKEN, ['client_id' => $client->id, 'name' => $client->name, 'token' => $token]);
    }
}
