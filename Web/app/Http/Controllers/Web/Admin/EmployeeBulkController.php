<?php

namespace App\Http\Controllers\Web\Admin;

use App\Domain\Workforce\BulkAssignmentEditor;
use App\Http\Requests\Web\Admin\Concerns\OrganizationRules;
use App\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «Edición en grupo» de colaboradores: horario, sucursal, departamento o grupo
 * con vigencia, para varios colaboradores en una acción (con bitácora).
 */
class EmployeeBulkController extends AdminController
{
    use OrganizationRules;

    public function update(Request $request, BulkAssignmentEditor $editor): RedirectResponse
    {
        $this->authorize('bulkUpdate', Employee::class);

        $data = $request->validate([
            'employee_ids' => ['required', 'array', 'min:1', 'max:'.BulkAssignmentEditor::MAX_EMPLOYEES],
            'employee_ids.*' => ['integer', 'distinct'],
            'fields' => ['required', 'array', 'min:1'],
            'fields.*' => ['string', Rule::in(BulkAssignmentEditor::FIELDS)],
            'effective_from' => ['required', 'date', 'after_or_equal:today'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'schedule_id' => ['nullable', 'integer', $this->existsInOrg('schedules')],
            'branch_id' => ['nullable', 'integer', $this->existsInOrg('branches')],
            'department_id' => ['nullable', 'integer', $this->existsInOrg('departments')],
            'employee_group_id' => ['nullable', 'integer', $this->existsInOrg('employee_groups')],
        ], [
            'effective_from.after_or_equal' => 'Los cambios no pueden aplicarse retroactivamente: elige hoy o una fecha posterior.',
            'fields.required' => 'Selecciona al menos un dato a cambiar.',
        ], [
            'employee_ids' => 'colaboradores',
            'effective_from' => 'fecha de vigencia',
            'reason' => 'motivo',
            'schedule_id' => 'horario',
            'branch_id' => 'sucursal',
            'department_id' => 'departamento',
            'employee_group_id' => 'grupo',
        ]);

        $changes = [];
        foreach ($data['fields'] as $field) {
            $value = $data[$field] ?? null;
            // La sucursal es obligatoria en toda asignación: no se puede quitar en grupo.
            if ($field === 'branch_id' && $value === null) {
                return back()->withErrors(['branch_id' => 'Elige la sucursal.']);
            }
            $changes[$field] = $value === null ? null : (int) $value;
        }

        $result = $editor->apply($this->actor($request), $data['employee_ids'], $changes, $data['effective_from'], $data['reason']);

        $date = CarbonImmutable::parse($data['effective_from'])->format('d/m/Y');
        $failed = count($result['failed']);
        $message = "{$result['applied']} actualizados a partir del {$date}";
        if ($result['unchanged'] > 0) {
            $message .= ", {$result['unchanged']} ya lo tenían";
        }
        if ($failed > 0) {
            $first = $result['failed'][0];
            $message .= ", {$failed} sin aplicar ({$first['name']}: {$first['message']})";
        }
        $this->toast($message.'.', $failed > 0 ? 'warning' : 'success');

        return back();
    }
}
