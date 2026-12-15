<?php

namespace App\Domain\Attendance;

use App\Enums\PunchType;
use App\Models\Employee;
use Carbon\CarbonImmutable;

/**
 * Cuatro marcajes por jornada (decisión del dueño, dic-2026):
 * entrada → (salida a comida → regreso de comida)? → salida.
 *
 *  - Una sola entrada por jornada (fecha del turno; los nocturnos cuentan en la
 *    fecha en que inician, como en WorkdayCalculator).
 *  - Dentro de la sesión abierta por esa entrada: una sola salida a comida, un
 *    solo regreso y una sola salida. La comida es opcional.
 *
 * Aplica a todos los canales (app, sin conexión, kiosco y web). Nunca crea ni
 * descarta marcajes: sólo indica si el nuevo excede el límite.
 */
final class DailyPunchLimit
{
    public const MAX_PER_WORKDAY = 4;

    /** Ventana de búsqueda alrededor del evento (cubre turnos nocturnos). */
    private const WINDOW_HOURS = 36;

    public function __construct(
        private readonly EffectiveTimeline $timeline,
        private readonly WorkdayCalculator $calculator,
    ) {}

    /**
     * Motivo legible si `$type` a la hora `$at` excede el límite; null si se permite.
     */
    public function violation(Employee $employee, PunchType $type, CarbonImmutable $at): ?string
    {
        $events = $this->timeline->between($employee->id, $at->subHours(self::WINDOW_HOURS), $at->addHours(self::WINDOW_HOURS));

        if ($type === PunchType::ClockIn) {
            $day = $this->calculator->attributionDate($employee, $at);
            foreach ($events as $event) {
                if ($event->type === PunchType::ClockIn && $this->calculator->attributionDate($employee, $event->time) === $day) {
                    return 'Ya registraste tu entrada de esta jornada. Sólo se permiten 4 marcajes: entrada, salida a comida, regreso de comida y salida.';
                }
            }

            return null;
        }

        // Sesión abierta por la última entrada anterior al evento.
        $start = null;
        foreach ($events as $event) {
            if ($event->type === PunchType::ClockIn && $event->time->lte($at)) {
                $start = $event->time;
            }
        }
        if ($start === null) {
            return null; // sin entrada: lo resuelve la validación de secuencia
        }

        foreach ($events as $event) {
            if ($event->time->lt($start)) {
                continue;
            }
            if ($event->type === PunchType::ClockIn && $event->time->gt($start)) {
                break; // siguiente jornada
            }
            if ($event->type === $type) {
                return match ($type) {
                    PunchType::BreakStart => 'Ya registraste tu salida a comida en esta jornada.',
                    PunchType::BreakEnd => 'Ya registraste tu regreso de comida en esta jornada.',
                    default => 'Ya registraste tu salida de esta jornada.',
                };
            }
        }

        return null;
    }

    /**
     * Marcajes que se pueden registrar ahora, en el orden sugerido (el primero es
     * el siguiente paso). Lista vacía: la jornada ya tiene sus marcajes.
     *
     * @return list<PunchType>
     */
    public function allowedNext(Employee $employee, CarbonImmutable $now): array
    {
        $expected = $this->timeline->nextExpected($employee->id, $now);
        $candidates = $expected === PunchType::ClockOut ? [PunchType::BreakStart, PunchType::ClockOut] : [$expected];

        return array_values(array_filter($candidates, fn (PunchType $t) => $this->violation($employee, $t, $now) === null));
    }
}
