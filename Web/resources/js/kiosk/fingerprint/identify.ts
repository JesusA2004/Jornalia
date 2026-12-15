/**
 * Identificación 1:N local contra las plantillas de la sucursal (también sin internet).
 * Se toma el mejor puntaje de las 3 capturas de cada dedo. Si dos colaboradores
 * distintos superan el umbral, el resultado es ambiguo y no se marca.
 */
import { DEFAULT_THRESHOLD, isMatch, match, MIN_PAIRS } from './matcher';
import type { RosterEntry } from './store';
import { decodeTemplate, fromBase64 } from './template';
import type { FingerTemplate } from './template';

export type Candidate = {
    entry: RosterEntry;
    templates: FingerTemplate[];
};

export type Identification =
    | { status: 'match'; entry: RosterEntry; score: number; pairs: number }
    | { status: 'no_match'; best: number }
    | { status: 'ambiguous' };

export function prepareCandidates(entries: RosterEntry[]): Candidate[] {
    const out: Candidate[] = [];
    for (const entry of entries) {
        const templates: FingerTemplate[] = [];
        for (const b64 of entry.templates) {
            try {
                templates.push(decodeTemplate(fromBase64(b64)));
            } catch {
                // Plantilla ilegible: se omite.
            }
        }
        if (templates.length) {
            out.push({ entry, templates });
        }
    }

    return out;
}

export function identify(
    probe: FingerTemplate,
    candidates: Candidate[],
    threshold = DEFAULT_THRESHOLD,
    minPairs = MIN_PAIRS,
): Identification {
    const hits: { entry: RosterEntry; score: number; pairs: number }[] = [];
    let best = 0;
    for (const c of candidates) {
        let top = { score: 0, pairs: 0 };
        for (const t of c.templates) {
            const r = match(probe, t);
            if (r.score > top.score) {
                top = r;
            }
        }
        best = Math.max(best, top.score);
        if (isMatch(top, threshold, minPairs)) {
            hits.push({ entry: c.entry, ...top });
        }
    }
    if (hits.length === 0) {
        return { status: 'no_match', best };
    }
    hits.sort((a, b) => b.score - a.score);
    const people = new Set(hits.map((h) => h.entry.employee_number));
    if (people.size > 1) {
        return { status: 'ambiguous' };
    }

    return { status: 'match', ...hits[0] };
}
