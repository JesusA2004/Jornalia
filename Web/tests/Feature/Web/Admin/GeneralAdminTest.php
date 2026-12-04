<?php

use App\Domain\Security\PermissionCatalog;
use App\Models\Role;
use App\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsWorkforce;

/*
| «Administrador general»: todos los permisos del catálogo (decisión del dueño,
| dic-2026). La separación de funciones sigue aplicando a los demás roles.
*/

uses(BuildsWorkforce::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seedLegal();

    $this->only = function ($org, array $roles): User {
        $user = $this->userIn($org, PermissionCatalog::ROLE_EMPLOYEE, true);
        app(PermissionRegistrar::class)->setPermissionsTeamId($org->id);
        $user->syncRoles($roles);
        $user->forceFill(['two_factor_secret' => encrypt('TESTSECRET'), 'two_factor_confirmed_at' => now()])->save();

        return $user->fresh();
    };
});

it('crea el administrador general con todos los permisos del catálogo', function () {
    $org = $this->organization();
    $role = Role::query()->where('organization_id', $org->id)->where('name', PermissionCatalog::ROLE_GENERAL_ADMIN)->firstOrFail();

    expect($role->permissions->pluck('name')->sort()->values()->all())
        ->toBe(collect(PermissionCatalog::all())->sort()->values()->all());

    $admin = ($this->only)($org, [PermissionCatalog::ROLE_GENERAL_ADMIN]);
    foreach (PermissionCatalog::all() as $permission) {
        expect($admin->can($permission))->toBeTrue();
    }
});

it('permite asignar el administrador general sin conflicto de separación, pero no a otros roles mixtos', function () {
    $org = $this->organization();
    $admin = ($this->only)($org, [PermissionCatalog::ROLE_GENERAL_ADMIN]);
    $other = ($this->only)($org, [PermissionCatalog::ROLE_EMPLOYEE]);

    $this->actingAs($admin)->put("/usuarios/{$other->id}", [
        'status' => 'active', 'roles' => [PermissionCatalog::ROLE_GENERAL_ADMIN], 'access_all_branches' => true,
    ])->assertSessionHasNoErrors();
    expect($other->fresh()->hasRole(PermissionCatalog::ROLE_GENERAL_ADMIN))->toBeTrue();

    // Los demás roles siguen sin poder combinar usuarios con operación.
    $this->actingAs($admin)->post('/usuarios/roles', ['name' => 'Mixto', 'permissions' => ['users.manage', 'rectifications.approve']])
        ->assertSessionHasErrors('permissions');

    expect(PermissionCatalog::segregationConflicts(['users.manage', 'incidences.approve'], [PermissionCatalog::ROLE_GENERAL_ADMIN]))->toBe([])
        ->and(PermissionCatalog::segregationConflicts(['users.manage', 'incidences.approve'], [PermissionCatalog::ROLE_HR_ADMIN]))->toBe(['incidences.approve']);
});
