<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Lista semanal de asistencia emitida para firma (ficha 06): folio, sello de
 * integridad y, cuando se recibe, el escaneo de la lista firmada.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $employee_id
 * @property CarbonImmutable|Carbon $week_start
 * @property string $folio
 * @property string $seal
 * @property string $status
 * @property int $generations
 * @property ?string $signed_seal
 * @property ?int $signed_attachment_id
 */
class AttendanceSheet extends Model
{
    use BelongsToOrganization, SoftDeletes;

    public const PENDING = 'pending';

    public const SIGNED = 'signed';

    protected $table = 'attendance_sheets';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'week_start' => 'date',
            'generated_at' => 'datetime',
            'signed_received_at' => 'datetime',
            'generations' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Attachment, $this>
     */
    public function signedAttachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'signed_attachment_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
