<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Sistema externo de Mr. Lana conectado a la API de integración.
 *
 * El token sólo existe en claro al crearlo o rotarlo; en BD queda su SHA-256 y un
 * prefijo visible. Lo que el token puede hacer es la intersección de sus scopes con
 * los permisos y el alcance del usuario responsable. Sin borrado físico: se revoca.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $uuid
 * @property string $name
 * @property string|null $description
 * @property list<string> $scopes
 * @property string $status active | revoked
 * @property string $token_prefix
 * @property string $token_hash
 * @property Carbon|null $token_rotated_at
 * @property list<string>|null $allowed_ips
 * @property int|null $rate_limit_per_minute
 * @property Carbon|null $expires_at
 * @property Carbon|null $last_used_at
 * @property string|null $last_used_ip
 * @property int $request_count
 * @property int $responsible_user_id
 * @property int|null $created_by
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 * @property string|null $revoke_reason
 * @property bool $webhook_enabled
 * @property string|null $webhook_url
 * @property string|null $webhook_secret
 * @property list<string>|null $webhook_events
 * @property Carbon $created_at
 */
class IntegrationClient extends Model
{
    use BelongsToOrganization, SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVOKED = 'revoked';

    protected $table = 'integration_clients';

    protected $guarded = ['id'];

    /** @var list<string> */
    protected $hidden = ['token_hash', 'webhook_secret'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'allowed_ips' => 'array',
            'webhook_events' => 'array',
            'webhook_enabled' => 'boolean',
            'webhook_secret' => 'encrypted',
            'token_rotated_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'request_count' => 'integer',
            'rate_limit_per_minute' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    /**
     * @return HasMany<IntegrationWebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(IntegrationWebhookDelivery::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    public function rateLimit(): int
    {
        return max(1, (int) ($this->rate_limit_per_minute ?: config('integrations.rate_limit_per_minute', 120)));
    }

    public function listensTo(string $event): bool
    {
        return $this->webhook_enabled && $this->webhook_url !== null && in_array($event, $this->webhook_events ?? [], true);
    }
}
