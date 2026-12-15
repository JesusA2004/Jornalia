<?php

namespace App\Domain\Reports;

use App\Domain\Reports\Definition\ReportColumn as C;
use App\Domain\Reports\Definition\ReportDefinition;
use App\Domain\Reports\Definition\ReportGrouping;
use App\Domain\Reports\Noi\NoiConfig;
use App\Enums\ApprovalStatus;
use App\Enums\WorkdayStatus;

/**
 * Catálogo de reportes. Cada definición declara columnas, agrupación y
 * constructor de datos; el diseño de salida lo decide el ReportLayout
 * configurado (config/reports.php). Ver docs/reportes/REPORTES.md.
 */
final class ReportCatalog
{
    private const CATEGORIES = [
        'asistencia' => 'Asistencia',
        'tiempo' => 'Tiempo de trabajo',
        'ausencias' => 'Incidencias',
        'nomina' => 'Nómina',
        'legal' => 'Legal e integridad',
    ];

    /** Orden del índice de Reportes (captura f05). */
    private const ORDER = ['registro_asistencia', 'asistencia_detallada', 'entradas_salidas', 'lista_semanal', 'incidencias', 'horas_extra', 'noi_incidencias', 'inspeccion_laboral'];

    /** @var array<string, ReportDefinition>|null */
    private static ?array $cache = null;

    /**
     * @return array<string, ReportDefinition>
     */
    public static function definitions(bool $withNoi = true): array
    {
        if (self::$cache !== null) {
            // El layout NOI depende del ajuste de la organización activa: se rearma siempre.
            return $withNoi ? self::ordered(self::$cache + ['noi_incidencias' => self::noiDefinition()]) : self::$cache;
        }

        $byEmployee = [new ReportGrouping('_employee_key', '_employee_label', 'Subtotal')];
        $byEmployeeWeek = [
            new ReportGrouping('_employee_key', '_employee_label', 'Total colaborador'),
            new ReportGrouping('_week_key', '_week_label', 'Subtotal'),
        ];
        $emp = fn (bool $hoist = true) => [
            new C('employee_name', 'Colaborador', hoist: $hoist, width: 22),
            new C('employee_number', 'Número', hoist: $hoist, width: 9),
            new C('branch', 'Sucursal', hoist: $hoist, width: 13),
            new C('department', 'Departamento', hoist: $hoist, width: 13),
            new C('position', 'Puesto', hoist: $hoist, width: 13),
        ];
        $day = [
            new C('date', 'Fecha', 'date', width: 9),
            new C('weekday', 'Día', width: 8),
        ];
        $schedule = new C('schedule', 'Horario asignado', width: 13);
        $status = array_map(fn ($o) => $o, WorkdayStatus::options());
        $approval = ApprovalStatus::options();

        $detailed = [
            ...$emp(),
            ...$day,
            $schedule,
            new C('first_in', 'Entrada', 'time', width: 6),
            new C('last_out', 'Salida', 'time', width: 6),
            new C('break_start', 'Inicio descanso', 'time', width: 6.5),
            new C('break_end', 'Término descanso', 'time', width: 6.5),
            new C('meal_start', 'Inicio comida', 'time', width: 6.5),
            new C('meal_end', 'Término comida', 'time', width: 6.5),
            new C('worked_minutes', 'Tiempo efectivo', 'minutes', sum: true, width: 7.5),
            new C('ordinary_minutes', 'Ordinario', 'minutes', sum: true, width: 7.5),
            new C('extra_minutes', 'Tiempo extra', 'minutes', sum: true, width: 9),
            new C('late_minutes', 'Retardo', 'minutes', sum: true, width: 6.5),
            new C('early_leave_minutes', 'Salida anticipada', 'minutes', sum: true, width: 7.5),
            new C('incidence', 'Incidencia', width: 11),
            new C('omission', 'Omisión', width: 9),
            new C('status_label', 'Estado', width: 10),
            new C('punch_origin', 'Origen del marcaje', width: 12),
            new C('rectification', 'Rectificación', width: 12.5),
            new C('observations', 'Observaciones', width: 16),
        ];
        $punchCols = [
            ...$emp(false),
            new C('sequence', 'Secuencia', 'number', width: 8),
            new C('local_date', 'Fecha', 'date', width: 9),
            new C('server_time', 'Hora servidor', 'datetime', width: 14),
            new C('type_label', 'Tipo', width: 10),
            new C('recognized_time', 'Hora reconocida', 'datetime', width: 14),
            new C('origin_label', 'Origen del marcaje', width: 12),
            new C('auth_label', 'Autenticación', width: 11),
            new C('device', 'Dispositivo', width: 11),
            new C('status_label', 'Estado', width: 8),
            new C('location', 'Ubicación (precisión)', width: 15),
            new C('anomalies', 'Anomalías', width: 14),
            new C('hash', 'Hash', 'hash', width: 14),
        ];
        $overtimeCols = fn (array $minutes) => [
            ...$emp(),
            ...$day,
            new C('week_start', 'Semana (inicio)', 'date', width: 9),
            ...$minutes,
            new C('status_label', 'Estado', width: 9),
            new C('authorized_by', 'Autorizó', width: 14),
            new C('justification', 'Justificación', width: 20),
        ];

        /**
         * Catálogo declarativo; PHPStan valida cada entrada contra esta forma.
         *
         * @var array<string, array{
         *     title: string, description: string, category: key-of<self::CATEGORIES>, builder: string, columns: list<C>,
         *     groupings?: list<ReportGrouping>, options?: array<string, mixed>, landscape?: bool, paper?: string,
         *     status?: list<array{value: string, label: string}>, requires_employee?: bool, featured?: bool,
         *     max_days?: int, filters_extra?: list<string>
         * }> $defs
         */
        $defs = [
            'registro_asistencia' => [
                'title' => 'Registro de asistencia', 'category' => 'asistencia', 'builder' => 'record', 'max_days' => 92, 'landscape' => false,
                'description' => 'Tarjeta por colaborador: entradas, salidas, tiempo, saldo y retardo, con firma · PDF por lote',
                'options' => ['default' => 'last_month'], 'groupings' => $byEmployee,
                'columns' => [
                    ...$emp(),
                    new C('date_label', 'Fecha', width: 18), new C('punches', 'Entradas y salidas', width: 22), new C('status_label', 'Estado', width: 11),
                    new C('worked_minutes', 'Tiempo', 'minutes', sum: true, width: 7), new C('balance_minutes', 'Saldo', 'minutes', sum: true, width: 7),
                    new C('late_minutes', 'Retardo', 'minutes', sum: true, width: 7), new C('early_leave_minutes', 'Salida anticipada', 'minutes', sum: true, width: 8),
                ],
            ],
            'asistencia_detallada' => [
                'title' => 'Asistencias', 'category' => 'asistencia', 'builder' => 'days',
                'description' => 'Entradas, salidas y tiempo trabajado por día · equivale a «Hojas de asistencia»',
                'options' => ['events' => true], 'groupings' => $byEmployeeWeek, 'paper' => 'legal', 'columns' => $detailed, 'status' => $status,
            ],
            'entradas_salidas' => [
                'title' => 'Entradas y salidas del día', 'category' => 'asistencia', 'builder' => 'records', 'max_days' => 31, 'landscape' => false,
                'description' => 'Marcajes del día por hora: entrada, salida a comer, regreso, salida y puntualidad',
                'options' => ['query' => 'day_punches', 'default_days' => 1],
                'groupings' => [new ReportGrouping('_date_key', '_date_label', 'Subtotal', subtotals: false)],
                'columns' => [
                    new C('employee_name', 'Colaborador', width: 22), new C('employee_number', 'Número', width: 8), new C('branch', 'Sucursal', width: 13),
                    new C('time', 'Hora', 'time', width: 7), new C('punch_type', 'Tipo de marcaje', width: 12), new C('origin', 'Origen', width: 10),
                    new C('punctuality', 'Puntualidad', width: 14),
                ],
            ],
            'lista_semanal' => [
                'title' => 'Lista semanal para firma', 'category' => 'asistencia', 'builder' => 'weekly', 'max_days' => 92,
                'description' => 'Tarjeta de asistencia por colaborador, con leyenda de conformidad y firma · PDF por lote',
                'options' => ['default' => 'last_week'], 'groupings' => $byEmployeeWeek,
                'columns' => [
                    ...$emp(),
                    new C('day_label', 'Día', width: 7), new C('clock_in', 'Entrada', width: 7), new C('meal_out', 'Salida a comer', width: 8),
                    new C('meal_back', 'Regreso', width: 7), new C('clock_out', 'Salida', width: 7),
                    new C('worked_minutes', 'Trabajado', 'minutes', sum: true, width: 8), new C('late_minutes', 'Retardo', 'minutes', sum: true, width: 7),
                    new C('extra_minutes', 'T. extra', 'minutes', sum: true, width: 7), new C('incidence', 'Incidencia', width: 12),
                ],
            ],
            'incidencias' => [
                'title' => 'Incidencias', 'category' => 'ausencias', 'builder' => 'days',
                'description' => 'Incapacidades, permisos, faltas, retardos, omisiones y vacaciones, con su evidencia',
                'options' => ['filter' => 'incidence', 'events' => true], 'groupings' => $byEmployee,
                'columns' => [...$emp(), ...$day, $schedule, new C('first_in', 'Entrada', 'time', width: 7), new C('last_out', 'Salida', 'time', width: 7),
                    new C('late_minutes', 'Retardo', 'minutes', sum: true, width: 7), new C('early_leave_minutes', 'Salida anticipada', 'minutes', sum: true, width: 7.5),
                    new C('incidence', 'Incidencia', width: 12), new C('evidence', 'Evidencia', width: 9), new C('omission', 'Omisión', width: 10), new C('status_label', 'Estado', width: 10),
                    new C('rectification', 'Rectificación', width: 12), new C('observations', 'Observaciones', width: 16)],
            ],
            'horas_extra' => [
                'title' => 'Horas extra', 'category' => 'tiempo', 'builder' => 'overtime', 'status' => $approval,
                'description' => 'Tiempo extra por semana: dobles, triples y autorizado',
                'options' => ['only' => 'all'], 'groupings' => $byEmployee,
                'columns' => $overtimeCols([
                    new C('recorded_excess_minutes', 'Tiempo extra registrado', 'minutes', sum: true), new C('double_minutes', 'Dobles', 'minutes', sum: true),
                    new C('triple_minutes', 'Triples', 'minutes', sum: true), new C('over_limit_minutes', 'Sobre límite', 'minutes', sum: true),
                    new C('authorized_minutes', 'Autorizado', 'minutes', sum: true), new C('justified_minutes', 'Justificado', 'minutes', sum: true),
                    new C('pending_minutes', 'Pendiente', 'minutes', sum: true),
                ]),
            ],
            'inspeccion_laboral' => [
                'title' => 'Reporte para inspección laboral', 'category' => 'legal', 'builder' => 'records', 'paper' => 'legal', 'featured' => true,
                'description' => 'Registro original de marcajes con verificación de integridad, para la autoridad',
                'options' => ['query' => 'punches', 'integrity' => true],
                'columns' => [...$punchCols, new C('previous_hash', 'Hash anterior', 'hash', width: 14)],
            ],
        ];

        $out = [];
        foreach ($defs as $key => $d) {
            // Filtros comunes a todos los reportes (ficha 05).
            $filters = ['branch', 'department', 'position', 'group', 'region', 'employee', 'employees', 'employee_status'];
            if (! empty($d['status'])) {
                $filters[] = 'status';
            }
            $out[$key] = new ReportDefinition(
                key: $key,
                title: $d['title'],
                description: $d['description'],
                category: $d['category'],
                categoryLabel: self::CATEGORIES[$d['category']],
                builder: $d['builder'],
                columns: $d['columns'],
                groupings: $d['groupings'] ?? [],
                options: $d['options'] ?? [],
                landscape: $d['landscape'] ?? true,
                paper: $d['paper'] ?? 'letter',
                statusOptions: $d['status'] ?? [],
                requiresEmployee: $d['requires_employee'] ?? false,
                featured: $d['featured'] ?? false,
                maxDays: $d['max_days'] ?? null,
                filters: [...$filters, ...($d['filters_extra'] ?? [])],
            );
        }

        self::$cache = $out;

        return $withNoi ? self::ordered($out + ['noi_incidencias' => self::noiDefinition()]) : $out;
    }

    /**
     * @param  array<string, ReportDefinition>  $defs
     * @return array<string, ReportDefinition>
     */
    private static function ordered(array $defs): array
    {
        $out = [];
        foreach (self::ORDER as $key) {
            if (isset($defs[$key])) {
                $out[$key] = $defs[$key];
            }
        }

        return $out + $defs;
    }

    private static function noiDefinition(): ReportDefinition
    {
        return new ReportDefinition(
            key: 'noi_incidencias',
            title: 'Nómina NOI',
            description: 'Archivo de faltas, incidencias y horas extra para NOI',
            category: 'nomina',
            categoryLabel: self::CATEGORIES['nomina'],
            builder: 'noi',
            columns: self::noiColumns(),
            landscape: false,
        );
    }

    /**
     * Columnas del layout NOI según la configuración vigente.
     *
     * @return list<C>
     */
    private static function noiColumns(): array
    {
        return array_map(fn (array $c) => new C(
            $c['key'],
            $c['label'],
            match ($c['key']) {
                'date' => 'date',
                'quantity' => 'decimal',
                default => 'text',
            },
            width: match ($c['key']) {
                'employee_name' => 22,
                'concept_name', 'concept_code' => 18,
                default => 11,
            },
        ), NoiConfig::current()['columns']);
    }

    /** Olvida el catálogo en memoria (p. ej. tras cambiar el layout NOI). */
    public static function flush(): void
    {
        self::$cache = null;
    }

    /**
     * Forma serializable de todo el catálogo (compatibilidad con la UI).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return array_map(fn (ReportDefinition $d) => $d->toArray(), self::definitions());
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        // Las llaves no dependen de la configuración: no se arma el layout NOI.
        self::definitions(withNoi: false);

        return [...array_keys(self::$cache ?? []), 'noi_incidencias'];
    }

    /**
     * Definición de un reporte por clave, o null si no existe.
     */
    public static function definition(string $key): ?ReportDefinition
    {
        return self::definitions()[$key] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function find(string $key): ?array
    {
        return self::definition($key)?->toArray();
    }
}
