/**
 * Propuesta del siguiente marcaje en el kiosco (4 por jornada): entrada → salida a
 * comida → regreso de comida → salida. Sólo es la sugerencia: la validación final
 * (secuencia y límite diario) la hace el servidor (PunchRecorder / DailyPunchLimit).
 * En línea manda la respuesta del servidor; sin conexión se usa el último marcaje
 * local de ese colaborador en este kiosco.
 */
export type PunchType = 'clock_in' | 'break_start' | 'break_end' | 'clock_out';

export const PUNCH_LABELS: Record<PunchType, string> = {
    clock_in: 'Entrada',
    break_start: 'Salida a comida',
    break_end: 'Regreso de comida',
    clock_out: 'Salida',
};

const NEXT: Record<PunchType, PunchType> = {
    clock_in: 'break_start',
    break_start: 'break_end',
    break_end: 'clock_out',
    clock_out: 'clock_in',
};

/** Horas tras las cuales una jornada abierta ya no se continúa (igual que el servidor: 20 h). */
export const OPEN_SESSION_MAX_HOURS = 20;

export function proposeNext(
    last: { type: string; at: string } | null,
    now: Date = new Date(),
): PunchType {
    if (!last || !(last.type in NEXT)) {
        return 'clock_in';
    }
    const hours = (now.getTime() - new Date(last.at).getTime()) / 3_600_000;
    if (hours > OPEN_SESSION_MAX_HOURS || last.type === 'clock_out') {
        return 'clock_in';
    }

    return NEXT[last.type as PunchType];
}
