<?php

namespace App\Domain\Integrations\Clients;

use App\Domain\Security\AccessScope;
use App\Jobs\DeliverIntegrationWebhook;
use App\Models\IntegrationClient;
use App\Models\IntegrationWebhookDelivery;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Str;
use Throwable;

/**
 * Webhooks salientes: registra una entrega por cada sistema conectado suscrito al
 * evento y la envía en cola. Nunca interrumpe la operación que originó el evento:
 * cualquier falla aquí se reporta y se ignora.
 *
 * El aviso sólo lleva identificadores y datos mínimos (sin CURP, RFC, NSS ni
 * ubicación); el sistema receptor consulta el detalle con su token y sus scopes.
 */
final class IntegrationEvents
{
    /** @var array<int, bool> organizaciones con al menos un webhook activo (por petición) */
    private array $subscribed = [];

    /** @var array<string, true> avisos ya enviados en esta petición (evita duplicados) */
    private array $sent = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public static function dispatch(string $event, int $organizationId, array $data, ?int $employeeId = null): void
    {
        try {
            app(self::class)->send($event, $organizationId, $data, $employeeId);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function __construct(
        private readonly CurrentOrganization $current,
        private readonly AccessScope $scope,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return list<IntegrationWebhookDelivery>
     */
    public function send(string $event, int $organizationId, array $data, ?int $employeeId = null): array
    {
        if (! isset(IntegrationScopes::WEBHOOK_EVENTS[$event]) || ! $this->hasSubscribers($organizationId)) {
            return [];
        }
        $key = $event.'|'.($employeeId ?? '').'|'.($data['id'] ?? $data['uuid'] ?? $data['employee_number'] ?? md5((string) json_encode($data)));
        if (isset($this->sent[$key])) {
            return [];
        }
        $this->sent[$key] = true;

        $clients = IntegrationClient::query()->withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('status', IntegrationClient::STATUS_ACTIVE)
            ->where('webhook_enabled', true)
            ->whereNotNull('webhook_url')
            ->whereNull('deleted_at')
            ->whereJsonContains('webhook_events', $event)
            ->get()
            ->filter(fn (IntegrationClient $c) => ! $c->isExpired() && $c->hasScope(IntegrationScopes::EVENT_SCOPES[$event]));
        if ($clients->isEmpty()) {
            return [];
        }

        $deliveries = [];
        foreach ($clients as $client) {
            if ($employeeId !== null && ! $this->responsibleSees($client, $employeeId)) {
                continue;
            }
            $deliveries[] = $this->queue($client, $event, $data);
        }

        return $deliveries;
    }

    /**
     * Olvida lo memorizado (al cambiar la configuración de un cliente).
     */
    public function flush(): void
    {
        $this->subscribed = [];
    }

    private function hasSubscribers(int $organizationId): bool
    {
        return $this->subscribed[$organizationId] ??= IntegrationClient::query()->withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('status', IntegrationClient::STATUS_ACTIVE)
            ->where('webhook_enabled', true)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * Entrega de prueba («Enviar prueba»): se envía de inmediato y devuelve el resultado.
     */
    public function test(IntegrationClient $client): IntegrationWebhookDelivery
    {
        $delivery = $this->record($client, 'test.ping', ['message' => 'Prueba de conexión desde Mr. Clock.'], true);
        DeliverIntegrationWebhook::dispatchSync($delivery->id);

        return $delivery->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function queue(IntegrationClient $client, string $event, array $data): IntegrationWebhookDelivery
    {
        $delivery = $this->record($client, $event, $data, false);

        // Con la cola síncrona el envío espera a que termine la respuesta, para no
        // retrasar el marcaje ni la operación que originó el evento.
        if (config('queue.default') === 'sync') {
            DeliverIntegrationWebhook::dispatch($delivery->id)->afterResponse();
        } else {
            DeliverIntegrationWebhook::dispatch($delivery->id)->afterCommit();
        }

        return $delivery;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function record(IntegrationClient $client, string $event, array $data, bool $test): IntegrationWebhookDelivery
    {
        $uuid = (string) Str::uuid();

        return IntegrationWebhookDelivery::query()->withoutGlobalScopes()->create([
            'organization_id' => $client->organization_id,
            'integration_client_id' => $client->id,
            'uuid' => $uuid,
            'event' => $event,
            'payload' => [
                'id' => $uuid,
                'event' => $event,
                'occurred_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'test' => $test,
                'data' => $data,
            ],
            'is_test' => $test,
            'status' => IntegrationWebhookDelivery::STATUS_PENDING,
            'next_attempt_at' => now(),
        ]);
    }

    /**
     * El aviso de un colaborador sólo se envía si el responsable del cliente lo ve.
     */
    private function responsibleSees(IntegrationClient $client, int $employeeId): bool
    {
        $user = User::query()->find($client->responsible_user_id);
        $organization = Organization::query()->find($client->organization_id);
        if ($user === null || $organization === null || ! $user->isActive()) {
            return false;
        }

        return $this->current->runAs($organization, fn () => $this->scope->canAccessEmployee($user, $employeeId));
    }
}
