<?php

namespace App\Domain\Reports\Builders;

use App\Domain\Reports\ReportParameters;
use App\Domain\Reports\Support\ReportFormat;
use App\Enums\WorkdayStatus;
use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Generator;

/**
 * «Lista semanal de asistencia para firma» (ficha 06): una hoja por
 * colaborador y semana (lunes a domingo) con entrada, salida a comer, regreso,
 * salida, tiempo trabajado, retardo, tiempo extra e incidencia del día.
 *
 * Toma las filas de AttendanceDays (mismo cálculo que Asistencias); aquí sólo
 * se acomodan para la hoja. Cada hoja lleva folio y un sello de integridad
 * (HMAC-SHA256 con la llave de integridad) sobre su contenido.
 */
final class WeeklySheets
{
    private const DAYS = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];

    private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    public function __construct(private readonly AttendanceDays $days) {}

    /**
     * El periodo se amplía a semanas completas (lunes a domingo).
     */
    public static function fullWeeks(ReportParameters $p): ReportParameters
    {
        return $p->withPeriod($p->from->startOfWeek(CarbonImmutable::MONDAY), $p->to->endOfWeek(CarbonImmutable::SUNDAY));
    }

    public function estimate(ReportParameters $p, User $user): int
    {
        return $this->days->estimate(self::fullWeeks($p), $user);
    }

    /**
     * Filas día por día (Excel, CSV y vista previa).
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(ReportParameters $p, User $user): Generator
    {
        $weeks = self::fullWeeks($p);
        foreach ($this->days->byEmployee($weeks, $user, true) as $row) {
            yield $this->day($row, $weeks->timezone);
        }
    }

    /**
     * Hojas completas (PDF): una por colaborador y semana.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function sheets(ReportParameters $p, User $user): Generator
    {
        $weeks = self::fullWeeks($p);
        $current = null;
        $buffer = [];
        foreach ($this->days->byEmployee($weeks, $user, true) as $row) {
            $key = $row['employee_id'].'|'.$row['_week_key'];
            if ($current !== null && $current !== $key) {
                yield $this->sheet($buffer, $weeks->timezone);
                $buffer = [];
            }
            $current = $key;
            $buffer[] = $row;
        }
        if ($buffer !== []) {
            yield $this->sheet($buffer, $weeks->timezone);
        }
    }

    /**
     * Folio de la hoja: LSA-<año ISO>-<semana ISO>-<número de colaborador>.
     */
    public static function folio(CarbonImmutable $weekStart, ?string $employeeNumber, int $employeeId): string
    {
        $number = trim((string) $employeeNumber);
        $number = $number === '' ? 'ID'.$employeeId : (ctype_digit($number) ? str_pad($number, 4, '0', STR_PAD_LEFT) : strtoupper($number));

        return sprintf('LSA-%d-%02d-%s', $weekStart->isoWeekYear, $weekStart->isoWeek, $number);
    }

    /**
     * Sello de integridad: HMAC-SHA256 del contenido canónico de la hoja.
     *
     * @param  array<string, mixed>  $content
     */
    public static function seal(array $content): string
    {
        $key = (string) config('integrity.chain_key');

        return hash_hmac('sha256', json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', $key);
    }

    /** Forma corta del sello para el pie: `2af6c…7b1e`. */
    public static function shortSeal(string $seal): string
    {
        return substr($seal, 0, 5).'…'.substr($seal, -4);
    }

    /**
     * «Semana del 23 al 29 de noviembre de 2026».
     */
    public static function weekLabel(CarbonImmutable $start): string
    {
        $end = $start->addDays(6);
        $month = fn (CarbonImmutable $d) => self::MONTHS[$d->month - 1];
        if ($start->month === $end->month) {
            return sprintf('Semana del %d al %d de %s de %d', $start->day, $end->day, $month($end), $end->year);
        }
        if ($start->year === $end->year) {
            return sprintf('Semana del %d de %s al %d de %s de %d', $start->day, $month($start), $end->day, $month($end), $end->year);
        }

        return sprintf('Semana del %d de %s de %d al %d de %s de %d', $start->day, $month($start), $start->year, $end->day, $month($end), $end->year);
    }

    /**
     * @param  array<string, mixed>  $row  fila de AttendanceDays
     * @return array<string, mixed>
     */
    private function day(array $row, string $tz): array
    {
        $date = CarbonImmutable::parse((string) $row['date']);
        $status = WorkdayStatus::tryFrom((string) $row['status']);
        $worked = (int) $row['worked_minutes'];
        $idle = in_array($status, [WorkdayStatus::RestDay, WorkdayStatus::Holiday, WorkdayStatus::Vacation, WorkdayStatus::Leave, WorkdayStatus::Future, WorkdayStatus::Unscheduled], true);

        return [
            'employee_id' => $row['employee_id'],
            'employee_number' => $row['employee_number'],
            'employee_name' => $row['employee_name'],
            'branch' => $row['branch'],
            'department' => $row['department'],
            'position' => $row['position'],
            'date' => $row['date'],
            'day_label' => self::DAYS[$date->dayOfWeekIso - 1].' '.$date->day,
            'clock_in' => $this->time($row['first_in'], $tz),
            'meal_out' => $this->time($row['meal_start'] ?? $row['break_start'], $tz),
            'meal_back' => $this->time($row['meal_end'] ?? $row['break_end'], $tz),
            'clock_out' => $this->time($row['last_out'], $tz),
            'worked_minutes' => $worked,
            'worked_label' => $idle && $worked === 0 ? '—' : ReportFormat::minutes($worked),
            'late_minutes' => (int) $row['late_minutes'],
            'extra_minutes' => (int) $row['extra_minutes'],
            'scheduled_minutes' => (int) $row['scheduled_minutes'],
            'absent' => (int) $row['_absent'],
            'incidence' => $this->incidence($status, $row, $worked),
            'status' => $row['status'],
            '_employee_key' => $row['_employee_key'],
            '_employee_label' => $row['_employee_label'],
            '_week_key' => $row['_week_key'],
            '_week_label' => $row['_week_label'],
        ];
    }

    /**
     * Incidencia del día con el vocabulario de la lista: asistió, falta,
     * descanso, festivo, incapacidad, permiso, vacaciones.
     *
     * @param  array<string, mixed>  $row
     */
    private function incidence(?WorkdayStatus $status, array $row, int $worked): string
    {
        $names = array_values(array_filter(array_map(fn ($i) => (string) ($i['name'] ?? ''), (array) ($row['_incidences'] ?? []))));
        // Permiso por hora aprobado: «Retardo justificado», «Salida anticipada justificada»…
        if (! empty($row['justification']) && ! empty($row['result_label'])) {
            return (string) $row['result_label'];
        }

        return match ($status) {
            WorkdayStatus::Present, WorkdayStatus::Late, WorkdayStatus::Incomplete => 'Asistió',
            WorkdayStatus::Absent => 'Falta',
            WorkdayStatus::RestDay => 'Descanso',
            WorkdayStatus::RestDayWorked => 'Descanso laborado',
            WorkdayStatus::Holiday => 'Festivo',
            WorkdayStatus::HolidayWorked => 'Festivo laborado',
            WorkdayStatus::Vacation => 'Vacaciones',
            WorkdayStatus::Leave => $names !== [] ? implode(', ', $names) : 'Permiso',
            WorkdayStatus::Unscheduled => $worked > 0 ? 'Asistió' : 'Sin horario',
            default => '—',
        };
    }

    private function time(mixed $iso, string $tz): string
    {
        return $iso ? CarbonImmutable::parse((string) $iso)->setTimezone($tz)->format('G:i') : '—';
    }

    /**
     * @param  list<array<string, mixed>>  $rows  filas de AttendanceDays de un colaborador en una semana
     * @return array<string, mixed>
     */
    private function sheet(array $rows, string $tz): array
    {
        $days = array_map(fn ($r) => $this->day($r, $tz), $rows);
        $first = $rows[0];
        $weekStart = CarbonImmutable::parse((string) $first['_week_key']);
        $employee = Employee::query()->withTrashed()->whereKey((int) $first['employee_id'])->first();
        $assignment = $employee?->assignmentOn($weekStart->addDays(6)->toDateString()) ?? $employee?->assignmentOn($weekStart->toDateString());
        $boss = null;
        if ($assignment !== null && $assignment->supervisor_employee_id !== null) {
            $supervisor = Employee::query()->withTrashed()->whereKey($assignment->supervisor_employee_id)->first();
            $bossAssignment = $supervisor?->assignmentOn($weekStart->addDays(6)->toDateString());
            $boss = trim(implode(' ', array_filter([$bossAssignment?->position?->name, $bossAssignment?->branch?->name]))) ?: $supervisor?->fullName();
        }

        $absences = array_sum(array_column($days, 'absent'));
        $totals = [
            'scheduled' => ReportFormat::minutes(array_sum(array_column($days, 'scheduled_minutes'))),
            'worked' => ReportFormat::minutes(array_sum(array_column($days, 'worked_minutes'))),
            'late' => array_sum(array_column($days, 'late_minutes')).' min',
            'extra' => ReportFormat::minutes(array_sum(array_column($days, 'extra_minutes'))),
            'absences' => $absences.' '.($absences === 1 ? 'falta' : 'faltas'),
        ];

        $folio = self::folio($weekStart, $first['employee_number'], (int) $first['employee_id']);
        $lines = array_map(fn ($d) => [$d['date'], $d['clock_in'], $d['meal_out'], $d['meal_back'], $d['clock_out'], $d['worked_label'], $d['late_minutes'], $d['extra_minutes'], $d['incidence']], $days);
        $seal = self::seal(['folio' => $folio, 'employee_id' => (int) $first['employee_id'], 'week' => $weekStart->toDateString(), 'days' => $lines, 'totals' => $totals]);

        return [
            'employee_id' => (int) $first['employee_id'],
            'employee_number' => (string) ($first['employee_number'] ?? ''),
            'employee_name' => (string) $first['employee_name'],
            'branch' => (string) ($first['branch'] ?? ''),
            'department' => (string) ($first['department'] ?? ''),
            'position' => (string) ($first['position'] ?? ''),
            'boss' => (string) ($boss ?? ''),
            'week_start' => $weekStart->toDateString(),
            'week_label' => self::weekLabel($weekStart),
            'days' => $days,
            'totals' => $totals,
            'folio' => $folio,
            'seal' => $seal,
            'short_seal' => self::shortSeal($seal),
        ];
    }
}
