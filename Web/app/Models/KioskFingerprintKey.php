<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Secreto del kiosco para la huella sin conexión (uno por activación). El kiosco lo
 * importa en Web Crypto como clave NO exportable; el servidor lo conserva cifrado
 * para verificar la firma HMAC de los marcajes capturados sin internet.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $kiosk_id
 * @property string $token_hash
 * @property string $secret base64 (32 bytes)
 * @property Carbon $issued_at
 */
class KioskFingerprintKey extends Model
{
    use BelongsToOrganization;

    protected $table = 'kiosk_fingerprint_keys';

    protected $guarded = ['id'];

    /** @var list<string> */
    protected $hidden = ['secret', 'token_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'issued_at' => 'datetime',
        ];
    }
}
