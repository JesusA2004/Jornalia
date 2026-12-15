<?php

namespace App\Domain\Reports\Builders;

use App\Domain\Reports\ReportParameters;
use App\Domain\Reports\Support\ReportFormat;
use App\Enums\PunchType;
use App\Enums\WorkdayStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Generator;

/**
 * «Registro de asistencia»: tarjeta por colaborador y periodo con el formato
 * del registro que RH firmaba con el sistema anterior (TimeWork). Por día:
 * pares entrada/salida, estado, tiempo trabajado, saldo contra la jornada
 * esperada, retardo y salida anticipada.
 *
 * Toma las filas de AttendanceDays (mismo cálculo que Asistencias: jornada,
 * tolerancia y retardo los define WorkdayCalculator); aquí sólo se acomodan.
 * Saldo = tiempo trabajado − jornada programada, sólo en días con asistencia
 * (las faltas se cuentan aparte). Una omisión de checada NO se completa: se
 * muestra la entrada sin salida y el saldo refleja sólo lo registrado.
 */
final class AttendanceRecords
{
    private const DAYS = ['lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];

    private const DAYS_SHORT = ['lun.', 'mar.', 'mié.', 'jue.', 'vie.', 'sáb.', 'dom.'];

    private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    private const MONTHS_SHORT = ['ene.', 'feb.', 'mar.', 'abr.', 'may.', 'jun.', 'jul.', 'ago.', 'sep.', 'oct.', 'nov.', 'dic.'];

    private const ENTRY = [PunchType::ClockIn, PunchType::BreakEnd];

    public function __construct(private readonly AttendanceDays $days) {}

    public function estimate(ReportParameters $p, User $user): int
    {
        return $this->days->estimate($p, $user);
    }

    /** «domingo 1 noviembre 2026». */
    public static function longDate(CarbonImmutable $d): string
    {
        return self::DAYS[$d->dayOfWeekIso - 1].' '.$d->day.' '.self::MONTHS[$d->month - 1].' '.$d->year;
    }

    /** «jue. 5 nov. 26». */
    public static function shortDate(CarbonImmutable $d): string
    {
        return self::DAYS_SHORT[$d->dayOfWeekIso - 1].' '.$d->day.' '.self::MONTHS_SHORT[$d->month - 1].' '.$d->format('y');
    }

    /**
     * Filas día por día (Excel, CSV y vista previa).
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(ReportParameters $p, User $user): Generator
    {
        foreach ($this->days->byEmployee($p, $user, true) as $row) {
            $day = $this->day($row, $p->timezone);
            yield [
                'employee_id' => $row['employee_id'],
                'employee_number' => $row['employee_number'],
                'employee_name' => $row['employee_name'],
                'branch' => $row['branch'],
                'department' => $row['department'],
                'position' => $row['position'],
                'date' => $row['date'],
                'date_label' => $day['long'],
                'punches' => implode(', ', array_map(fn ($pair) => trim($pair[0].' – '.$pair[1], ' –'), $day['pairs'])),
                'status_label' => $day['status'],
                'worked_minutes' => $day['worked'],
                'balance_minutes' => $day['balance'] ?? 0,
                'late_minutes' => $day['late'],
                'early_leave_minutes' => $day['early'],
                '_employee_key' => $row['_employee_key'],
                '_employee_label' => $row['_employee_label'],
            ];
        }
    }

    /**
     * Tarjetas completas (PDF): una por colaborador con todos los días del periodo.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function records(ReportParameters $p, User $user): Generator
    {
        $buffer = [];
        foreach ($this->days->byEmployee($p, $user, true) as $row) {
            if ($buffer !== [] && $buffer[0]['employee_id'] !== $row['employee_id']) {
                yield $this->record($buffer, $p->timezone);
                $buffer = [];
            }
            $buffer[] = $row;
        }
        if ($buffer !== []) {
            yield $this->record($buffer, $p->timezone);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows  filas de AttendanceDays de un colaborador
     * @return array<string, mixed>
     */
    private function record(array $rows, string $tz): array
    {
        $days = array_map(fn ($r) => $this->day($r, $tz), $rows);
        $last = $rows[count($rows) - 1];
        $worked = array_sum(array_column($days, 'worked'));
        $balance = array_sum(array_map(fn ($d) => (int) ($d['balance'] ?? 0), $days));
        $absences = array_sum(array_column($rows, '_absent'));
        $attended = array_sum(array_column($rows, '_attended'));
        $lates = count(array_filter($days, fn ($d) => $d['late'] > 0));
        $base = $attended + $absences;
        $number = trim((string) ($last['employee_number'] ?? ''));
        $name = (string) $last['employee_name'];

        return [
            'employee_id' => (int) $last['employee_id'],
            'title' => $number !== '' ? $number.'. '.$name : $name,
            'employee_name' => $name,
            'branch' => (string) ($last['branch'] ?? ''),
            'department' => (string) ($last['department'] ?? ''),
            'position' => (string) ($last['position'] ?? ''),
            'subdepartment' => (string) ($last['_subdepartment'] ?? ''),
            'days' => $days,
            'totals' => [
                'worked' => ReportFormat::minutes($worked),
                'worked_decimal' => ReportFormat::hoursDecimal($worked),
                'balance' => ReportFormat::minutes($balance),
                'balance_decimal' => ReportFormat::hoursDecimal($balance),
                'absences' => $absences,
                'lates' => $lates,
                // Porcentaje entero, redondeo al más cercano con aritmética entera.
                'attendance' => ($base > 0 ? intdiv($attended * 100 + intdiv($base, 2), $base) : 0).'%',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $row  fila de AttendanceDays
     * @return array{date: string, short: string, long: string, pairs: list<array{0: string, 1: string}>, status: string, worked: int, worked_label: string, balance: int|null, balance_label: string, late: int, late_label: string, early: int, early_label: string}
     */
    private function day(array $row, string $tz): array
    {
        $date = CarbonImmutable::parse((string) $row['date']);
        $status = WorkdayStatus::tryFrom((string) $row['status']);
        $pairs = $this->pairs((array) ($row['_punches'] ?? []), $tz);
        $worked = (int) $row['worked_minutes'];
        $attended = (int) $row['_attended'] === 1 || ($status === WorkdayStatus::Unscheduled && ($worked > 0 || $pairs !== []));
        $balance = $attended ? $worked - (int) $row['scheduled_minutes'] : null;
        $late = (int) $row['late_minutes'];
        $early = (int) $row['early_leave_minutes'];

        return [
            'date' => (string) $row['date'],
            'short' => self::shortDate($date),
            'long' => self::longDate($date),
            'pairs' => $pairs,
            'status' => $this->status($status, $row, $attended),
            'worked' => $worked,
            'worked_label' => $worked > 0 ? ReportFormat::minutes($worked) : '',
            'balance' => $balance,
            'balance_label' => $balance === null ? '' : ReportFormat::minutes($balance),
            'late' => $late,
            'late_label' => $late > 0 ? ReportFormat::minutes($late) : '',
            'early' => $early,
            'early_label' => $early > 0 ? ReportFormat::minutes($early) : '',
        ];
    }

    /**
     * Pares entrada/salida en el orden registrado («8:48 am», «2:12 pm»).
     * Entrada = entrada o regreso de pausa; salida = inicio de pausa o salida.
     * Un marcaje sin pareja se deja solo: nada se completa.
     *
     * @param  list<array{type: string, at: string|null}>  $punches
     * @return list<array{0: string, 1: string}>
     */
    private function pairs(array $punches, string $tz): array
    {
        $pairs = [];
        $open = null;
        foreach ($punches as $punch) {
            $type = PunchType::tryFrom($punch['type']);
            if ($type === null || $punch['at'] === null) {
                continue;
            }
            $time = CarbonImmutable::parse($punch['at'])->setTimezone($tz)->format('g:i a');
            if (in_array($type, self::ENTRY, true)) {
                if ($open !== null) {
                    $pairs[] = [$open, ''];
                }
                $open = $time;
            } else {
                $pairs[] = [$open ?? '', $time];
                $open = null;
            }
        }
        if ($open !== null) {
            $pairs[] = [$open, ''];
        }

        return $pairs;
    }

    /**
     * Estado del día con el vocabulario del registro: Asistido, Falta,
     * Descanso, Inhábil, Vacaciones, permisos/incapacidad y omisión de checada.
     *
     * @param  array<string, mixed>  $row
     */
    private function status(?WorkdayStatus $status, array $row, bool $attended): string
    {
        $names = array_values(array_filter(array_map(fn ($i) => (string) ($i['name'] ?? ''), (array) ($row['_incidences'] ?? []))));

        return match ($status) {
            WorkdayStatus::Present, WorkdayStatus::Late => 'Asistido',
            WorkdayStatus::Incomplete => 'Omisión de checada',
            WorkdayStatus::Absent => 'Falta',
            WorkdayStatus::RestDay => 'Descanso',
            WorkdayStatus::RestDayWorked => 'Descanso laborado',
            WorkdayStatus::Holiday => 'Inhábil',
            WorkdayStatus::HolidayWorked => 'Inhábil laborado',
            WorkdayStatus::Vacation => 'Vacaciones',
            WorkdayStatus::Leave => $names !== [] ? implode(', ', $names) : 'Permiso',
            WorkdayStatus::Unscheduled => $attended ? 'Asistido' : 'Descanso',
            default => '',
        };
    }
}
