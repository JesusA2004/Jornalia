<?php

namespace App\Domain\Attendance;

use App\Domain\Scheduling\ScheduleResolver;
use App\Enums\WorkdayStatus;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\Schedule;
use App\Models\ScheduleSegment;
use App\Models\WorkdaySummary;
use Carbon\CarbonImmutable;

/**
 * Asistencias › Por colaborador (ficha 04 de RH; equivale a «Registros» de Time).
 *
 * Hoja por día de un colaborador en un periodo, calculada SÓLO a partir de la
 * jornada (WorkdaySummary / WorkdayCalculator) y de los eventos reconocidos
 * (EffectiveTimeline). No crea, completa ni modifica marcajes.
 *
 * Definiciones (minutos enteros):
 *  - A laborar: minutos programados del día laborable (sin descanso/festivo,
 *    ni días justificados por permiso, incapacidad o vacaciones).
 *  - Asistido: tiempo trabajado reconocido dentro del horario (trabajado − extra).
 *  - Saldo: asistido − a laborar (negativo por falta, retardo o salida anticipada).
 *  - Extra: tiempo que rebasa el horario (a revisión en Horas extra).
 */
final class EmployeeAttendanceSheet
{
    public const PERIODS = ['week', 'fortnight', 'month', 'range'];

    /** Máximo de días de un rango libre. */
    public const MAX_DAYS = 62;

    /** @var array<string, array{label:string, tone:string}> */
    private const RESULTS = [
        'present' => ['label' => 'Asistido', 'tone' => 'success'],
        'late' => ['label' => 'Retardo', 'tone' => 'warning'],
        'absent' => ['label' => 'Falta', 'tone' => 'danger'],
        'incomplete' => ['label' => 'Omisión de checada', 'tone' => 'danger'],
        'rest_day' => ['label' => 'Descanso', 'tone' => 'neutral'],
        'rest_day_worked' => ['label' => 'Descanso laborado', 'tone' => 'info'],
        'holiday' => ['label' => 'Festivo', 'tone' => 'neutral'],
        'holiday_worked' => ['label' => 'Festivo laborado', 'tone' => 'info'],
        'leave' => ['label' => 'Permiso / incapacidad', 'tone' => 'info'],
        'vacation' => ['label' => 'Vacaciones', 'tone' => 'info'],
        'unscheduled' => ['label' => 'Sin horario', 'tone' => 'neutral'],
        'future' => ['label' => 'Programado', 'tone' => 'neutral'],
    ];

    private const DAY_LETTERS = ['L', 'M', 'Mi', 'J', 'V', 'S', 'D'];

    public function __construct(
        private readonly WorkdayCalculator $calculator,
        private readonly EffectiveTimeline $timeline,
        private readonly ScheduleResolver $schedules,
    ) {}

    /**
     * Límites del periodo: semana (lunes a domingo), quincena (1–15 / 16–fin),
     * mes o rango libre (máx. MAX_DAYS días).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}
     */
    public static function bounds(string $period, CarbonImmutable $anchor, ?string $from = null, ?string $to = null): array
    {
        $anchor = $anchor->startOfDay();

        return match ($period) {
            'fortnight' => $anchor->day <= 15
                ? [$anchor->startOfMonth(), $anchor->startOfMonth()->addDays(14), 'fortnight']
                : [$anchor->startOfMonth()->addDays(15), $anchor->endOfMonth()->startOfDay(), 'fortnight'],
            'month' => [$anchor->startOfMonth(), $anchor->endOfMonth()->startOfDay(), 'month'],
            'range' => self::range($anchor, $from, $to),
            default => [$anchor->startOfWeek(CarbonImmutable::MONDAY), $anchor->startOfWeek(CarbonImmutable::MONDAY)->addDays(6), 'week'],
        };
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}
     */
    private static function range(CarbonImmutable $anchor, ?string $from, ?string $to): array
    {
        $start = $from ? CarbonImmutable::parse($from)->startOfDay() : $anchor;
        $end = $to ? CarbonImmutable::parse($to)->startOfDay() : $start;
        if ($end->lt($start)) {
            [$start, $end] = [$end, $start];
        }
        if ($start->diffInDays($end) > self::MAX_DAYS - 1) {
            $end = $start->addDays(self::MAX_DAYS - 1);
        }

        return [$start, $end, 'range'];
    }

    /**
     * @return array{days: list<array<string, mixed>>, totals: array<string, int>, schedule: array<string, mixed>|null, timezone: string}
     */
    public function build(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();

        $summaries = WorkdaySummary::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$fromDate, $toDate])
            ->get()
            ->keyBy(fn (WorkdaySummary $w) => $w->date->toDateString());

        $referenceAssignment = $employee->assignmentOn($toDate) ?? $employee->assignmentOn($fromDate);
        $tz = $this->schedules->timezoneFor($employee, $referenceAssignment);

        // Eventos reconocidos (originales y rectificados), agrupados por fecha civil local.
        $events = $this->timeline->between(
            $employee->id,
            CarbonImmutable::parse($fromDate, $tz)->startOfDay()->utc(),
            CarbonImmutable::parse($toDate, $tz)->addDay()->startOfDay()->utc(),
        );
        $times = [];
        foreach ($events as $event) {
            $local = $event->time->setTimezone($tz);
            $times[$local->toDateString()][] = $local->format('G:i');
        }

        $days = [];
        $totals = ['scheduled_minutes' => 0, 'attended_minutes' => 0, 'balance_minutes' => 0, 'extra_minutes' => 0, 'absences' => 0, 'lates' => 0, 'omissions' => 0];
        $tolerance = null;

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $date = $day->toDateString();
            $summary = $summaries[$date] ?? null;
            if ($summary === null && $employee->employmentOn($date) !== null) {
                // Jornada aún no proyectada: se calcula al vuelo sin guardar.
                $summary = $this->calculator->compute($employee, $date, persist: false);
            }

            $row = $this->row($date, $summary, $times[$date] ?? []);
            $days[] = $row;

            foreach (['scheduled_minutes', 'attended_minutes', 'balance_minutes', 'extra_minutes'] as $key) {
                $totals[$key] += (int) ($row[$key] ?? 0);
            }
            $totals['absences'] += $row['status'] === WorkdayStatus::Absent->value ? 1 : 0;
            $totals['lates'] += $row['status'] === WorkdayStatus::Late->value ? 1 : 0;
            $totals['omissions'] += $row['status'] === WorkdayStatus::Incomplete->value ? 1 : 0;
        }

        // Tolerancia efectiva (política o horario) del primer turno del periodo.
        for ($day = $from; $day->lte($to) && $tolerance === null; $day = $day->addDay()) {
            $tolerance = $this->schedules->shiftFor($employee, $day->toDateString())?->toleranceMinutes;
        }

        return [
            'days' => $days,
            'totals' => $totals,
            'schedule' => $this->scheduleCard($referenceAssignment, $tolerance),
            'timezone' => $tz,
        ];
    }

    /**
     * @param  list<string>  $times
     * @return array<string, mixed>
     */
    private function row(string $date, ?WorkdaySummary $w, array $times): array
    {
        if ($w === null) {
            return [
                'date' => $date, 'day_type' => 'none', 'day_type_label' => 'sin relación laboral',
                'punches' => $times, 'status' => null, 'result' => null,
                'scheduled_minutes' => null, 'attended_minutes' => null, 'balance_minutes' => null, 'extra_minutes' => null,
                'late_minutes' => 0, 'can_capture_incidence' => false,
            ];
        }

        $status = $w->status;
        [$type, $typeLabel] = match ($status) {
            WorkdayStatus::RestDay, WorkdayStatus::RestDayWorked => ['rest', 'descanso'],
            WorkdayStatus::Holiday, WorkdayStatus::HolidayWorked => ['holiday', 'festivo'],
            WorkdayStatus::Unscheduled => ['unscheduled', 'sin horario'],
            default => ['workday', 'laborable'],
        };

        $worked = (int) $w->worked_minutes;
        $excess = (int) $w->excess_minutes;
        $justified = in_array($status, [WorkdayStatus::Leave, WorkdayStatus::Vacation], true);
        $future = $status === WorkdayStatus::Future;

        $scheduled = $type === 'workday' && ! $justified ? (int) $w->scheduled_minutes : null;
        $attended = match (true) {
            $future, $justified => null,
            $type === 'workday' => max(0, $worked - $excess),
            $worked > 0 => 0,
            default => null,
        };
        $balance = $scheduled !== null && $attended !== null ? $attended - $scheduled : null;
        $extra = $future || ($type !== 'workday' && $worked === 0 && ! $justified) ? null : ($justified ? null : $excess);

        $result = self::RESULTS[$status->value] ?? ['label' => $status->label(), 'tone' => 'neutral'];
        // Permiso por hora aprobado: el marcaje no cambia, sólo el resultado del día.
        if (isset(WorkdaySummary::JUSTIFICATION_LABELS[(string) $w->justification])) {
            $result = ['label' => $w->resultLabel(), 'tone' => 'success'];
        }

        return [
            'date' => $date,
            'day_type' => $type,
            'day_type_label' => $typeLabel,
            'punches' => $times,
            'status' => $status->value,
            'result' => ['label' => $result['label'], 'tone' => $result['tone']],
            'scheduled_minutes' => $scheduled,
            'attended_minutes' => $attended,
            'balance_minutes' => $balance,
            'extra_minutes' => $extra,
            'late_minutes' => (int) $w->late_minutes,
            'has_rectifications' => (bool) $w->has_rectifications,
            // Falta o retardo: se justifica con una incidencia (nunca editando marcajes).
            'can_capture_incidence' => in_array($status, [WorkdayStatus::Absent, WorkdayStatus::Late], true),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function scheduleCard(?EmploymentAssignment $assignment, ?int $tolerance): ?array
    {
        if ($assignment?->schedule_id === null) {
            return null;
        }
        /** @var Schedule|null $schedule */
        $schedule = Schedule::query()->withTrashed()->with(['segments' => fn ($q) => $q->orderBy('day_index')->orderBy('ordinal')])->find($assignment->schedule_id);
        if ($schedule === null) {
            return null;
        }

        $breaks = $schedule->segments->pluck('break_minutes')->map(fn ($m) => (int) $m)->filter()->countBy()->sortDesc();

        return [
            'id' => $schedule->id,
            'name' => $schedule->name,
            'summary' => $this->scheduleSummary($schedule),
            'tolerance_minutes' => $tolerance ?? (int) $schedule->tolerance_minutes,
            'break_minutes' => (int) ($breaks->keys()->first() ?? 0),
            'weekly_minutes' => $this->schedules->weeklyScheduledMinutes($schedule),
        ];
    }

    /**
     * «L–V 9:00–19:00 (comida 1 h) · S 9:00–12:00». Agrupa días consecutivos con
     * el mismo turno. Horarios por ciclo distinto de 7 días: «Ciclo de N días».
     */
    private function scheduleSummary(Schedule $schedule): string
    {
        $cycle = max(1, (int) $schedule->cycle_length_days);
        if ($cycle !== 7 || $schedule->cycle_anchor_date !== null) {
            return "Ciclo de {$cycle} días";
        }

        $byDay = [];
        foreach ($schedule->segments as $segment) {
            /** @var ScheduleSegment $segment */
            $byDay[(int) $segment->day_index][] = $this->segmentText($segment);
        }

        $groups = [];
        foreach (range(0, 6) as $index) {
            $text = isset($byDay[$index]) ? implode(' y ', $byDay[$index]) : null;
            $last = array_key_last($groups);
            if ($text !== null && $last !== null && $groups[$last]['text'] === $text && $groups[$last]['to'] === $index - 1) {
                $groups[$last]['to'] = $index;

                continue;
            }
            if ($text !== null) {
                $groups[] = ['from' => $index, 'to' => $index, 'text' => $text];
            }
        }

        return implode(' · ', array_map(function (array $g) {
            $days = $g['from'] === $g['to']
                ? self::DAY_LETTERS[$g['from']]
                : self::DAY_LETTERS[$g['from']].'–'.self::DAY_LETTERS[$g['to']];

            return "{$days} {$g['text']}";
        }, $groups)) ?: 'Sin turnos';
    }

    private function segmentText(ScheduleSegment $segment): string
    {
        $time = fn (string $t) => (int) substr($t, 0, 2).':'.substr($t, 3, 2);
        $text = $time((string) $segment->starts_at).'–'.$time((string) $segment->ends_at);
        $break = (int) $segment->break_minutes;
        if ($break > 0) {
            $text .= ' (comida '.($break % 60 === 0 ? intdiv($break, 60).' h' : $break.' min').')';
        }

        return $text;
    }
}
