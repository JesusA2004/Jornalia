<?php

namespace App\Domain\Integrations\Clients;

use App\Domain\Audit\AuditLogger;
use App\Domain\Security\AccessScope;
use App\Domain\Workforce\WorkforceService;
use App\Enums\ContractType;
use App\Enums\WorkModality;
use App\Models\Area;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\IntegrationClient;
use App\Models\Position;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Carga de colaboradores por API (`employees:write`): altas, cambios de datos y de
 * asignación, reingresos y bajas lógicas. Reutiliza `WorkforceService` (mismas reglas
 * que la web: horario legal, movimientos sin retroactivo, baja con revocación de acceso).
 *
 * Cada registro se procesa en su propia transacción y devuelve su resultado: un error
 * en un registro no detiene a los demás. Nunca se borra un expediente.
 */
final class ApiEmployeeLoader
{
    /** Campos de persona que puede actualizar la API. */
    private const PERSON_FIELDS = ['first_name', 'last_name', 'second_last_name', 'email', 'phone', 'birth_date', 'curp', 'rfc', 'nss', 'external_id'];

    /** clave del payload => [campo de asignación, modelo, etiqueta] */
    private const ASSIGNMENT_CODES = [
        'branch_code' => ['branch_id', Branch::class, 'sucursal'],
        'department_code' => ['department_id', Department::class, 'departamento'],
        'subdepartment_code' => ['subdepartment_id', Department::class, 'subdepartamento'],
        'area_code' => ['area_id', Area::class, 'área'],
        'position_code' => ['position_id', Position::class, 'puesto'],
        'group_code' => ['employee_group_id', EmployeeGroup::class, 'grupo'],
        'schedule_code' => ['schedule_id', Schedule::class, 'horario'],
    ];

    /** @var array<class-string<Model>, array<string, int>> */
    private array $codes = [];

    public function __construct(
        private readonly WorkforceService $workforce,
        private readonly AccessScope $scope,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<int, mixed>  $records  registros tal como llegan (se validan uno por uno)
     * @return array{summary: array<string, int>, results: list<array<string, mixed>>}
     */
    public function load(IntegrationClient $client, User $by, array $records): array
    {
        $summary = ['total' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'terminated' => 0, 'rehired' => 0, 'errors' => 0];
        $results = [];
        $seen = [];
        $this->codes = [];

        foreach (array_values($records) as $index => $record) {
            $summary['total']++;
            $number = is_array($record) && isset($record['employee_number']) && is_scalar($record['employee_number']) ? trim((string) $record['employee_number']) : null;
            $key = $number !== null ? mb_strtolower($number) : null;

            if ($key !== null && isset($seen[$key])) {
                $result = $this->error($index, $number, 'duplicate_in_batch', 'El número de empleado se repite en el lote (registro '.$seen[$key].').');
            } else {
                if ($key !== null) {
                    $seen[$key] = $index;
                }
                try {
                    $result = DB::transaction(fn () => $this->apply($client, $by, is_array($record) ? $record : [], $index));
                } catch (ValidationException $e) {
                    $result = $this->error($index, $number, 'validation_failed', 'Datos inválidos.', $e->errors());
                }
            }

            $summary[$result['status'] === 'error' ? 'errors' : $result['status']]++;
            $results[] = $result;
        }

        $this->audit->log('integration.employees_loaded', $client, "Carga de colaboradores por API ({$client->name})", [
            'integration_client_id' => $client->id,
        ] + $summary, $client->organization_id);

        return ['summary' => $summary, 'results' => $results];
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function apply(IntegrationClient $client, User $by, array $r, int $index): array
    {
        $data = $this->validate($r);
        $number = (string) $data['employee_number'];
        $action = $data['action'] ?? 'upsert';

        $existing = Employee::query()->where('employee_number', $number)->first();
        if ($existing !== null && ! $this->scope->canAccessEmployee($by, $existing)) {
            // Fuera del alcance del responsable: se reporta como inexistente (sin filtrar datos).
            return $this->error($index, $number, 'not_found', 'No existe un colaborador con ese número en tu alcance.');
        }

        if ($action === 'terminate') {
            if ($existing === null) {
                return $this->error($index, $number, 'not_found', 'No existe un colaborador con ese número.');
            }
            $this->authorize($by, 'terminate');
            if ($this->workforce->currentEmployment($existing) === null) {
                return $this->ok($index, $existing, 'unchanged', 'Ya estaba dado de baja.');
            }
            $this->workforce->terminate($by, $existing, (string) $data['ends_on'], (string) $data['reason']);

            return $this->ok($index, $existing->refresh(), 'terminated');
        }

        $assignment = $this->assignment($data);

        if ($existing === null) {
            $this->authorize($by, 'create');
            foreach (['first_name' => 'nombre', 'last_name' => 'apellido paterno', 'starts_on' => 'fecha de ingreso'] as $field => $label) {
                if (blank($data[$field] ?? null)) {
                    throw ValidationException::withMessages([$field => "Falta el dato obligatorio: {$label}."]);
                }
            }
            $employee = $this->workforce->hire($by, Arr::only($data, self::PERSON_FIELDS) + [
                'employee_number' => $number,
                'external_source' => isset($data['external_id']) ? 'api:'.$client->uuid : null,
                'external_synced_at' => isset($data['external_id']) ? now() : null,
            ], [
                'starts_on' => $data['starts_on'],
                'contract_type' => $data['contract_type'] ?? ContractType::Indefinite->value,
                'work_modality' => $data['work_modality'] ?? WorkModality::Onsite->value,
            ], $assignment);

            return $this->ok($index, $employee, 'created');
        }

        $this->authorize($by, 'update');
        $status = 'unchanged';

        // Reingreso: sin relación laboral vigente y con nueva fecha de ingreso.
        if ($this->workforce->currentEmployment($existing) === null) {
            if (blank($data['starts_on'] ?? null)) {
                throw ValidationException::withMessages(['starts_on' => 'El colaborador está dado de baja: indica la fecha de reingreso.']);
            }
            $this->authorize($by, 'create');
            $base = $this->lastAssignment($existing);
            $this->workforce->rehire($by, $existing, [
                'starts_on' => $data['starts_on'],
                'contract_type' => $data['contract_type'] ?? ContractType::Indefinite->value,
                'work_modality' => $data['work_modality'] ?? WorkModality::Onsite->value,
            ], array_merge($base, $assignment));
            $status = 'rehired';
            $assignment = [];
        }

        $person = array_filter(Arr::only($data, self::PERSON_FIELDS), fn ($v) => $v !== null);
        if ($person !== []) {
            $before = Arr::only($existing->getAttributes(), array_keys($person));
            $existing->fill($person);
            if ($existing->isDirty()) {
                $dirty = array_keys($existing->getDirty());
                $existing->save();
                $this->audit->log('employee.updated', $existing, 'Datos del colaborador actualizados por API: '.$existing->fullName(), [
                    'integration_client_id' => $client->id,
                    'fields' => $dirty,
                ], null, Arr::only($before, $dirty), Arr::only($existing->getAttributes(), $dirty));
                $status = $status === 'unchanged' ? 'updated' : $status;
            }
        }

        if ($assignment !== []) {
            $today = $this->workforce->todayFor($existing);
            $current = $existing->assignmentOn($today);
            $changes = array_filter($assignment, fn ($id, $field) => (int) ($current?->getAttribute($field) ?? 0) !== (int) $id, ARRAY_FILTER_USE_BOTH);
            if ($changes !== []) {
                $this->workforce->move($by, $existing, (string) ($data['effective_from'] ?? $today), $changes, $data['reason'] ?? 'Cambio de asignación por API ('.$client->name.')');
                $status = $status === 'unchanged' ? 'updated' : $status;
            }
        }

        return $this->ok($index, $existing->refresh(), $status);
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function validate(array $r): array
    {
        $codeRule = ['nullable', 'string', 'max:60'];

        return Validator::make($r, [
            'employee_number' => ['required', 'string', 'max:40'],
            'action' => ['nullable', Rule::in(['upsert', 'terminate'])],
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'second_last_name' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:30'],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'curp' => ['nullable', 'string', 'regex:/^[A-Z][AEIOUX][A-Z]{2}\d{6}[HMX][A-Z]{5}[A-Z0-9]\d$/'],
            'rfc' => ['nullable', 'string', 'regex:/^[A-ZÑ&]{4}\d{6}[A-Z0-9]{3}$/u'],
            'nss' => ['nullable', 'string', 'regex:/^\d{11}$/'],
            'external_id' => ['nullable', 'string', 'max:100'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'contract_type' => ['nullable', Rule::enum(ContractType::class)],
            'work_modality' => ['nullable', Rule::enum(WorkModality::class)],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'branch_code' => $codeRule,
            'department_code' => $codeRule,
            'subdepartment_code' => $codeRule,
            'area_code' => $codeRule,
            'position_code' => $codeRule,
            'group_code' => $codeRule,
            'schedule_code' => $codeRule,
            'ends_on' => ['required_if:action,terminate', 'nullable', 'date_format:Y-m-d'],
            'reason' => ['required_if:action,terminate', 'nullable', 'string', 'min:3', 'max:255'],
        ], [
            'curp.regex' => 'La CURP no tiene un formato válido.',
            'rfc.regex' => 'El RFC de persona física no tiene un formato válido.',
            'nss.regex' => 'El NSS debe tener 11 dígitos.',
        ])->validate();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, int>
     */
    private function assignment(array $data): array
    {
        $out = [];
        foreach (self::ASSIGNMENT_CODES as $key => [$field, $model, $label]) {
            $code = isset($data[$key]) ? trim((string) $data[$key]) : '';
            if ($code === '') {
                continue;
            }
            $this->codes[$model] ??= $model::query()->whereNotNull('code')->pluck('id', 'code')
                ->mapWithKeys(fn ($id, $c) => [mb_strtolower((string) $c) => (int) $id])->all();
            $id = $this->codes[$model][mb_strtolower($code)] ?? null;
            if ($id === null) {
                throw ValidationException::withMessages([$key => "No existe la clave «{$code}» en el catálogo de {$label}."]);
            }
            $out[$field] = $id;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function lastAssignment(Employee $employee): array
    {
        $employment = $employee->employments()->orderByDesc('starts_on')->first();
        $last = $employment?->assignments()->orderByDesc('effective_from')->first();

        return $last !== null ? Arr::only($last->getAttributes(), WorkforceService::ASSIGNMENT_FIELDS) : [];
    }

    private function authorize(User $by, string $action): void
    {
        $permission = IntegrationScopes::EMPLOYEE_WRITE_PERMISSIONS[$action];
        if (! $by->can($permission)) {
            throw ValidationException::withMessages(['action' => "El responsable del sistema no tiene el permiso {$permission}."]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function ok(int $index, Employee $employee, string $status, ?string $message = null): array
    {
        return array_filter([
            'index' => $index,
            'employee_number' => $employee->employee_number,
            'status' => $status,
            'employee_status' => $employee->status->value,
            'message' => $message,
        ], fn ($v) => $v !== null);
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @return array<string, mixed>
     */
    private function error(int $index, ?string $number, string $code, string $message, array $errors = []): array
    {
        return array_filter([
            'index' => $index,
            'employee_number' => $number,
            'status' => 'error',
            'code' => $code,
            'message' => $message,
            'errors' => $errors ?: null,
        ], fn ($v) => $v !== null);
    }
}
