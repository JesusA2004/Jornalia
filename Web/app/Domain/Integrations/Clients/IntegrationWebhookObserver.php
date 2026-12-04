<?php

namespace App\Domain\Integrations\Clients;

use App\Enums\ApprovalStatus;
use App\Events\PunchRecorded;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\Holiday;
use App\Models\Incidence;
use App\Models\RectificationRequest;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Engancha los webhooks salientes a eventos ya existentes del dominio sin cambiar su
 * lógica: el evento `PunchRecorded` y observadores de Eloquent. Sólo avisa.
 */
final class IntegrationWebhookObserver
{
    /** Cambios de expediente que sí interesan a otros sistemas. */
    private const EMPLOYEE_FIELDS = ['employee_number', 'first_name', 'last_name', 'second_last_name', 'email', 'phone', 'status', 'external_id', 'deleted_at'];

    public function punchRecorded(PunchRecorded $event): void
    {
        $this->safely(fn () => $this->punch($event));
    }

    private function punch(PunchRecorded $event): void
    {
        $punch = $event->punch;
        $this->send('punch.recorded', (int) $punch->organization_id, [
            'uuid' => $punch->uuid,
            'employee_number' => $this->employeeNumber((int) $punch->employee_id),
            'type' => $punch->type->value,
            'source' => $punch->source->value,
            'server_time' => $punch->server_time->utc()->format('Y-m-d\TH:i:s\Z'),
            'local_date' => $punch->local_date->toDateString(),
        ], (int) $punch->employee_id);
    }

    public function saved(Model $model): void
    {
        $this->safely(fn () => $this->route($model));
    }

    private function route(Model $model): void
    {
        match (true) {
            $model instanceof Incidence => $this->incidence($model),
            $model instanceof Employee => $this->employee($model),
            $model instanceof EmploymentAssignment => $this->assignment($model),
            $model instanceof RectificationRequest => $this->rectification($model),
            $model instanceof Holiday => $this->holiday($model),
            default => null,
        };
    }

    public function deleted(Model $model): void
    {
        if ($model instanceof Holiday || $model instanceof Employee) {
            $this->saved($model);
        }
    }

    public function restored(Model $model): void
    {
        $this->deleted($model);
    }

    private function incidence(Incidence $incidence): void
    {
        if (! $incidence->wasRecentlyCreated && ! $incidence->wasChanged('status')) {
            return;
        }
        $event = match ($incidence->status) {
            ApprovalStatus::Approved => 'incidence.approved',
            ApprovalStatus::Cancelled => 'incidence.cancelled',
            default => null,
        };
        if ($event === null) {
            return;
        }
        $this->send($event, (int) $incidence->organization_id, [
            'id' => $incidence->id,
            'employee_number' => $this->employeeNumber((int) $incidence->employee_id),
            'type_code' => $incidence->type()->withoutGlobalScopes()->value('code'),
            'starts_on' => $incidence->starts_on->toDateString(),
            'ends_on' => $incidence->ends_on->toDateString(),
            'status' => $incidence->status->value,
        ], (int) $incidence->employee_id);
    }

    private function employee(Employee $employee): void
    {
        if (! $employee->wasRecentlyCreated && ! $employee->wasChanged(self::EMPLOYEE_FIELDS)) {
            return;
        }
        $this->employeeChanged($employee);
    }

    private function assignment(EmploymentAssignment $assignment): void
    {
        $employeeId = $assignment->employment()->withoutGlobalScopes()->value('employee_id');
        $employee = $employeeId !== null ? Employee::query()->withoutGlobalScopes()->withTrashed()->find((int) $employeeId) : null;
        if ($employee !== null) {
            $this->employeeChanged($employee);
        }
    }

    private function employeeChanged(Employee $employee): void
    {
        $this->send('employee.updated', (int) $employee->organization_id, [
            'employee_number' => $employee->employee_number,
            'external_id' => $employee->external_id,
            'status' => $employee->status->value,
            'updated_at' => $employee->updated_at?->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $employee->id);
    }

    private function rectification(RectificationRequest $rectification): void
    {
        if (! $rectification->wasChanged('applied_at') || $rectification->applied_at === null) {
            return;
        }
        $this->send('rectification.applied', (int) $rectification->organization_id, [
            'id' => $rectification->id,
            'employee_number' => $this->employeeNumber((int) $rectification->employee_id),
            'date' => $rectification->date->toDateString(),
            'applied_at' => $rectification->applied_at->utc()->format('Y-m-d\TH:i:s\Z'),
        ], (int) $rectification->employee_id);
    }

    private function holiday(Holiday $holiday): void
    {
        // Los oficiales precargados son globales (sin organización): no se avisan.
        if ($holiday->organization_id === null) {
            return;
        }
        $this->send('holiday.changed', (int) $holiday->organization_id, [
            'id' => $holiday->id,
            'date' => $holiday->date->toDateString(),
            'name' => $holiday->name,
            'kind' => $holiday->kind,
            'pending_confirmation' => (bool) $holiday->pending_confirmation,
            'active' => ! $holiday->trashed(),
        ]);
    }

    /**
     * Un aviso nunca interrumpe la operación del dominio que lo originó.
     */
    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function send(string $event, int $organizationId, array $data, ?int $employeeId = null): void
    {
        IntegrationEvents::dispatch($event, $organizationId, $data, $employeeId);
    }

    private function employeeNumber(int $employeeId): ?string
    {
        $number = Employee::query()->withoutGlobalScopes()->whereKey($employeeId)->value('employee_number');

        return $number !== null ? (string) $number : null;
    }
}
