<?php

namespace App\Models;

use App\Domain\Security\PermissionCatalog;
use App\Notifications\SetPasswordNotification;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property int|null $current_organization_id
 * @property string $name
 * @property string|null $email
 * @property string|null $username
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string $status
 * @property bool $is_super_admin
 * @property Carbon|null $last_login_at
 * @property string|null $signature_pin_hash
 * @property Carbon|null $signature_pin_set_at
 * @property int $signature_pin_failed_attempts
 * @property Carbon|null $signature_pin_locked_until
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'username', 'email', 'password', 'status', 'current_organization_id'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'signature_pin_hash'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes, TwoFactorAuthenticatable;

    use HasRoles {
        checkPermissionTo as private spatieCheckPermissionTo;
    }

    /**
     * Token de la petición actual: PersonalAccessToken (app móvil), TransientToken
     * (sesión web/SPA de Sanctum) o null si no hay token. Sanctum lo tipa como
     * PersonalAccessToken; aquí se declara el tipo real para obligar a comprobarlo
     * antes de revocar o leer el dispositivo ligado.
     */
    public function currentAccessToken(): ?HasAbilities
    {
        return $this->accessToken;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_super_admin' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
            'signature_pin_set_at' => 'datetime',
            'signature_pin_locked_until' => 'datetime',
            'signature_pin_failed_attempts' => 'integer',
            'password' => 'hashed',
        ];
    }

    /**
     * @return BelongsToMany<Organization, $this>
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'organization_user')
            ->withPivot(['status', 'access_all_branches'])
            ->withTimestamps();
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function currentOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'current_organization_id');
    }

    /**
     * Colaborador vinculado (sin scope de organización: un usuario tiene a lo
     * sumo un expediente; el scope se aplica al consultarlo dentro de la org).
     *
     * @return HasOne<Employee, $this>
     */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /**
     * @return BelongsToMany<Branch, $this>
     */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_user')->withPivot('organization_id')->withTimestamps();
    }

    /**
     * @return HasMany<Device, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /** Enlace de contraseña en español y con la marca de Mr. Clock. */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify((new SetPasswordNotification($token))->locale('es'));
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function belongsToOrganization(int $organizationId): bool
    {
        return $this->organizations()
            ->where('organizations.id', $organizationId)
            ->wherePivot('status', 'active')
            ->exists();
    }

    /**
     * Separación de funciones: el superadministrador nunca obtiene un permiso operativo,
     * ni siquiera por un rol asignado (Spatie evalúa este método en su `Gate::before`,
     * que corre antes que el de la aplicación).
     *
     * @param  string|int|Permission|\BackedEnum  $permission
     */
    public function checkPermissionTo($permission, ?string $guardName = null): bool
    {
        if ($this->is_super_admin && is_string($permission) && PermissionCatalog::isOperational($permission)) {
            return false;
        }

        return $this->spatieCheckPermissionTo($permission, $guardName);
    }
}
