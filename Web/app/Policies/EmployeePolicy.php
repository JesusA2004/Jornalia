<?php

namespace App\Policies;

use App\Domain\Security\AccessScope;
use App\Domain\Security\PermissionCatalog;
use App\Models\Employee;
use App\Models\User;
use App\Policies\Concerns\ChecksOrganization;
use Illuminate\Support\Facades\DB;

class EmployeePolicy
{
    use ChecksOrganization;

    public function __construct(private readonly AccessScope $scope) {}

    public function viewAny(User $user): bool
    {
        return $user->can('employees.view');
    }

    public function view(User $user, Employee $employee): bool
    {
        return $this->sameOrganization($employee)
            && $user->can('employees.view')
            && $this->scope->canAccessEmployee($user, $employee);
    }

    public function create(User $user): bool
    {
        return $user->can('employees.create');
    }

    public function update(User $user, Employee $employee): bool
    {
        return $this->view($user, $employee) && $user->can('employees.update');
    }

    public function terminate(User $user, Employee $employee): bool
    {
        return $this->view($user, $employee) && $user->can('employees.terminate');
    }

    public function rehire(User $user, Employee $employee): bool
    {
        return $this->view($user, $employee) && $user->can('employees.create');
    }

    public function move(User $user, Employee $employee): bool
    {
        return $this->view($user, $employee) && ($user->can('employees.update') || $user->can('schedules.assign'));
    }

    public function viewSensitive(User $user, Employee $employee): bool
    {
        return $this->view($user, $employee) && $user->can('employees.view_sensitive');
    }

    public function manageAccount(User $user, Employee $employee): bool
    {
        // Crear la cuenta del colaborador (rol «Colaborador», sin permisos) no es administrar
        // usuarios: basta con poder editar expedientes. Otros roles sólo los otorga `users.roles`.
        if (! $this->view($user, $employee) || ! $user->can('employees.update')) {
            return false;
        }

        // Restablecer o desvincular la cuenta de alguien con más que «Colaborador» (en
        // cualquier organización) sí es administrar usuarios: evita tomar cuentas privilegiadas.
        return $employee->user_id === null
            || $user->can('users.manage')
            || ! self::isPrivilegedAccount((int) $employee->user_id);
    }

    /**
     * ¿La cuenta es superadministrador, tiene permisos directos o algún rol distinto de «Colaborador»?
     */
    public static function isPrivilegedAccount(int $userId): bool
    {
        $morph = (new User)->getMorphClass();

        return User::query()->whereKey($userId)->where('is_super_admin', true)->exists()
            || DB::table('model_has_permissions')->where('model_type', $morph)->where('model_id', $userId)->exists()
            || DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_type', $morph)->where('model_has_roles.model_id', $userId)
                ->where('roles.name', '!=', PermissionCatalog::ROLE_EMPLOYEE)
                ->exists();
    }

    public function manageSchedule(User $user, Employee $employee): bool
    {
        return $this->view($user, $employee) && $user->can('schedules.assign');
    }

    public function import(User $user): bool
    {
        return $user->can('employees.import');
    }

    /**
     * «Edición en grupo»: cambiar horario, sucursal, departamento o grupo de varios
     * colaboradores en una acción. El alcance por colaborador lo impone AccessScope.
     */
    public function bulkUpdate(User $user): bool
    {
        return $user->can('employees.bulk_update');
    }
}
