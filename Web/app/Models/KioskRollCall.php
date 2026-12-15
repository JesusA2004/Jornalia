<?php

namespace App\Models;

use App\Support\Immutable;
use App\Support\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Constancia de un marcaje registrado por el gerente en el kiosco (lista del
 * gerente): quién registró, a quién, cuándo y el aviso de responsabilidad que
 * aceptó. Registro inmutable (append-only); la BD rechaza UPDATE/DELETE.
 *
 * @property int $id
 * @property string $uuid
 * @property int $organization_id
 * @property int $kiosk_id
 * @property int $punch_id
 * @property int $employee_id
 * @property int $manager_user_id
 * @property int|null $manager_employee_id
 * @property int|null $notice_document_id
 * @property string $notice_text
 * @property string $notice_sha256
 * @property CarbonImmutable $accepted_at
 * @property string $hash
 */
class KioskRollCall extends Model
{
    use BelongsToOrganization, Immutable;

    protected $table = 'kiosk_roll_calls';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'accepted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Punch, $this>
     */
    public function punch(): BelongsTo
    {
        return $this->belongsTo(Punch::class);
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
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_user_id');
    }

    /**
     * @return BelongsTo<Kiosk, $this>
     */
    public function kiosk(): BelongsTo
    {
        return $this->belongsTo(Kiosk::class);
    }
}
