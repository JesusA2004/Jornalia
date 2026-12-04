<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Grupo de colaboradores (p. ej. «Corporativo», «Sucursales»). Catálogo de
 * Mr. Lana People; se usa para filtrar, asignar horarios y reportar.
 *
 * @property string|null $external_source origen externo (p. ej. «people»)
 * @property string|null $external_id identificador en el sistema de origen
 */
class EmployeeGroup extends Model
{
    use BelongsToOrganization, SoftDeletes;

    protected $table = 'employee_groups';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'external_synced_at' => 'datetime',
        ];
    }
}
