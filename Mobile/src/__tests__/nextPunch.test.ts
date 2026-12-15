import { nextPunch } from '@/features/attendance/nextPunch';
import type { Punch, PunchType, Workday } from '@/types/contracts';

const TODAY = '2026-12-15';

function day(over: Partial<Workday> & { allowed_types?: PunchType[] } = {}): Workday {
  return {
    date: TODAY,
    status: 'not_started',
    shift: null,
    punches: [],
    next_expected: 'clock_in',
    worked_minutes: 0,
    break_minutes: 0,
    late_minutes: 0,
    excess_minutes: 0,
    incidences: [],
    ...over,
  } as Workday;
}

const p = (type: PunchType, d = TODAY) => ({ type, day: d });

describe('nextPunch (4 marcajes por jornada)', () => {
  it('sin marcajes: sólo entrada', () => {
    expect(nextPunch(day({ allowed_types: ['clock_in'] }), [], TODAY).options).toEqual(['clock_in']);
  });

  it('secuencia completa sin conexión: entrada → comida → regreso → salida → nada', () => {
    const w = day({ allowed_types: ['clock_in'] });
    expect(nextPunch(w, [p('clock_in')], TODAY).options).toEqual(['break_start', 'clock_out']);
    expect(nextPunch(w, [p('clock_in'), p('break_start')], TODAY).options).toEqual(['break_end']);
    expect(nextPunch(w, [p('clock_in'), p('break_start'), p('break_end')], TODAY).options).toEqual(['clock_out']);
    const done = nextPunch(w, [p('clock_in'), p('break_start'), p('break_end'), p('clock_out')], TODAY);
    expect(done.options).toEqual([]);
    expect(done.status).toBe('finished');
  });

  it('la comida es opcional: entrada → salida y ya no hay más', () => {
    const r = nextPunch(day({ allowed_types: ['clock_in'] }), [p('clock_in'), p('clock_out')], TODAY);
    expect(r.options).toEqual([]);
  });

  it('respeta lo que dice el servidor (comida ya tomada)', () => {
    const w = day({ status: 'working', next_expected: 'clock_out', allowed_types: ['clock_out'] });
    expect(nextPunch(w, [], TODAY).options).toEqual(['clock_out']);
  });

  it('caché de ayer ya terminada: hoy permite una nueva entrada', () => {
    const w = day({ date: '2026-12-14', status: 'finished', next_expected: null, allowed_types: [] });
    expect(nextPunch(w, [], TODAY).options).toEqual(['clock_in']);
  });

  it('servidor anterior sin allowed_types: jornada terminada no ofrece otra entrada', () => {
    const w = day({ status: 'finished', next_expected: 'clock_in', punches: [{ type: 'clock_in' } as Punch] });
    expect(nextPunch(w, [], TODAY).options).toEqual([]);
  });

  it('turno nocturno abierto desde ayer: sigue la jornada', () => {
    const w = day({ date: '2026-12-14', status: 'working', next_expected: 'clock_out', allowed_types: ['break_start', 'clock_out'] });
    expect(nextPunch(w, [], TODAY).options).toEqual(['break_start', 'clock_out']);
  });
});
