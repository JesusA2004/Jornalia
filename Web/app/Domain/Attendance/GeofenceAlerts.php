<?php

namespace App\Domain\Attendance;

use App\Domain\Scheduling\ScheduleResolver;
use App\Domain\Security\AccessScope;
use App\Enums\AlertSeverity;
use App\Models\Branch;
use App\Models\ComplianceAlert;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\Punch;
use App\Models\User;
use App\Notifications\GeofenceAlertNotification;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\PermissionRegistrar;

/**
 * Entrada o salida fuera de la geocerca de la sucursal (decisión del dueño, dic-2026):
 * el marcaje se acepta y queda en revisión; aquí sólo se avisa.
 *
 *  - Abre o actualiza la alerta del día `outside_geofence` en Cumplimiento.
 *  - Notifica (bandeja, push y correo) a los usuarios activos de la organización con
 *    el permiso `alerts.geofence` y alcance sobre el colaborador (AccessScope). El
 *    propio colaborador nunca recibe el aviso de su marcaje.
 */
final class GeofenceAlerts
{
    public const RULE = 'outside_geofence';

    public const PERMISSION = 'alerts.geofence';

    public function __construct(
        private readonly CurrentOrganization $current,
        private readonly AccessScope $scope,
        private readonly ScheduleResolver $schedules,
    ) {}

    /**
     * @return int destinatarios notificados
     */
    public function raise(Punch $punch, Employee $employee): int
    {
        if (! in_array($punch->type, PunchRecorder::GEOFENCED_TYPES, true)) {
            return 0;
        }

        $organization = Organization::query()->find($punch->organization_id);
        if ($organization === null) {
            return 0;
        }

        return $this->current->runAs($organization, function () use ($punch, $employee, $organization) {
            $assignment = $employee->assignmentOn($punch->local_date->toDateString());
            $branch = $assignment?->branch_id ? Branch::query()->find($assignment->branch_id) : null;
            $tz = $this->schedules->timezoneFor($employee, $assignment);
            $localTime = EffectiveTimeline::punchTime($punch)->setTimezone($tz)->format('H:i');

            $this->openAlert($punch, $branch, $localTime);

            $notification = new GeofenceAlertNotification(
                punchUuid: $punch->uuid,
                employeeId: $employee->id,
                employeeName: $employee->fullName(),
                typeLabel: $punch->type->label(),
                localTime: $localTime,
                branchName: $branch->name ?? 'Sin sucursal',
                distanceMeters: $punch->distance_meters !== null ? (int) $punch->distance_meters : null,
                capturedOffline: (bool) $punch->captured_offline,
            );

            $sent = 0;
            foreach ($this->recipients($organization, $employee) as $user) {
                $user->notify((clone $notification)->forOrganization($organization->id));
                $sent++;
            }

            return $sent;
        });
    }

    /**
     * Usuarios activos con el permiso y alcance sobre el colaborador.
     *
     * @return Collection<int, User>
     */
    public function recipients(Organization $organization, Employee $employee): Collection
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($organization->id);

        try {
            return $organization->users()
                ->wherePivot('status', 'active')
                ->get()
                ->filter(function (User $user) use ($employee) {
                    if ($user->id === $employee->user_id || $user->is_super_admin) {
                        return false;
                    }
                    $user->unsetRelation('roles')->unsetRelation('permissions');
                    try {
                        if (! $user->hasPermissionTo(self::PERMISSION)) {
                            return false;
                        }
                    } catch (PermissionDoesNotExist) {
                        return false;
                    }

                    return $this->scope->canAccessEmployee($user, $employee);
                })
                ->values();
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }

    private function openAlert(Punch $punch, ?Branch $branch, string $localTime): ComplianceAlert
    {
        $entry = [
            'punch_uuid' => $punch->uuid,
            'type' => $punch->type->value,
            'time' => $localTime,
            'distance_meters' => $punch->distance_meters !== null ? (int) $punch->distance_meters : null,
            'geofence_id' => $punch->geofence_id,
            'branch' => $branch?->name,
            'captured_offline' => (bool) $punch->captured_offline,
        ];

        $alert = ComplianceAlert::query()
            ->withoutGlobalScopes()
            ->where('employee_id', $punch->employee_id)
            ->whereDate('date', $punch->local_date)
            ->where('rule_code', self::RULE)
            ->first();

        $data = (array) ($alert->data ?? []);
        $entries = array_values(array_filter((array) ($data['punches'] ?? []), fn ($e) => ($e['punch_uuid'] ?? null) !== $punch->uuid));
        $entries[] = $entry;

        $labels = array_map(
            fn (array $e) => ($e['type'] === 'clock_in' ? 'Entrada' : 'Salida').' '.$e['time'].(isset($e['distance_meters']) ? ' a '.GeofenceAlertNotification::distance((int) $e['distance_meters']) : ''),
            $entries,
        );
        $attributes = [
            'severity' => AlertSeverity::Warning,
            'message' => Str::limit('Marcaje fuera de geocerca de '.($branch->name ?? 'la sucursal').': '.implode('; ', $labels).'.', 250),
            'legal_basis' => 'Política de asistencia: entrada y salida en sucursal',
            'data' => ['punches' => $entries],
        ];

        if ($alert === null) {
            return ComplianceAlert::query()->create([
                'organization_id' => $punch->organization_id,
                'employee_id' => $punch->employee_id,
                'date' => $punch->local_date->toDateString(),
                'rule_code' => self::RULE,
                'status' => 'open',
                ...$attributes,
            ]);
        }

        $alert->fill($attributes);
        if ($alert->status === 'resolved') {
            $alert->fill(['status' => 'open', 'resolved_at' => null, 'resolved_by' => null, 'resolution_note' => null]);
        }
        $alert->save();

        return $alert;
    }
}
