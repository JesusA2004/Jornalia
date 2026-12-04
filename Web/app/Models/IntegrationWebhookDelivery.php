<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Entrega de un webhook saliente (historial; no se borra).
 *
 * @property int $id
 * @property int $organization_id
 * @property int $integration_client_id
 * @property string $uuid
 * @property string $event
 * @property array<string, mixed> $payload
 * @property bool $is_test
 * @property string $status pending | delivered | failed
 * @property int $attempts
 * @property int|null $response_status
 * @property string|null $response_excerpt
 * @property string|null $error
 * @property Carbon|null $last_attempt_at
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $delivered_at
 * @property Carbon $created_at
 */
class IntegrationWebhookDelivery extends Model
{
    use BelongsToOrganization;

    public const STATUS_PENDING = 'pending';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    protected $table = 'integration_webhook_deliveries';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'is_test' => 'boolean',
            'attempts' => 'integer',
            'response_status' => 'integer',
            'last_attempt_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<IntegrationClient, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(IntegrationClient::class, 'integration_client_id');
    }
}
