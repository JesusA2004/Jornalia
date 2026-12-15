import type { PunchType, Workday, WorkdayStatus } from '@/types/contracts';

/**
 * Cuatro marcajes por jornada: entrada → (salida a comida → regreso de comida)? → salida.
 *
 * Lógica pura para decidir el siguiente paso con o sin conexión. Parte del estado que
 * dio el servidor (`allowed_types`, o el de servidores anteriores) y aplica encima los
 * marcajes guardados en el teléfono que aún no se envían. El servidor vuelve a validar
 * todo al sincronizar.
 */
export type DayPhase = 'out' | 'working' | 'lunch';

export interface DayState {
  phase: DayPhase;
  lunchTaken: boolean;
  /** Fecha civil de la última entrada (para no permitir una segunda entrada el mismo día). */
  lastInDay: string | null;
}

export interface PendingPunch {
  type: PunchType;
  /** Fecha civil (zona del colaborador) de la hora del dispositivo. */
  day: string;
}

type ServerDay = Pick<Workday, 'date' | 'status' | 'next_expected' | 'punches'> & { allowed_types?: PunchType[] };

/** Estado inicial a partir de la jornada del servidor (posiblemente de caché). */
export function stateFromServer(w: ServerDay): DayState {
  const allowed = w.allowed_types;
  if (w.next_expected === 'break_end' || w.status === 'on_break') {
    return { phase: 'lunch', lunchTaken: true, lastInDay: w.date };
  }
  if (w.next_expected === 'clock_out' || w.status === 'working') {
    const lunchTaken = allowed ? !allowed.includes('break_start') : w.punches.some((p) => p.type === 'break_start');
    return { phase: 'working', lunchTaken, lastInDay: w.date };
  }
  // Sin sesión abierta: ¿ya hubo entrada en esa fecha?
  const done = allowed ? allowed.length === 0 : w.status === 'finished' || w.punches.some((p) => p.type === 'clock_in');
  return { phase: 'out', lunchTaken: false, lastInDay: done ? w.date : null };
}

export function applyPunch(s: DayState, p: PendingPunch): DayState {
  switch (p.type) {
    case 'clock_in':
      return { phase: 'working', lunchTaken: false, lastInDay: p.day };
    case 'break_start':
      return { ...s, phase: 'lunch', lunchTaken: true };
    case 'break_end':
      return { ...s, phase: 'working' };
    case 'clock_out':
      return { ...s, phase: 'out' };
  }
}

/** Marcajes posibles en orden (el primero es el botón principal). */
export function optionsFor(s: DayState, today: string): PunchType[] {
  if (s.phase === 'lunch') return ['break_end'];
  if (s.phase === 'working') return s.lunchTaken ? ['clock_out'] : ['break_start', 'clock_out'];
  return s.lastInDay === today ? [] : ['clock_in'];
}

/** Estado visible de la jornada según el estado local. */
export function statusFor(s: DayState, today: string): WorkdayStatus {
  if (s.phase === 'lunch') return 'on_break';
  if (s.phase === 'working') return 'working';
  return s.lastInDay === today ? 'finished' : 'not_started';
}

export function nextPunch(server: ServerDay, pending: PendingPunch[], today: string) {
  const state = pending.reduce(applyPunch, stateFromServer(server));
  return { state, options: optionsFor(state, today), status: statusFor(state, today) };
}
