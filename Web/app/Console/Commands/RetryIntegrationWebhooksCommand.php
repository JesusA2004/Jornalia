<?php

namespace App\Console\Commands;

use App\Jobs\DeliverIntegrationWebhook;
use App\Models\IntegrationWebhookDelivery;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Reintenta los webhooks salientes pendientes cuya hora de reintento ya pasó.
 * Con la cola síncrona es el único mecanismo de reintento; con una cola real sólo
 * recoge entregas rezagadas (más de 5 minutos vencidas). No crea ni borra nada.
 */
#[Signature('integraciones:webhooks {--limit=200 : Entregas por ejecución}')]
#[Description('Reintenta los webhooks salientes pendientes de los sistemas conectados')]
final class RetryIntegrationWebhooksCommand extends Command
{
    public function handle(): int
    {
        $due = config('queue.default') === 'sync' ? now() : now()->subMinutes(5);
        $ids = IntegrationWebhookDelivery::query()->withoutGlobalScopes()
            ->where('status', IntegrationWebhookDelivery::STATUS_PENDING)
            ->where('attempts', '>', 0)
            ->where('next_attempt_at', '<=', $due)
            ->orderBy('next_attempt_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        foreach ($ids as $id) {
            DeliverIntegrationWebhook::dispatchSync((int) $id);
        }

        $this->info("Entregas reintentadas: {$ids->count()}");

        return self::SUCCESS;
    }
}
