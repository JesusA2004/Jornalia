<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Conexión de la organización con su API de personal (contrato de People).
 * El token va cifrado (`encrypted`) y oculto en la serialización.
 *
 * @property string $base_url
 * @property string|null $token
 * @property bool $is_active
 */
class PersonnelApiConnection extends Model
{
    use BelongsToOrganization;

    protected $table = 'personnel_api_connections';

    protected $guarded = ['id'];

    protected $hidden = ['token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'is_active' => 'boolean',
            'last_tested_at' => 'datetime',
            'last_test_ok' => 'boolean',
            'last_test_count' => 'integer',
            'last_test_fields' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
