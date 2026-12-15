import { describe, expect, it } from 'vite-plus/test';
import { identify, prepareCandidates } from './identify';
import { proposeNext } from './sequence';
import { encodeTemplate, toBase64 } from './template';
import type { FingerTemplate, Minutia } from './template';

function rng(seed: number): () => number {
    let s = seed >>> 0;

    return () => {
        s = (Math.imul(s, 1664525) + 1013904223) >>> 0;

        return s / 2 ** 32;
    };
}

function randomTemplate(seed: number, n = 35): FingerTemplate {
    const r = rng(seed);
    const minutiae: Minutia[] = [];
    for (let i = 0; i < n; i++) {
        minutiae.push({
            x: 30 + r() * 320,
            y: 30 + r() * 230,
            angle: r() * Math.PI * 2,
            type: r() < 0.5 ? 'ending' : 'bifurcation',
            quality: 100,
        });
    }

    return { width: 384, height: 290, quality: 80, minutiae };
}

/** Misma huella con rotación, traslación, ruido y minucias perdidas. */
function perturb(t: FingerTemplate, seed: number): FingerTemplate {
    const r = rng(seed);
    const rot = 0.12;
    const c = Math.cos(rot);
    const s = Math.sin(rot);
    const minutiae = t.minutiae
        .filter(() => r() > 0.2)
        .map((m) => ({
            ...m,
            x: Math.max(
                0,
                Math.min(383, m.x * c - m.y * s + 20 + (r() - 0.5) * 4),
            ),
            y: Math.max(
                0,
                Math.min(289, m.x * s + m.y * c - 15 + (r() - 0.5) * 4),
            ),
            angle:
                (m.angle + rot + (r() - 0.5) * 0.1 + Math.PI * 2) %
                (Math.PI * 2),
        }));

    return { ...t, minutiae };
}

const entry = (id: string, number: string, t: FingerTemplate) => ({
    id,
    employee_number: number,
    employee_name: `Persona ${number}`,
    finger: 2,
    templates: [toBase64(encodeTemplate(t))],
});

describe('identificación 1:N', () => {
    const people = Array.from({ length: 30 }, (_, i) =>
        randomTemplate(100 + i),
    );
    const candidates = prepareCandidates(
        people.map((t, i) => entry(`e${i}`, `N${i}`, t)),
    );

    it('identifica a la persona correcta entre 30', () => {
        const result = identify(perturb(people[17], 5), candidates);
        expect(result.status).toBe('match');
        if (result.status === 'match') {
            expect(result.entry.employee_number).toBe('N17');
        }
    });

    it('no identifica a alguien sin registro', () => {
        expect(identify(randomTemplate(999), candidates).status).toBe(
            'no_match',
        );
    });

    it('si dos personas coinciden, es ambiguo', () => {
        const dup = prepareCandidates([
            entry('a', 'A', people[0]),
            entry('b', 'B', people[0]),
        ]);
        expect(identify(perturb(people[0], 3), dup).status).toBe('ambiguous');
    });
});

describe('secuencia de 4 marcajes', () => {
    const now = new Date('2026-12-15T15:00:00Z');
    it('propone el siguiente según el último local', () => {
        expect(proposeNext(null, now)).toBe('clock_in');
        expect(
            proposeNext({ type: 'clock_in', at: '2026-12-15T14:00:00Z' }, now),
        ).toBe('break_start');
        expect(
            proposeNext(
                { type: 'break_start', at: '2026-12-15T14:00:00Z' },
                now,
            ),
        ).toBe('break_end');
        expect(
            proposeNext({ type: 'break_end', at: '2026-12-15T14:00:00Z' }, now),
        ).toBe('clock_out');
        expect(
            proposeNext({ type: 'clock_out', at: '2026-12-15T14:00:00Z' }, now),
        ).toBe('clock_in');
        expect(
            proposeNext({ type: 'clock_in', at: '2026-12-14T14:00:00Z' }, now),
        ).toBe('clock_in');
    });
});
