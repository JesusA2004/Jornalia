<?php

namespace App\Domain\Integrations\Clients;

use App\Events\PunchRecorded;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\Holiday;
use App\Models\Incidence;
use App\Models\IntegrationClient;
use App\Models\RectificationRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * API de integración (sistemas conectados): webhooks salientes enganchados a eventos
 * existentes. No altera la lógica de dominio: sólo observa y avisa.
 */
final class IntegrationClientsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Una instancia por petición o job: memoriza suscriptores y evita avisos duplicados.
        $this->app->scoped(IntegrationEvents::class);
    }

    public function boot(): void
    {
        Event::listen(PunchRecorded::class, [IntegrationWebhookObserver::class, 'punchRecorded']);

        foreach ([Incidence::class, Employee::class, EmploymentAssignment::class, RectificationRequest::class, Holiday::class] as $model) {
            $model::saved([IntegrationWebhookObserver::class, 'saved']);
        }
        Employee::deleted(fn (Employee $e) => app(IntegrationWebhookObserver::class)->deleted($e));
        Employee::restored(fn (Employee $e) => app(IntegrationWebhookObserver::class)->restored($e));
        Holiday::deleted(fn (Holiday $h) => app(IntegrationWebhookObserver::class)->deleted($h));
        Holiday::restored(fn (Holiday $h) => app(IntegrationWebhookObserver::class)->restored($h));

        IntegrationClient::saved(fn () => app(IntegrationEvents::class)->flush());
    }
}
