<?php

namespace App\Domain\Reports\Support;

use Closure;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Filtro «Grupo» de los reportes, tolerante al esquema.
 *
 * El grupo del colaborador (ficha 03) se incorpora al modelo de asignación en
 * un cambio independiente. Mientras no exista la columna, el filtro no
 * restringe nada y no ofrece opciones. Se reconocen, en este orden:
 *  - `employment_assignments.{employee_group_id|group_id}` (catálogo `employee_groups` o `groups`),
 *  - `employees.{employee_group_id|group_id}`,
 *  - `employment_assignments.group` o `employees.group` (texto libre).
 */
final class EmployeeGroups
{
    /** @var array{table:string, column:string, catalog:?string}|false|null */
    private static array|false|null $source = null;

    /**
     * Columna detectada, o null si el modelo aún no tiene grupo.
     *
     * @return array{table:string, column:string, catalog:?string}|null
     */
    public static function source(): ?array
    {
        if (self::$source === null) {
            self::$source = false;
            foreach ([['employment_assignments', 'employee_group_id'], ['employment_assignments', 'group_id'], ['employees', 'employee_group_id'], ['employees', 'group_id'], ['employment_assignments', 'group'], ['employees', 'group']] as [$table, $column]) {
                if (Schema::hasColumn($table, $column)) {
                    $catalog = null;
                    if (str_ends_with($column, '_id')) {
                        foreach (['employee_groups', 'groups'] as $candidate) {
                            if (Schema::hasTable($candidate) && Schema::hasColumn($candidate, 'name')) {
                                $catalog = $candidate;
                                break;
                            }
                        }
                    }
                    self::$source = ['table' => $table, 'column' => $column, 'catalog' => $catalog];
                    break;
                }
            }
        }

        return self::$source === false ? null : self::$source;
    }

    /** Olvida la detección (pruebas o tras migrar). */
    public static function flush(): void
    {
        self::$source = null;
    }

    /**
     * Opciones para el filtro (vacío si aún no hay grupos).
     *
     * @return list<array{value:string,label:string}>
     */
    public static function options(int $organizationId): array
    {
        $source = self::source();
        if ($source === null) {
            return [];
        }
        if ($source['catalog'] !== null) {
            $q = DB::table($source['catalog'])->orderBy('name');
            if (Schema::hasColumn($source['catalog'], 'organization_id')) {
                $q->where('organization_id', $organizationId);
            }
            if (Schema::hasColumn($source['catalog'], 'deleted_at')) {
                $q->whereNull('deleted_at');
            }

            return array_values($q->get(['id', 'name'])->map(fn ($g) => ['value' => (string) $g->id, 'label' => (string) $g->name])->all());
        }

        return array_values(DB::table($source['table'])->where('organization_id', $organizationId)
            ->whereNotNull($source['column'])->where($source['column'], '!=', '')
            ->distinct()->orderBy($source['column'])->pluck($source['column'])
            ->map(fn ($v) => ['value' => (string) $v, 'label' => (string) $v])->all());
    }

    /**
     * Nombre legible del grupo (para el encabezado del reporte).
     */
    public static function label(string $group): string
    {
        $source = self::source();
        if ($source !== null && $source['catalog'] !== null && ctype_digit($group)) {
            return (string) (DB::table($source['catalog'])->where('id', (int) $group)->value('name') ?? $group);
        }

        return $group;
    }

    /**
     * Subconsulta de ids de colaborador del grupo (asignación vigente en algún
     * día del periodo). Null si el esquema aún no tiene grupo.
     *
     * @return (Closure(QueryBuilder): QueryBuilder)|null
     */
    public static function employeeIds(string $group, string $from, string $to): ?Closure
    {
        $source = self::source();
        if ($source === null) {
            return null;
        }
        $value = str_ends_with($source['column'], '_id') ? (int) $group : $group;

        if ($source['table'] === 'employees') {
            return fn (QueryBuilder $q) => $q->select('id')->from('employees')->where($source['column'], $value);
        }

        return fn (QueryBuilder $q) => $q->select('em.employee_id')->from('employment_assignments as ea')
            ->join('employments as em', 'em.id', '=', 'ea.employment_id')
            ->where('ea.'.$source['column'], $value)
            ->where('ea.effective_from', '<=', $to)
            ->where(fn ($w) => $w->whereNull('ea.effective_to')->orWhere('ea.effective_to', '>=', $from));
    }
}
