<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Registro de huella de un dedo. `templates` (dato sensible, LFPDPPP) es la lista de
 * plantillas de minucias de las capturas del enrolamiento: cifrada con APP_KEY y oculta
 * en serialización. Nunca se guardan imágenes de huella.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $employee_id
 * @property int|null $branch_id
 * @property int|null $kiosk_id
 * @property int $finger
 * @property list<string>|null $templates
 * @property string $template_format
 * @property int $capture_count
 * @property array<string, mixed>|null $quality
 * @property Carbon $consent_at
 * @property int|null $consent_document_id
 * @property string|null $consent_document_sha256
 * @property int $authorized_by
 * @property string $status
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 * @property string|null $revocation_reason
 * @property Carbon|null $template_erased_at
 * @property Carbon $updated_at
 */
class FingerprintEnrollment extends Model
{
    use BelongsToOrganization;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVOKED = 'revoked';

    /** Nombres de dedo por posición ISO/IEC 19794-2. */
    public const FINGERS = [
        1 => 'Pulgar derecho', 2 => 'Índice derecho', 3 => 'Medio derecho', 4 => 'Anular derecho', 5 => 'Meñique derecho',
        6 => 'Pulgar izquierdo', 7 => 'Índice izquierdo', 8 => 'Medio izquierdo', 9 => 'Anular izquierdo', 10 => 'Meñique izquierdo',
    ];

    protected $table = 'fingerprint_enrollments';

    protected $guarded = ['id'];

    /** @var list<string> */
    protected $hidden = ['templates'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'templates' => 'encrypted:array',
            'quality' => 'array',
            'finger' => 'integer',
            'capture_count' => 'integer',
            'consent_at' => 'datetime',
            'revoked_at' => 'datetime',
            'template_erased_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE)->whereNotNull('templates');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->template_erased_at === null;
    }

    public function fingerLabel(): string
    {
        return self::FINGERS[$this->finger] ?? 'Dedo';
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    /**
     * @return BelongsTo<PolicyDocument, $this>
     */
    public function consentDocument(): BelongsTo
    {
        return $this->belongsTo(PolicyDocument::class, 'consent_document_id')->withTrashed();
    }
}
