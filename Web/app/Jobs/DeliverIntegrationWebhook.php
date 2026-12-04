<?php

namespace App\Jobs;

use App\Domain\Integrations\Clients\WebhookSigner;
use App\Models\IntegrationClient;
use App\Models\IntegrationWebhookDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Un intento de entrega de un webhook saliente. Nunca lanza excepciones: registra el
 * resultado y, si falla, programa el siguiente intento con espera creciente
 * (`integraciones:webhooks` reintenta las entregas vencidas cada minuto).
 */
final class DeliverIntegrationWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(): void
    {
        /** @var IntegrationWebhookDelivery|null $delivery */
        $delivery = IntegrationWebhookDelivery::query()->withoutGlobalScopes()->find($this->deliveryId);
        if ($delivery === null || $delivery->status !== IntegrationWebhookDelivery::STATUS_PENDING) {
            return;
        }
        // Un intento duplicado que llega antes de su hora no se ejecuta.
        if ($delivery->next_attempt_at !== null && $delivery->next_attempt_at->gt(now()->addSeconds(5))) {
            return;
        }
        /** @var IntegrationClient|null $client */
        $client = IntegrationClient::query()->withoutGlobalScopes()->find($delivery->integration_client_id);

        $attempts = $delivery->attempts + 1;
        $delivery->forceFill(['attempts' => $attempts, 'last_attempt_at' => now()]);

        if ($client === null || ! $client->isActive() || $client->webhook_url === null || $client->webhook_secret === null
            || (! $delivery->is_test && ! $client->webhook_enabled)) {
            $delivery->forceFill(['status' => IntegrationWebhookDelivery::STATUS_FAILED, 'next_attempt_at' => null, 'error' => 'El sistema está revocado o su webhook está desactivado.'])->save();

            return;
        }

        $body = (string) json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = now()->getTimestamp();

        try {
            $response = Http::timeout((int) config('integrations.webhooks.timeout_seconds', 10))
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->withHeaders([
                    'User-Agent' => 'MrClock-Webhooks/1.0',
                    'X-MrClock-Event' => $delivery->event,
                    'X-MrClock-Delivery' => $delivery->uuid,
                    'X-MrClock-Timestamp' => (string) $timestamp,
                    WebhookSigner::HEADER => WebhookSigner::sign((string) $client->webhook_secret, $timestamp, $body),
                ])
                ->withBody($body, 'application/json')
                ->post($client->webhook_url);

            $delivery->response_status = $response->status();
            $delivery->response_excerpt = Str::limit(trim($response->body()), 480, '…') ?: null;
            if ($response->successful()) {
                $delivery->forceFill(['status' => IntegrationWebhookDelivery::STATUS_DELIVERED, 'delivered_at' => now(), 'next_attempt_at' => null, 'error' => null])->save();

                return;
            }
            $error = 'El receptor respondió HTTP '.$response->status().'.';
        } catch (Throwable $e) {
            $error = Str::limit('Sin respuesta: '.$e->getMessage(), 250, '');
        }

        $this->scheduleRetry($delivery, $error);
    }

    private function scheduleRetry(IntegrationWebhookDelivery $delivery, string $error): void
    {
        /** @var list<int> $backoff */
        $backoff = (array) config('integrations.webhooks.backoff', [30, 120, 600, 1800, 7200]);
        $index = $delivery->attempts - 1;

        if ($delivery->is_test || ! isset($backoff[$index])) {
            $delivery->forceFill(['status' => IntegrationWebhookDelivery::STATUS_FAILED, 'next_attempt_at' => null, 'error' => $error])->save();

            return;
        }

        $next = now()->addSeconds((int) $backoff[$index]);
        $delivery->forceFill(['next_attempt_at' => $next, 'error' => $error])->save();

        if (config('queue.default') !== 'sync') {
            self::dispatch($delivery->id)->delay($next);
        }
    }
}
