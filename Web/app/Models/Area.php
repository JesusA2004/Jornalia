<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Área dentro de un departamento (catálogo de Mr. Lana People).
 *
 * @property string|null $external_source origen externo (p. ej. «people»)
 * @property string|null $external_id identificador en el sistema de origen
 */
class Area extends Model
{
    use BelongsToOrganization, SoftDeletes;

    protected $table = 'areas';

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

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withTrashed();
    }
}
