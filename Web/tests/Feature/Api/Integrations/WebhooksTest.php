<?php

use App\Domain\Integrations\Clients\IntegrationClientService;
use App\Domain\Integrations\Clients\IntegrationEvents;
use App\Domain\Integrations\Clients\WebhookSigner;
use App\Enums\PunchType;
use App\Models\IntegrationWebhookDelivery;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Api\Concerns\IntegrationApi;

uses(IntegrationApi::class);

beforeEach(function () {
    $this->setUpIntegration();
    $this->emp = $this->employee($this->org, schedule: $this->schedule());
    ['client' => $this->client] = $this->integrationClient(['punches:read', 'employees:read']);
    $this->secret = app(IntegrationClientService::class)->configureWebhook($this->hr, $this->client, true, 'https://hooks.mrlana.test/mrclock', ['punch.recorded', 'employee.updated']);
});

it('firma con HMAC-SHA256 y entrega el aviso de marcaje', function () {
    Http::fake(['hooks.mrlana.test/*' => Http::response(['ok' => true], 200)]);

    $punch = $this->punchAt($this->emp, PunchType::ClockIn, '2026-11-17 15:00:00');
    app()->terminate();

    $delivery = IntegrationWebhookDelivery::query()->where('event', 'punch.recorded')->firstOrFail();
    expect($delivery->status)->toBe(IntegrationWebhookDelivery::STATUS_DELIVERED)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->payload['data']['uuid'])->toBe($punch->uuid)
        ->and($delivery->payload['data'])->not->toHaveKey('latitude');

    Http::assertSent(function (HttpRequest $request) use ($punch) {
        $signature = $request->header(WebhookSigner::HEADER)[0] ?? '';

        return $request->url() === 'https://hooks.mrlana.test/mrclock'
            && $request->header('X-MrClock-Event')[0] === 'punch.recorded'
            && WebhookSigner::verify($this->secret, $signature, $request->body())
            && ! WebhookSigner::verify('otro-secreto', $signature, $request->body())
            && str_contains($request->body(), $punch->uuid);
    });
});

it('programa reintentos con espera creciente cuando el receptor falla', function () {
    Http::fake(['hooks.mrlana.test/*' => Http::sequence()->push('caído', 503)->push('', 204)]);

    $this->punchAt($this->emp, PunchType::ClockIn, '2026-11-17 15:00:00');
    app()->terminate();

    $delivery = IntegrationWebhookDelivery::query()->where('event', 'punch.recorded')->firstOrFail();
    expect($delivery->status)->toBe(IntegrationWebhookDelivery::STATUS_PENDING)
        ->and($delivery->response_status)->toBe(503)
        ->and($delivery->next_attempt_at->isFuture())->toBeTrue();

    $this->travel(5)->minutes();
    $this->artisan('integraciones:webhooks')->assertSuccessful();

    expect($delivery->fresh()->status)->toBe(IntegrationWebhookDelivery::STATUS_DELIVERED)
        ->and($delivery->fresh()->attempts)->toBe(2);
});

it('envía la prueba de conexión y no avisa a sistemas revocados', function () {
    Http::fake(['hooks.mrlana.test/*' => Http::response('', 200)]);

    $test = app(IntegrationEvents::class)->test($this->client->fresh());
    expect($test->status)->toBe(IntegrationWebhookDelivery::STATUS_DELIVERED)->and($test->is_test)->toBeTrue();

    app(IntegrationClientService::class)->revoke($this->hr, $this->client->fresh(), 'Ya no se usa');
    $this->punchAt($this->emp, PunchType::ClockIn, '2026-11-17 15:00:00');
    app()->terminate();

    expect(IntegrationWebhookDelivery::query()->where('event', 'punch.recorded')->count())->toBe(0);
});

it('valida URL https y que los eventos correspondan a los scopes', function () {
    $service = app(IntegrationClientService::class);

    expect(fn () => $service->configureWebhook($this->hr, $this->client, true, 'http://hooks.mrlana.test', ['punch.recorded']))->toThrow(ValidationException::class)
        ->and(fn () => $service->configureWebhook($this->hr, $this->client, true, 'https://hooks.mrlana.test', ['incidence.approved']))->toThrow(ValidationException::class)
        ->and(fn () => $service->configureWebhook($this->hr, $this->client, true, 'https://127.0.0.1/x', ['punch.recorded']))->toThrow(ValidationException::class);
});
