<?php

use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\LegalEntity;
use App\Models\Position;
use App\Models\WorkCenter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\BuildsWorkforce;

uses(BuildsWorkforce::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seedLegal();
});

function hirePayload(Branch $branch, array $overrides = []): array
{
    return array_merge([
        'employee_number' => 'A0001',
        'first_name' => 'Lucía',
        'last_name' => 'Hernández',
        'second_last_name' => 'Ruiz',
        'email' => 'lucia@example.com',
        'starts_on' => '2026-11-01',
        'contract_type' => 'indefinite',
        'work_modality' => 'onsite',
        'branch_id' => $branch->id,
    ], $overrides);
}

it('niega el listado de colaboradores sin permiso', function () {
    $org = $this->organization();
    $user = $this->userIn($org, 'Colaborador');

    $this->actingAs($user)->get('/colaboradores')->assertForbidden();
    $this->actingAs($user)->get('/colaboradores/nuevo')->assertForbidden();
});

it('lista colaboradores con permiso', function () {
    $org = $this->organization();
    $admin = $this->userIn($org, 'Recursos Humanos', allBranches: true);
    $this->employee($org);

    $this->actingAs($admin)->get('/colaboradores?search=Ana')->assertOk();
});

it('aísla expedientes entre organizaciones', function () {
    $orgB = $this->organization('Empresa B');
    $foreign = $this->employee($orgB);

    $orgA = $this->organization('Empresa A');
    $admin = $this->userIn($orgA, 'Administrador de empresa', allBranches: true);

    $this->actingAs($admin)->get("/colaboradores/{$foreign->id}")->assertNotFound();
    $this->actingAs($admin)->put("/colaboradores/{$foreign->id}", ['employee_number' => 'X', 'first_name' => 'X', 'last_name' => 'Y'])->assertNotFound();
    $this->actingAs($admin)->post("/colaboradores/{$foreign->id}/baja", ['ends_on' => '2026-11-20', 'reason' => 'Prueba'])->assertNotFound();

    $this->actingInOrganization($orgB);
    expect(Employee::query()->find($foreign->id)->status->value)->toBe('active');
});

it('restringe el expediente al alcance por sucursal', function () {
    $org = $this->organization();
    $other = Branch::query()->create(['code' => 'NORTE', 'name' => 'Norte']);
    $employee = $this->employee($org, branch: $other);
    $manager = $this->userIn($org, 'Gerente de sucursal');

    $this->actingAs($manager)->get("/colaboradores/{$employee->id}")->assertForbidden();
});

it('da de alta un colaborador con relación laboral y asignación', function () {
    $org = $this->organization();
    $admin = $this->userIn($org, 'Recursos Humanos', allBranches: true);
    $branch = Branch::query()->create(['code' => 'CENTRO', 'name' => 'Centro']);

    $this->actingAs($admin)->post('/colaboradores', hirePayload($branch))->assertRedirect();

    $employee = Employee::query()->where('employee_number', 'A0001')->firstOrFail();
    expect($employee->employments()->count())->toBe(1)
        ->and($employee->assignmentOn('2026-11-05')?->branch_id)->toBe($branch->id);
});

it('da de alta sólo con nombre, apellido y sucursal; el servidor completa lo demás', function () {
    $org = $this->organization();
    $admin = $this->userIn($org, 'Recursos Humanos', allBranches: true);
    $center = WorkCenter::query()->create(['code' => 'WC-CENTRO', 'name' => 'Centro', 'timezone' => 'America/Mexico_City']);
    $branch = Branch::query()->create(['code' => 'CENTRO', 'name' => 'Centro', 'work_center_id' => $center->id]);
    Employee::query()->create(['employee_number' => '00041', 'first_name' => 'Ya', 'last_name' => 'Existe', 'status' => 'active']);

    $this->actingAs($admin)->post('/colaboradores', [
        'first_name' => 'Lucía',
        'last_name' => 'Hernández',
        'branch_id' => $branch->id,
    ])->assertSessionHasNoErrors()->assertRedirect();

    $employee = Employee::query()->where('first_name', 'Lucía')->firstOrFail();
    $employment = $employee->employments()->firstOrFail();
    $assignment = $employment->assignments()->firstOrFail();

    expect($employee->employee_number)->toBe('00042')
        ->and($employment->contract_type->value)->toBe('indefinite')
        ->and($employment->work_modality->value)->toBe('onsite')
        ->and($employment->starts_on->toDateString())->toBe(CarbonImmutable::now($org->timezone ?? config('app.timezone'))->toDateString())
        ->and($assignment->branch_id)->toBe($branch->id)
        ->and($assignment->work_center_id)->toBe($center->id);
});

it('un solo campo «Departamento» guarda departamento y subdepartamento', function () {
    $org = $this->organization();
    $admin = $this->userIn($org, 'Recursos Humanos', allBranches: true);
    $branch = Branch::query()->create(['code' => 'CENTRO', 'name' => 'Centro']);
    $ventas = Department::query()->create(['code' => 'VENTAS', 'name' => 'Ventas']);
    $mostrador = Department::query()->create(['code' => 'MOSTRADOR', 'name' => 'Mostrador', 'parent_id' => $ventas->id]);
    $legal = LegalEntity::query()->create(['legal_name' => 'Empresa SA de CV', 'rfc' => 'EMP010101AAA', 'active' => true]);

    $this->actingAs($admin)->post('/colaboradores', hirePayload($branch, ['department_id' => $mostrador->id]))
        ->assertSessionHasNoErrors();

    $employment = Employee::query()->where('employee_number', 'A0001')->firstOrFail()->employments()->firstOrFail();
    $assignment = $employment->assignments()->firstOrFail();
    expect($assignment->department_id)->toBe($ventas->id)
        ->and($assignment->subdepartment_id)->toBe($mostrador->id)
        ->and($employment->legal_entity_id)->toBe($legal->id);
});

it('rechaza número de empleado duplicado y protege identificadores oficiales', function () {
    $org = $this->organization();
    $branch = Branch::query()->create(['code' => 'CENTRO', 'name' => 'Centro']);
    $rh = $this->userIn($org, 'Gerente de sucursal', allBranches: true);
    $rh->givePermissionTo('employees.create');

    $this->actingAs($rh)->post('/colaboradores', hirePayload($branch, ['curp' => 'HERL900101MDFRZC09']))
        ->assertSessionHasErrors('curp');

    $this->actingAs($rh)->post('/colaboradores', hirePayload($branch))->assertSessionHasNoErrors();
    $this->actingAs($rh)->post('/colaboradores', hirePayload($branch, ['first_name' => 'Otra']))->assertSessionHasErrors('employee_number');
});

it('sólo revela CURP/RFC/NSS con permiso y queda auditado', function () {
    $org = $this->organization();
    $employee = $this->employee($org);
    $employee->forceFill(['curp' => 'HERL900101MDFRZC09'])->save();

    $viewer = $this->userIn($org, 'Gerente de sucursal', allBranches: true);
    $this->actingAs($viewer)->postJson("/colaboradores/{$employee->id}/identificadores")->assertForbidden();

    $rh = $this->userIn($org, 'Recursos Humanos', allBranches: true);
    $this->actingAs($rh)->postJson("/colaboradores/{$employee->id}/identificadores")
        ->assertOk()->assertJson(['curp' => 'HERL900101MDFRZC09']);

    $this->assertDatabaseHas('audit_logs', ['action' => 'employee.identifiers_viewed', 'subject_id' => $employee->id]);
});

it('baja y reingreso conservan el historial laboral', function () {
    $org = $this->organization();
    $admin = $this->userIn($org, 'Recursos Humanos', allBranches: true);
    $employee = $this->employee($org, hiredOn: '2024-01-15');
    $branchId = $employee->assignmentOn('2024-02-01')->branch_id;

    $this->actingAs($admin)->post("/colaboradores/{$employee->id}/baja", ['ends_on' => '2026-11-10', 'reason' => 'Renuncia voluntaria'])
        ->assertSessionHasNoErrors();

    $employee->refresh();
    expect($employee->status->value)->toBe('terminated');
    $first = $employee->employments()->firstOrFail();
    expect($first->ends_on->toDateString())->toBe('2026-11-10')
        ->and($first->assignments()->first()->effective_to->toDateString())->toBe('2026-11-10');

    // Reingreso antes de la baja: rechazado.
    $this->actingAs($admin)->post("/colaboradores/{$employee->id}/reingreso", [
        'starts_on' => '2026-11-05', 'contract_type' => 'indefinite', 'work_modality' => 'onsite', 'branch_id' => $branchId,
    ])->assertSessionHasErrors('starts_on');

    $this->actingAs($admin)->post("/colaboradores/{$employee->id}/reingreso", [
        'starts_on' => '2026-11-16', 'contract_type' => 'fixed_term', 'work_modality' => 'hybrid', 'branch_id' => $branchId,
    ])->assertSessionHasNoErrors();

    $employee->refresh();
    expect($employee->employments()->count())->toBe(2)
        ->and($employee->status->value)->toBe('active')
        ->and($employee->employmentOn('2025-06-01')?->id)->toBe($first->id)
        ->and($employee->employmentOn('2026-11-12'))->toBeNull()
        ->and($employee->employmentOn('2026-11-17')?->contract_type->value)->toBe('fixed_term');

    // La primera relación quedó intacta.
    expect($first->fresh()->starts_on->toDateString())->toBe('2024-01-15');
});

it('un movimiento cierra la asignación vigente sin alterar vigencias pasadas', function () {
    $org = $this->organization();
    $admin = $this->userIn($org, 'Recursos Humanos', allBranches: true);
    $employee = $this->employee($org, hiredOn: '2024-01-15');
    $original = $employee->assignmentOn('2025-01-01');
    $position = Position::query()->create(['code' => 'CAJ', 'name' => 'Cajero']);
    $today = CarbonImmutable::today();

    // Retroactivo: rechazado.
    $this->actingAs($admin)->post("/colaboradores/{$employee->id}/movimientos", [
        'effective_from' => $today->subDay()->toDateString(), 'reason' => 'Ascenso', 'fields' => ['position_id'], 'position_id' => $position->id,
    ])->assertSessionHasErrors('effective_from');

    $this->actingAs($admin)->post("/colaboradores/{$employee->id}/movimientos", [
        'effective_from' => $today->addDays(3)->toDateString(), 'reason' => 'Ascenso', 'fields' => ['position_id'], 'position_id' => $position->id,
    ])->assertSessionHasNoErrors();

    $original->refresh();
    expect($original->effective_from->toDateString())->toBe('2024-01-15')
        ->and($original->effective_to->toDateString())->toBe($today->addDays(2)->toDateString())
        ->and($original->position_id)->toBeNull();

    $new = EmploymentAssignment::query()->where('employment_id', $original->employment_id)->whereKeyNot($original->id)->firstOrFail();
    expect($new->position_id)->toBe($position->id)
        ->and($new->branch_id)->toBe($original->branch_id)
        ->and($new->effective_from->toDateString())->toBe($today->addDays(3)->toDateString())
        ->and($employee->fresh()->assignmentOn('2025-06-01')->id)->toBe($original->id);

    $this->assertDatabaseHas('audit_logs', ['action' => 'employee.moved', 'subject_id' => $employee->id]);
});

it('crea la cuenta del colaborador con contraseña temporal aleatoria mostrada una vez', function () {
    $org = $this->organization();
    $admin = $this->userIn($org, 'Administrador de empresa', allBranches: true);
    $branch = Branch::query()->create(['code' => 'CENTRO', 'name' => 'Centro']);
    $this->actingAs($admin)->post('/colaboradores', hirePayload($branch));
    $employee = Employee::query()->where('employee_number', 'A0001')->firstOrFail();

    $response = $this->actingAs($admin)->post("/colaboradores/{$employee->id}/cuenta", ['email' => 'lucia.cuenta@example.com', 'mode' => 'password']);
    $response->assertSessionHas('temporary_password');
    $password = session('temporary_password');

    expect(strlen($password))->toBe(16)
        ->and($employee->fresh()->user_id)->not->toBeNull()
        ->and(Hash::check($password, $employee->fresh()->user->password))->toBeTrue();
    $this->assertDatabaseMissing('audit_logs', ['context' => json_encode(['temporary_password' => $password])]);
});

it('crea la cuenta sin correo con usuario «Nombre Apellido» y entra con él en web y app', function () {
    $org = $this->organization();
    $admin = $this->userIn($org, 'Administrador de empresa', allBranches: true);
    $branch = Branch::query()->create(['code' => 'CENTRO', 'name' => 'Centro']);
    $this->actingAs($admin)->post('/colaboradores', hirePayload($branch, ['first_name' => 'lucía maría', 'email' => null]));
    $employee = Employee::query()->where('employee_number', 'A0001')->firstOrFail();

    $this->actingAs($admin)->post("/colaboradores/{$employee->id}/cuenta", ['no_email' => true, 'mode' => 'reset'])
        ->assertSessionHasNoErrors()->assertSessionHas('temporary_password');
    $password = session('temporary_password');
    $user = $employee->fresh()->user;

    expect($user->email)->toBeNull()->and($user->username)->toBe('Lucía Hernández');

    // Homónimo: agrega la inicial del segundo apellido.
    $this->actingAs($admin)->post('/colaboradores', hirePayload($branch, ['employee_number' => 'A0002', 'first_name' => 'Lucía', 'second_last_name' => 'Soto', 'email' => null]));
    $twin = Employee::query()->where('employee_number', 'A0002')->firstOrFail();
    $this->actingAs($admin)->post("/colaboradores/{$twin->id}/cuenta", ['no_email' => true, 'mode' => 'password'])->assertSessionHasNoErrors();
    expect($twin->fresh()->user->username)->toBe('Lucía Hernández S');

    // Web: sin distinguir mayúsculas, acentos ni espacios de más.
    auth()->logout();
    $this->post('/login', ['email' => '  lucia   hernandez ', 'password' => $password])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($user);
    auth()->logout();
    $this->post('/login', ['email' => 'Lucía Hernández', 'password' => 'otra'])->assertSessionHasErrors('email');

    // Sin correo, «restablecer» genera una contraseña temporal nueva.
    $this->actingAs($admin)->post("/colaboradores/{$employee->id}/cuenta/restablecer")->assertSessionHas('temporary_password');
    expect(Hash::check(session('temporary_password'), $user->fresh()->password))->toBeTrue();
});

it('RH crea la cuenta del colaborador sin administrar usuarios y sólo con rol Colaborador', function () {
    $org = $this->organization();
    $hr = $this->userIn($org, 'Recursos Humanos', allBranches: true);
    expect($hr->can('users.manage'))->toBeFalse();
    $employee = $this->employee($org);
    $employee->forceFill(['user_id' => null])->save();

    $this->actingAs($hr)->post("/colaboradores/{$employee->id}/cuenta", ['no_email' => true, 'mode' => 'password'])
        ->assertSessionHasNoErrors()->assertSessionHas('temporary_password');
    expect($employee->fresh()->user?->getRoleNames()->all())->toBe(['Colaborador']);
});

it('el expediente muestra el usuario de acceso de la cuenta vinculada', function () {
    $org = $this->organization();
    $admin = $this->userIn($org, 'Administrador de empresa', allBranches: true);
    $employee = $this->employee($org);
    $employee->user->forceFill(['username' => 'Ana Prueba'])->save();

    $this->actingAs($admin)->get("/colaboradores/{$employee->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('account.username', 'Ana Prueba'));
});

it('sin administrar usuarios no se restablece ni desvincula una cuenta con más que el rol Colaborador', function () {
    $org = $this->organization();
    $hr = $this->userIn($org, 'Recursos Humanos', allBranches: true);
    $other = $this->organization('Otra empresa');
    $privileged = $this->userIn($other, 'Recursos Humanos', allBranches: true);
    $privileged->organizations()->attach($org->id, ['status' => 'active', 'access_all_branches' => false]);
    $privileged->forceFill(['email' => null])->save();
    $this->actingInOrganization($org);
    $target = $this->employee($org, $privileged);
    $plain = $this->employee($org);
    $plain->user->forceFill(['email' => null])->save();
    $before = $privileged->fresh()->password;

    $this->actingAs($hr)->post("/colaboradores/{$target->id}/cuenta/restablecer")->assertForbidden();
    $this->actingAs($hr)->post("/colaboradores/{$target->id}/cuenta/desvincular")->assertForbidden();
    expect($privileged->fresh()->password)->toBe($before)
        ->and($target->fresh()->user_id)->toBe($privileged->id);

    // La cuenta de un colaborador sin otros roles sí.
    $this->actingAs($hr)->post("/colaboradores/{$plain->id}/cuenta/restablecer")->assertSessionHas('temporary_password');
});

it('el alta sin fecha de ingreso usa hoy y reintenta si el número automático se ocupa', function () {
    $org = $this->organization();
    $admin = $this->userIn($org, 'Administrador de empresa', allBranches: true);
    $branch = Branch::query()->create(['code' => 'CENTRO', 'name' => 'Centro']);

    // Simula otra alta simultánea que toma el mismo número justo antes de guardar.
    $collided = false;
    Employee::creating(function (Employee $e) use (&$collided, $org) {
        if (! $collided) {
            $collided = true;
            DB::table('employees')->insert(['organization_id' => $org->id, 'employee_number' => $e->employee_number, 'first_name' => 'Otra', 'last_name' => 'Alta', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    $this->actingAs($admin)->post('/colaboradores', hirePayload($branch, ['employee_number' => null, 'starts_on' => null, 'email' => null]))
        ->assertSessionHasNoErrors();

    $employee = Employee::query()->where('first_name', 'Lucía')->firstOrFail();
    expect($collided)->toBeTrue()
        ->and($employee->employments()->firstOrFail()->starts_on->toDateString())->toBe(CarbonImmutable::now($org->timezone ?? 'UTC')->toDateString());
});
