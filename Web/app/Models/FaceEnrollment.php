<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Enrolamiento facial. `template` es la plantilla biométrica (dato sensible):
 * cifrada en reposo con APP_KEY y oculta en serialización.
 *
 * Autorregistro desde la app (`source = app`): queda `pending` hasta que RH lo
 * aprueba o rechaza. `review_photo` (cifrada) es la única imagen y sólo existe
 * mientras está en revisión.
 */
class FaceEnrollment extends Model
{
    use BelongsToOrganization;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVOKED = 'revoked';

    /** Autorregistro en revisión: NUNCA se usa para verificar. */
    public const STATUS_PENDING = 'pending';

    public const STATUS_REJECTED = 'rejected';

    public const SOURCE_WEB = 'web';

    public const SOURCE_APP = 'app';

    protected $table = 'face_enrollments';

    protected $guarded = ['id'];

    protected $hidden = ['template', 'review_photo'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'template' => 'encrypted',
            'quality' => 'array',
            'consent_at' => 'datetime',
            'revoked_at' => 'datetime',
            'template_erased_at' => 'datetime',
            'review_photo' => 'encrypted',
            'review_photo_purged_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE)->whereNotNull('template');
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
    public function identityVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'identity_verified_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * @return BelongsTo<PolicyDocument, $this>
     */
    public function consentDocument(): BelongsTo
    {
        return $this->belongsTo(PolicyDocument::class, 'consent_document_id')->withTrashed();
    }
}
