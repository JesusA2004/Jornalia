<?php

namespace App\Domain\Workforce;

use App\Domain\Audit\AuditLogger;
use App\Domain\Security\AccessScope;
use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * «Edición en grupo» (ficha 03 de RH): cambia horario, sucursal, departamento o
 * grupo de varios colaboradores en una sola acción.
 *
 *  - Cada colaborador se procesa con WorkforceService::move: nueva vigencia a
 *    partir de la fecha indicada; las vigencias pasadas nunca se modifican.
 *  - Sólo colaboradores dentro del alcance del usuario (AccessScope).
 *  - Los que no pueden moverse (sin relación vigente, movimiento programado,
 *    horario ilegal) se reportan sin detener a los demás.
 *  - Una entrada de bitácora por colaborador (employee.moved) y una del lote.
 */
final class BulkAssignmentEditor
{
    /** Datos que se pueden cambiar en grupo. */
    public const FIELDS = ['schedule_id', 'branch_id', 'department_id', 'employee_group_id'];

    /** Máximo de colaboradores por acción. */
    public const MAX_EMPLOYEES = 500;

    public function __construct(
        private readonly WorkforceService $workforce,
        private readonly AccessScope $scope,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<int>  $employeeIds
     * @param  array<string, int|null>  $changes  subconjunto de FIELDS
     * @return array{applied:int, unchanged:int, failed:list<array{employee_id:int, name:string, message:string}>}
     */
    public function apply(User $by, array $employeeIds, array $changes, string $effectiveFrom, string $reason): array
    {
        $changes = Arr::only($changes, self::FIELDS);
        if ($changes === []) {
            throw ValidationException::withMessages(['fields' => 'Selecciona al menos un dato a cambiar.']);
        }
        $ids = array_values(array_unique(array_map('intval', $employeeIds)));
        if ($ids === [] || count($ids) > self::MAX_EMPLOYEES) {
            throw ValidationException::withMessages(['employee_ids' => 'Selecciona entre 1 y '.self::MAX_EMPLOYEES.' colaboradores.']);
        }
        $date = CarbonImmutable::parse($effectiveFrom)->toDateString();

        $employees = $this->scope->employees($by)->whereIn('employees.id', $ids)->get();
        if ($employees->count() !== count($ids)) {
            // Algún identificador está fuera de alcance o no existe: no se aplica nada.
            throw ValidationException::withMessages(['employee_ids' => 'Algún colaborador seleccionado no está dentro de tu alcance.']);
        }
        if (array_key_exists('schedule_id', $changes)) {
            // Un horario que rebasa la jornada legal se rechaza para todo el lote.
            $this->workforce->assertScheduleLegal($changes['schedule_id'], $date);
        }

        $applied = 0;
        $unchanged = 0;
        $failed = [];
        foreach ($employees as $employee) {
            /** @var Employee $employee */
            $current = $this->workforce->currentEmployment($employee)?->assignmentOn($date);
            if ($current !== null && $this->sameValues($current->getAttributes(), $changes)) {
                $unchanged++;

                continue;
            }

            try {
                $this->workforce->move($by, $employee, $date, $changes, $reason);
                $applied++;
            } catch (ValidationException $e) {
                $failed[] = [
                    'employee_id' => $employee->id,
                    'name' => $employee->employee_number.' · '.$employee->fullName(),
                    'message' => collect($e->errors())->flatten()->first() ?? 'No se pudo aplicar el cambio.',
                ];
            }
        }

        $this->audit->log('employees.bulk_updated', null, "Edición en grupo: {$applied} colaboradores actualizados", [
            'fields' => array_keys($changes),
            'after' => $changes,
            'effective_from' => $date,
            'reason' => $reason,
            'employee_ids' => $ids,
            'applied' => $applied,
            'unchanged' => $unchanged,
            'failed' => count($failed),
        ]);

        return ['applied' => $applied, 'unchanged' => $unchanged, 'failed' => $failed];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, int|null>  $changes
     */
    private function sameValues(array $attributes, array $changes): bool
    {
        foreach ($changes as $field => $value) {
            $currentValue = $attributes[$field] ?? null;
            if (($currentValue === null ? null : (int) $currentValue) !== $value) {
                return false;
            }
        }

        return true;
    }
}
