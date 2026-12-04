<?php

namespace App\Models;

use App\Domain\Incidences\IncidenceCatalog;
use App\Support\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class IncidenceType extends Model
{
    use BelongsToOrganization, SoftDeletes;

    protected $table = 'incidence_types';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requires_evidence' => 'boolean',
            'requires_folio' => 'boolean',
            'requires_approval' => 'boolean',
            'affects_payroll' => 'boolean',
            'employee_requestable' => 'boolean',
            'is_system' => 'boolean',
            'active' => 'boolean',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'max_days' => 'integer',
        ];
    }

    /**
     * Niveles de autorización de este tipo (jefe inmediato y/o RH).
     *
     * @return list<array{level:int, permission:string, label:string}>
     */
    public function approvalLevels(): array
    {
        return IncidenceCatalog::levelsFor((string) ($this->approval_route ?: 'manager_hr'));
    }

    public function isOmission(): bool
    {
        return filled($this->omission_punch_type);
    }

    /**
     * Permiso por hora (llegar tarde / salir temprano): no cubre el día completo,
     * sólo justifica el retardo o la salida anticipada dentro de la hora autorizada.
     */
    public function isTimePermission(): bool
    {
        return in_array($this->time_window, ['arrival', 'departure', 'both'], true);
    }

    public function needsArrival(): bool
    {
        return in_array($this->time_window, ['arrival', 'both'], true);
    }

    public function needsDeparture(): bool
    {
        return in_array($this->time_window, ['departure', 'both'], true);
    }

    /**
     * Grupo del selector del formulario (Incapacidad, Permiso, Falta justificada…).
     */
    public function group(): ?string
    {
        return IncidenceCatalog::definition($this->code)['group'] ?? null;
    }

    /**
     * @return HasMany<Incidence, $this>
     */
    public function incidences(): HasMany
    {
        return $this->hasMany(Incidence::class);
    }
}
