<?php

namespace App\Models;

use App\Enums\ShiftKind;
use App\Enums\WorkdayStatus;
use App\Support\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkdaySummary extends Model
{
    use BelongsToOrganization;

    protected $table = 'workday_summaries';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'shift_kind' => ShiftKind::class,
            'status' => WorkdayStatus::class,
            'scheduled_start' => 'datetime',
            'scheduled_end' => 'datetime',
            'first_in' => 'datetime',
            'last_out' => 'datetime',
            'anomalies' => 'array',
            'has_rectifications' => 'boolean',
            'computed_at' => 'datetime',
        ];
    }

    /** @var array<string, string> Resultado del día cuando un permiso por hora justifica el retardo o la salida. */
    public const JUSTIFICATION_LABELS = [
        'late' => 'Retardo justificado',
        'early' => 'Salida anticipada justificada',
        'late_early' => 'Retardo y salida justificados',
    ];

    /**
     * Resultado del día para mostrar: el estado calculado o, si un permiso aprobado
     * justificó el retardo o la salida anticipada, «Retardo justificado».
     */
    public function resultLabel(): string
    {
        return self::JUSTIFICATION_LABELS[$this->justification ?? ''] ?? ($this->status?->label() ?? '');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<Employment, $this>
     */
    public function employment(): BelongsTo
    {
        return $this->belongsTo(Employment::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<Schedule, $this>
     */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }
}
