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
        'ausencias' => 'Incidencias y ausencias',
        'nomina' => 'Nómina',
    ];

    /** @var array<string, ReportDefinition>|null */
    private static ?array $cache = null;

    /**
     * @return array<string, ReportDefinition>
     */
    public static function definitions(bool $withNoi = true): array
    {
        if (self::$cache !== null) {
            // El layout NOI depende del ajuste de la organización activa: se rearma siempre.
            return $withNoi ? self::$cache + ['noi_incidencias' => self::noiDefinition()] : self::$cache;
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
            // ── Asistencia ──────────────────────────────────────────
            'asistencia_detallada' => [
                'title' => 'Reporte detallado de asistencia', 'category' => 'asistencia', 'builder' => 'days',
                'description' => 'Día por día: horario, marcajes, descansos, tiempos, incidencias, omisiones y rectificaciones.',
                'options' => ['events' => true], 'groupings' => $byEmployeeWeek, 'paper' => 'legal', 'columns' => $detailed, 'status' => $status,
            ],
            'asistencia_diaria' => [
                'title' => 'Asistencia diaria', 'category' => 'asistencia', 'builder' => 'days', 'max_days' => 31,
                'description' => 'Todo el personal por fecha, incluidos descansos, vacaciones y festivos.',
                'options' => ['events' => true, 'order' => 'date'], 'groupings' => [new ReportGrouping('_date_key', '_date_label', 'Total del día')], 'status' => $status,
                'columns' => [
                    new C('employee_name', 'Colaborador', width: 20), new C('employee_number', 'Número', width: 8), new C('branch', 'Sucursal', width: 12),
                    $schedule, new C('first_in', 'Entrada', 'time', width: 6), new C('last_out', 'Salida', 'time', width: 6),
                    new C('break_start', 'Inicio descanso', 'time', width: 6.5), new C('break_end', 'Término descanso', 'time', width: 6.5),
                    new C('worked_minutes', 'Tiempo efectivo', 'minutes', sum: true, width: 7.5), new C('extra_minutes', 'Tiempo extra', 'minutes', sum: true, width: 7.5),
                    new C('late_minutes', 'Retardo', 'minutes', sum: true, width: 6.5), new C('early_leave_minutes', 'Salida anticipada', 'minutes', sum: true, width: 7.5),
                    new C('incidence', 'Incidencia', width: 10), new C('omission', 'Omisión', width: 9), new C('status_label', 'Estado', width: 10),
                    new C('punch_origin', 'Origen del marcaje', width: 12),
                ],
            ],
            'retardos' => [
                'title' => 'Retardos', 'category' => 'asistencia', 'builder' => 'days',
                'description' => 'Entradas posteriores a la tolerancia del horario.',
                'options' => ['filter' => 'late'], 'groupings' => $byEmployee,
                'columns' => [...$emp(), ...$day, $schedule, new C('first_in', 'Entrada', 'time', width: 7), new C('late_minutes', 'Retardo', 'minutes', sum: true),
                    new C('incidence', 'Incidencia', width: 12), new C('rectification', 'Rectificación', width: 12), new C('observations', 'Observaciones', width: 16)],
            ],
            'faltas' => [
                'title' => 'Faltas', 'category' => 'asistencia', 'builder' => 'days',
                'description' => 'Días programados sin marcaje ni justificación aprobada.',
                'options' => ['filter' => 'absent'], 'groupings' => $byEmployee,
                'columns' => [...$emp(), ...$day, $schedule, new C('scheduled_minutes', 'Jornada programada', 'minutes', sum: true),
                    new C('rectification', 'Rectificación', width: 14), new C('observations', 'Observaciones', width: 18)],
            ],
            'omisiones' => [
                'title' => 'Omisiones de checada', 'category' => 'asistencia', 'builder' => 'days',
                'description' => 'Días sin entrada o sin salida; permanecen hasta una rectificación firmada.',
                'options' => ['filter' => 'omission', 'events' => true], 'groupings' => $byEmployee,
                'columns' => [...$emp(), ...$day, $schedule, new C('first_in', 'Entrada', 'time', width: 7), new C('last_out', 'Salida', 'time', width: 7),
                    new C('omission', 'Omisión', width: 11), new C('status_label', 'Estado', width: 10), new C('punch_origin', 'Origen del marcaje', width: 12),
                    new C('rectification', 'Rectificación', width: 13), new C('observations', 'Observaciones', width: 16)],
            ],

            // ── Tiempo de trabajo ───────────────────────────────────
            'horas_extra' => [
                'title' => 'Horas extraordinarias', 'category' => 'tiempo', 'builder' => 'overtime', 'status' => $approval,
                'description' => 'Tiempo extra registrado, autorizado, dobles, triples y sobre límite legal (cálculo semanal).',
                'options' => ['only' => 'all'], 'groupings' => $byEmployee,
                'columns' => $overtimeCols([
                    new C('recorded_excess_minutes', 'Tiempo extra registrado', 'minutes', sum: true), new C('double_minutes', 'Dobles', 'minutes', sum: true),
                    new C('triple_minutes', 'Triples', 'minutes', sum: true), new C('over_limit_minutes', 'Sobre límite', 'minutes', sum: true),
                    new C('authorized_minutes', 'Autorizado', 'minutes', sum: true), new C('justified_minutes', 'Justificado', 'minutes', sum: true),
                    new C('pending_minutes', 'Pendiente', 'minutes', sum: true),
                ]),
            ],

            // ── Incidencias y ausencias ─────────────────────────────
            'incidencias' => [
                'title' => 'Incidencias', 'category' => 'ausencias', 'builder' => 'records', 'status' => $approval,
                'description' => 'Permisos, incapacidades y demás incidencias con su resolución.',
                'options' => ['query' => 'incidences'], 'groupings' => $byEmployee,
                'columns' => [...$emp(), new C('folio', 'Folio', width: 8), new C('type_name', 'Tipo', width: 14), new C('starts_on', 'Inicio', 'date'),
                    new C('ends_on', 'Fin', 'date'), new C('days', 'Días', 'number', sum: true, width: 6), new C('source_label', 'Registró', width: 10),
                    new C('status_label', 'Estado', width: 9), new C('reviewed_by', 'Resolvió', width: 13), new C('evidence', 'Evidencia', width: 11), new C('reason', 'Motivo', width: 20)],
            ],
            'vacaciones' => [
                'title' => 'Vacaciones', 'category' => 'ausencias', 'builder' => 'records', 'status' => $approval, 'landscape' => false,
                'description' => 'Solicitudes de vacaciones con días, año de servicio y resolución.',
                'options' => ['query' => 'vacations'], 'groupings' => $byEmployee,
                'columns' => [...$emp(), new C('starts_on', 'Inicio', 'date'), new C('ends_on', 'Fin', 'date'), new C('days', 'Días', 'number', sum: true),
                    new C('service_year', 'Año de servicio', 'number'), new C('status_label', 'Estado'), new C('reviewed_by', 'Resolvió', width: 18)],
            ],
        ];

        $out = [];
        foreach ($defs as $key => $d) {
            $filters = ['branch', 'department', 'position', 'region', 'employee'];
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

        return $withNoi ? $out + ['noi_incidencias' => self::noiDefinition()] : $out;
    }

    private static function noiDefinition(): ReportDefinition
    {
        return new ReportDefinition(
            key: 'noi_incidencias',
            title: 'Exportación para NOI',
            description: 'Faltas, incidencias y horas extra autorizadas en el layout configurado para NOI.',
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
