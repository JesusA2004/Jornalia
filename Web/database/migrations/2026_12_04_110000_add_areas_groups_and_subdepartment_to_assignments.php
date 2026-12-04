<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Ficha 03 de RH (Colaboradores): asignación con sucursal, departamento,
 * subdepartamento, área, puesto, grupo y horario.
 *
 *  - Catálogos nuevos `areas` y `employee_groups` (baja lógica, vínculo con People).
 *  - El subdepartamento es un departamento hijo (`departments.parent_id`).
 *  - Columnas nulas en `employment_assignments`: las vigencias existentes no cambian.
 *  - Permiso `employees.bulk_update` («Edición en grupo») para los roles que ya
 *    editan colaboradores. Idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('areas')) {
            Schema::create('areas', function (Blueprint $table) {
                $table->id();
                $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
                $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
                $table->string('name', 160);
                $table->string('code', 40);
                $table->boolean('active')->default(true);
                $table->string('external_source', 40)->nullable()->comment('p. ej. people');
                $table->string('external_id', 80)->nullable();
                $table->timestamp('external_synced_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
                $table->unique(['organization_id', 'code']);
                $table->unique(['organization_id', 'external_source', 'external_id'], 'areas_external_unique');
            });
        }

        if (! Schema::hasTable('employee_groups')) {
            Schema::create('employee_groups', function (Blueprint $table) {
                $table->id();
                $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
                $table->string('name', 160);
                $table->string('code', 40);
                $table->boolean('active')->default(true);
                $table->string('external_source', 40)->nullable()->comment('p. ej. people');
                $table->string('external_id', 80)->nullable();
                $table->timestamp('external_synced_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
                $table->unique(['organization_id', 'code']);
                $table->unique(['organization_id', 'external_source', 'external_id'], 'employee_groups_external_unique');
            });
        }

        Schema::table('employment_assignments', function (Blueprint $table) {
            if (! Schema::hasColumn('employment_assignments', 'subdepartment_id')) {
                $table->foreignId('subdepartment_id')->nullable()->after('department_id')->constrained('departments')->nullOnDelete();
            }
            if (! Schema::hasColumn('employment_assignments', 'area_id')) {
                $table->foreignId('area_id')->nullable()->after('subdepartment_id')->constrained('areas')->nullOnDelete();
            }
            if (! Schema::hasColumn('employment_assignments', 'employee_group_id')) {
                $table->foreignId('employee_group_id')->nullable()->after('position_id')->constrained('employee_groups')->nullOnDelete();
                $table->index(['organization_id', 'employee_group_id']);
            }
        });

        $this->grantBulkUpdate();
    }

    public function down(): void
    {
        Schema::table('employment_assignments', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'employee_group_id']);
            $table->dropConstrainedForeignId('employee_group_id');
            $table->dropConstrainedForeignId('area_id');
            $table->dropConstrainedForeignId('subdepartment_id');
        });
        Schema::dropIfExists('employee_groups');
        Schema::dropIfExists('areas');
        // El permiso asignado se conserva (sin borrado de datos de seguridad).
    }

    private function grantBulkUpdate(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        $now = now();
        $permissionId = DB::table('permissions')->where('name', 'employees.bulk_update')->where('guard_name', 'web')->value('id')
            ?? DB::table('permissions')->insertGetId(['name' => 'employees.bulk_update', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);

        $update = DB::table('permissions')->where('name', 'employees.update')->where('guard_name', 'web')->value('id');
        if ($update !== null) {
            foreach (DB::table('role_has_permissions')->where('permission_id', $update)->pluck('role_id') as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
