<?php

namespace App\Http\Resources\Integrations;

use App\Http\Resources\V1\ApiFormat;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Colaborador para sistemas conectados. CURP, RFC, NSS y fecha de nacimiento sólo
 * con el scope `employees:sensitive` y `?include=sensitive` (cada consulta se audita).
 *
 * @mixin Employee
 */
final class EmployeeResource extends JsonResource
{
    public const SENSITIVE_ATTRIBUTE = 'integration_include_sensitive';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Employee $e */
        $e = $this->resource;
        /** @var EmploymentAssignment|null $a */
        $a = $e->getRelationValue('currentAssignment');
        $employment = $a?->getRelationValue('employment');

        $data = [
            'employee_number' => $e->employee_number,
            'external_id' => $e->external_id,
            'first_name' => $e->first_name,
            'last_name' => $e->last_name,
            'second_last_name' => $e->second_last_name,
            'full_name' => $e->fullName(),
            'email' => $e->email,
            'phone' => $e->phone,
            'status' => $e->status->value,
            'hire_date' => ApiFormat::date($employment?->starts_on),
            'termination_date' => ApiFormat::date($employment?->ends_on),
            'assignment' => $a === null ? null : [
                'effective_from' => ApiFormat::date($a->effective_from),
                'branch' => self::item($a->getRelationValue('branch')),
                'department' => self::item($a->getRelationValue('department')),
                'subdepartment' => self::item($a->getRelationValue('subdepartment')),
                'area' => self::item($a->getRelationValue('area')),
                'position' => self::item($a->getRelationValue('position')),
                'group' => self::item($a->getRelationValue('group')),
                'schedule' => self::item($a->getRelationValue('schedule')),
            ],
            'updated_at' => ApiFormat::dateTime($e->updated_at),
        ];

        if ($request->attributes->get(self::SENSITIVE_ATTRIBUTE) === true) {
            $data['sensitive'] = [
                'curp' => $e->curp,
                'rfc' => $e->rfc,
                'nss' => $e->nss,
                'birth_date' => ApiFormat::date($e->birth_date),
            ];
        }

        return $data;
    }

    /**
     * @return array{code:?string, name:string}|null
     */
    public static function item(?Model $model): ?array
    {
        return $model === null ? null : ['code' => $model->getAttribute('code'), 'name' => (string) $model->getAttribute('name')];
    }
}
