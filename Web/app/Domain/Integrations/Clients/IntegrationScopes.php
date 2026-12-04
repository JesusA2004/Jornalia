<?php

namespace App\Domain\Integrations\Clients;

/**
 * Catálogo de permisos (scopes) de la API de integración y eventos de webhook.
 *
 * Cada scope exige además un permiso del usuario responsable del cliente: el token
 * nunca puede más que la persona que responde por él (separación de funciones).
 * Ningún scope permite crear, editar ni borrar marcajes, ni aprobar o aplicar nada.
 */
final class IntegrationScopes
{
    /**
     * @var array<string, array{label:string, group:string, permission:string, write:bool, sensitive:bool}>
     */
    public const SCOPES = [
        'employees:read' => ['label' => 'Consultar colaboradores', 'group' => 'employees', 'permission' => 'employees.view', 'write' => false, 'sensitive' => false],
        'employees:sensitive' => ['label' => 'CURP, RFC y NSS (se audita)', 'group' => 'employees', 'permission' => 'employees.view_sensitive', 'write' => false, 'sensitive' => true],
        'employees:write' => ['label' => 'Altas, cambios y bajas lógicas', 'group' => 'employees', 'permission' => 'employees.create', 'write' => true, 'sensitive' => false],
        'catalogs:read' => ['label' => 'Sucursales, departamentos, puestos y horarios', 'group' => 'catalogs', 'permission' => 'employees.view', 'write' => false, 'sensitive' => false],
        'attendance:read' => ['label' => 'Jornadas calculadas y resumen', 'group' => 'attendance', 'permission' => 'punches.view', 'write' => false, 'sensitive' => false],
        'punches:read' => ['label' => 'Marcajes originales (sólo lectura)', 'group' => 'attendance', 'permission' => 'punches.view', 'write' => false, 'sensitive' => false],
        'incidences:read' => ['label' => 'Consultar incidencias', 'group' => 'incidences', 'permission' => 'incidences.view', 'write' => false, 'sensitive' => false],
        'incidences:write' => ['label' => 'Registrar incidencias (quedan por autorizar)', 'group' => 'incidences', 'permission' => 'incidences.create', 'write' => true, 'sensitive' => false],
        'holidays:read' => ['label' => 'Días festivos', 'group' => 'calendar', 'permission' => 'calendar.view', 'write' => false, 'sensitive' => false],
        'vacations:read' => ['label' => 'Saldos y solicitudes de vacaciones', 'group' => 'calendar', 'permission' => 'vacations.view', 'write' => false, 'sensitive' => false],
        'payroll:read' => ['label' => 'Exportación NOI', 'group' => 'payroll', 'permission' => 'reports.export', 'write' => false, 'sensitive' => false],
    ];

    /** @var array<string, string> */
    public const GROUPS = [
        'employees' => 'Colaboradores',
        'catalogs' => 'Catálogos',
        'attendance' => 'Asistencia',
        'incidences' => 'Incidencias',
        'calendar' => 'Calendario y vacaciones',
        'payroll' => 'Nómina',
    ];

    /**
     * Permisos adicionales por acción de escritura (se validan al ejecutar cada registro).
     *
     * @var array<string, string>
     */
    public const EMPLOYEE_WRITE_PERMISSIONS = [
        'create' => 'employees.create',
        'update' => 'employees.update',
        'terminate' => 'employees.terminate',
    ];

    /** @var array<string, string> */
    public const WEBHOOK_EVENTS = [
        'punch.recorded' => 'Marcaje registrado',
        'incidence.approved' => 'Incidencia aprobada',
        'incidence.cancelled' => 'Incidencia cancelada',
        'employee.updated' => 'Colaborador dado de alta o modificado',
        'rectification.applied' => 'Rectificación aplicada',
        'holiday.changed' => 'Día festivo agregado o modificado',
    ];

    /**
     * Scope que debe tener el cliente para recibir cada evento.
     *
     * @var array<string, string>
     */
    public const EVENT_SCOPES = [
        'punch.recorded' => 'punches:read',
        'incidence.approved' => 'incidences:read',
        'incidence.cancelled' => 'incidences:read',
        'employee.updated' => 'employees:read',
        'rectification.applied' => 'attendance:read',
        'holiday.changed' => 'holidays:read',
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(self::SCOPES);
    }

    public static function permissionFor(string $scope): ?string
    {
        return self::SCOPES[$scope]['permission'] ?? null;
    }

    public static function isWrite(string $scope): bool
    {
        return self::SCOPES[$scope]['write'] ?? false;
    }

    /**
     * Opciones agrupadas para la pantalla de alta.
     *
     * @return list<array{group:string, label:string, scopes:list<array{value:string, label:string, write:bool, sensitive:bool}>}>
     */
    public static function grouped(): array
    {
        $out = [];
        foreach (self::GROUPS as $group => $label) {
            $items = [];
            foreach (self::SCOPES as $scope => $def) {
                if ($def['group'] === $group) {
                    $items[] = ['value' => $scope, 'label' => $def['label'], 'write' => $def['write'], 'sensitive' => $def['sensitive']];
                }
            }
            $out[] = ['group' => $group, 'label' => $label, 'scopes' => $items];
        }

        return $out;
    }
}
