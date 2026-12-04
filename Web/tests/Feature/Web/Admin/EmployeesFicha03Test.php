<?php

use App\Domain\Integrations\People\PeopleLoader;
use App\Models\Area;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\IntegrationRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkforce;

/*
| Ficha 03 de RH (Colaboradores): pestañas con conteo, columna y filtro de grupo,
| asignación con subdepartamento, área y grupo, «Edición en grupo» con bitácora
| y «Cargar desde People» con vista previa antes de confirmar.
*/

uses(BuildsWorkforce::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seedLegal();
    $this->org = $this->organization('Mr. Lana');
    $this->admin = $this->userIn($this->org, 'Administrador RH', allBranches: true);
});

it('muestra pestañas Todos · Activos · Inactivos con conteo y filtra por grupo', function () {
    $group = EmployeeGroup::query()->create(['code' => 'CORP', 'name' => 'Corporativo']);
    $inGroup = $this->employee($this->org);
    $inGroup->employments()->first()->assignments()->first()->forceFill(['employee_group_id' => $group->id])->save();
    $this->employee($this->org);
    $gone = $this->employee($this->org);
    $gone->forceFill(['status' => 'terminated'])->save();

    $this->actingAs($this->admin)->get('/colaboradores')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('colaboradores/Index')
            ->where('filters.tab', 'active')
            ->where('tabs.all', 3)
            ->where('tabs.active', 2)
            ->where('tabs.inactive', 1)
            ->where('stats.inactive', 1)
            ->where('can.bulk_update', true)
            ->has('employees.data', 2)
            ->has('options.groups', 1));

    $this->actingAs($this->admin)->get('/colaboradores?tab=inactive')
        ->assertInertia(fn (Assert $page) => $page->has('employees.data', 1)->where('employees.data.0.id', $gone->id));

    $this->actingAs($this->admin)->get('/colaboradores?tab=all&group_id='.$group->id)
        ->assertInertia(fn (Assert $page) => $page->has('employees.data', 1)
            ->where('employees.data.0.id', $inGroup->id)
            ->where('employees.data.0.group', 'Corporativo'));
});

it('da de alta con sucursal, departamento, subdepartamento, área, puesto, grupo y horario', function () {
    $branch = Branch::query()->create(['code' => 'CORP', 'name' => 'Corporativo']);
    $department = Department::query()->create(['code' => 'OPE', 'name' => 'Operación']);
    $sub = Department::query()->create(['code' => 'OPE-COB', 'name' => 'Cobranza', 'parent_id' => $department->id]);
    $area = Area::query()->create(['code' => 'COB-N', 'name' => 'Cobranza norte', 'department_id' => $department->id]);
    $group = EmployeeGroup::query()->create(['code' => 'SUC', 'name' => 'Sucursales']);
    $schedule = $this->schedule();

    $this->actingAs($this->admin)->get('/colaboradores/nuevo')
        ->assertInertia(fn (Assert $page) => $page->has('options.subdepartments', 1)
            ->where('options.subdepartments.0.department_id', (string) $department->id)
            ->has('options.areas', 1)
            ->has('options.groups', 1));

    $this->actingAs($this->admin)->post('/colaboradores', [
        'employee_number' => '0201',
        'first_name' => 'Valeria',
        'last_name' => 'Núñez',
        'birth_date' => '1995-04-10',
        'starts_on' => '2026-11-01',
        'contract_type' => 'indefinite',
        'work_modality' => 'onsite',
        'branch_id' => $branch->id,
        'department_id' => $department->id,
        'subdepartment_id' => $sub->id,
        'area_id' => $area->id,
        'employee_group_id' => $group->id,
        'schedule_id' => $schedule->id,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $employee = Employee::query()->where('employee_number', '0201')->firstOrFail();
    $assignment = $employee->employments()->first()->assignments()->first();
    expect($assignment->subdepartment_id)->toBe($sub->id)
        ->and($assignment->area_id)->toBe($area->id)
        ->and($assignment->employee_group_id)->toBe($group->id)
        ->and($employee->birth_date->toDateString())->toBe('1995-04-10');

    $this->actingAs($this->admin)->get("/colaboradores/{$employee->id}")
        ->assertInertia(fn (Assert $page) => $page->where('current.subdepartment', 'Cobranza')
            ->where('current.area', 'Cobranza norte')
            ->where('current.group', 'Sucursales'));
});

it('aplica la edición en grupo con vigencia y bitácora sin tocar vigencias pasadas', function () {
    $group = EmployeeGroup::query()->create(['code' => 'SUC', 'name' => 'Sucursales']);
    $branch = Branch::query()->create(['code' => 'ORI', 'name' => 'Orizaba']);
    $a = $this->employee($this->org);
    $b = $this->employee($this->org);
    $today = CarbonImmutable::today()->toDateString();

    $this->actingAs($this->admin)->post('/colaboradores/edicion-en-grupo', [
        'employee_ids' => [$a->id, $b->id],
        'fields' => ['employee_group_id', 'branch_id'],
        'employee_group_id' => $group->id,
        'branch_id' => $branch->id,
        'effective_from' => $today,
        'reason' => 'Reorganización de sucursales',
    ])->assertRedirect()->assertSessionHasNoErrors();

    foreach ([$a, $b] as $employee) {
        $current = $employee->fresh()->assignmentOn($today);
        expect($current->employee_group_id)->toBe($group->id)
            ->and($current->branch_id)->toBe($branch->id)
            ->and($current->effective_from->toDateString())->toBe($today);
        // La vigencia anterior se cierra el día previo y conserva su sucursal.
        $previous = $employee->employments()->first()->assignments()->orderBy('effective_from')->first();
        expect($previous->effective_to?->toDateString())->toBe(CarbonImmutable::today()->subDay()->toDateString())
            ->and($previous->branch_id)->not->toBe($branch->id);
    }

    expect(AuditLog::query()->where('action', 'employees.bulk_updated')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'employee.moved')->count())->toBe(2);
});

it('rechaza la edición en grupo sin permiso, retroactiva o fuera de alcance', function () {
    $employee = $this->employee($this->org);
    $group = EmployeeGroup::query()->create(['code' => 'SUC', 'name' => 'Sucursales']);
    $payload = [
        'employee_ids' => [$employee->id],
        'fields' => ['employee_group_id'],
        'employee_group_id' => $group->id,
        'effective_from' => CarbonImmutable::today()->toDateString(),
        'reason' => 'Ajuste de grupo',
    ];

    $manager = $this->userIn($this->org, 'Gerente de sucursal');
    $this->actingAs($manager)->post('/colaboradores/edicion-en-grupo', $payload)->assertForbidden();

    $this->actingAs($this->admin)->post('/colaboradores/edicion-en-grupo', ['effective_from' => CarbonImmutable::yesterday()->toDateString()] + $payload)
        ->assertSessionHasErrors('effective_from');

    $other = $this->organization('Otra empresa');
    $foreign = $this->employee($other);
    $this->actingInOrganization($this->org);
    $this->actingAs($this->admin)->post('/colaboradores/edicion-en-grupo', ['employee_ids' => [$employee->id, $foreign->id]] + $payload)
        ->assertSessionHasErrors('employee_ids');

    expect(AuditLog::query()->where('action', 'employees.bulk_updated')->count())->toBe(0);
});

it('carga desde People con vista previa sin guardar y confirma altas, bajas y catálogos', function () {
    config(['services.people.url' => 'https://people.test/api', 'services.people.token' => 'token-de-prueba']);
    $leaving = $this->employee($this->org);
    $leaving->forceFill(['external_source' => 'people', 'external_id' => 'P-9'])->save();
    $today = now('America/Mexico_City')->toDateString();

    Http::fake([
        'people.test/api/departments*' => Http::response(['data' => [['id' => 'D1', 'code' => 'OPE', 'name' => 'Operación']], 'next_page_url' => null]),
        'people.test/api/areas*' => Http::response(['data' => [['id' => 'A1', 'code' => 'COB', 'name' => 'Cobranza', 'department_id' => 'D1']], 'next_page_url' => null]),
        'people.test/api/groups*' => Http::response(['data' => [['id' => 'G1', 'code' => 'SUC', 'name' => 'Sucursales']], 'next_page_url' => null]),
        'people.test/api/positions*' => Http::response(['data' => [], 'next_page_url' => null]),
        'people.test/api/branches*' => Http::response(['data' => [['id' => 'B1', 'code' => 'ORI', 'name' => 'Orizaba']], 'next_page_url' => null]),
        'people.test/api/terminations*' => Http::response(['data' => [['employee_id' => 'P-9', 'ends_on' => $today]], 'next_page_url' => null]),
        'people.test/api/employees*' => Http::response(['data' => [
            ['id' => 'P-1', 'employee_number' => '0142', 'first_name' => 'Laura', 'last_name' => 'Hernández', 'starts_on' => '2026-11-02', 'branch_code' => 'ORI', 'department_code' => 'OPE', 'area_code' => 'COB', 'group_code' => 'SUC'],
            ['id' => 'P-2', 'employee_number' => '0143', 'first_name' => 'Sin', 'last_name' => 'Ingreso'],
        ], 'next_page_url' => null]),
    ]);

    $this->actingAs($this->admin)->get('/colaboradores/importar')
        ->assertInertia(fn (Assert $page) => $page->where('people.available', true)->where('people.can_confirm', false));

    // Confirmar sin vista previa no aplica nada.
    $this->actingAs($this->admin)->post('/colaboradores/cargar-people')->assertRedirect();
    expect(Employee::query()->where('employee_number', '0142')->exists())->toBeFalse();

    $this->actingAs($this->admin)->post('/colaboradores/cargar-people/vista-previa')->assertRedirect();
    $preview = IntegrationRun::query()->where('source', PeopleLoader::RUN_SOURCE)->latest('id')->firstOrFail();
    expect($preview->status)->toBe('simulated')
        ->and($preview->stats['created'])->toBe(1)
        ->and($preview->stats['terminated'])->toBe(1)
        ->and($preview->stats['conflicts'])->toBe(1)
        ->and(Employee::query()->where('employee_number', '0142')->exists())->toBeFalse()
        ->and(Branch::query()->where('code', 'ORI')->exists())->toBeFalse()
        ->and($leaving->fresh()->status->value)->toBe('active');

    $this->actingAs($this->admin)->get('/colaboradores/importar')
        ->assertInertia(fn (Assert $page) => $page->where('people.can_confirm', true)
            ->where('run.id', $preview->id)
            ->has('run.conflicts', 1));

    $this->actingAs($this->admin)->post('/colaboradores/cargar-people')->assertRedirect();
    $applied = IntegrationRun::query()->where('source', PeopleLoader::RUN_SOURCE)->latest('id')->firstOrFail();
    expect($applied->status)->toBe('partial');

    $hired = Employee::query()->where('employee_number', '0142')->firstOrFail();
    $assignment = $hired->employments()->first()->assignments()->first();
    expect($assignment->branch_id)->toBe(Branch::query()->where('code', 'ORI')->value('id'))
        ->and($assignment->area_id)->toBe(Area::query()->where('code', 'COB')->value('id'))
        ->and($assignment->employee_group_id)->toBe(EmployeeGroup::query()->where('code', 'SUC')->value('id'))
        ->and($leaving->fresh()->status->value)->toBe('terminated');
});
