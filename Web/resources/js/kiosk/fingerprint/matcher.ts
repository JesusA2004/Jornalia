/**
 * Comparación de minucias en TypeScript puro (implementación propia). Alternativa a
 * NIST bozorth3 compilado a WebAssembly (ver ./wasm/).
 *
 *  - Alineación por votación (Hough): cada par (sonda, referencia) vota por una
 *    rotación y traslación; se evalúan las mejores celdas.
 *  - Emparejamiento voraz 1:1 con tolerancia de distancia y ángulo.
 *  - Puntaje 0–100 = 100 · m / √(n₁ · n₂) (m = pares emparejados).
 *
 * Umbrales (FMR objetivo ≈ 1/10 000): `DEFAULT_THRESHOLD` y `MIN_PAIRS` son valores
 * iniciales validados sólo con imágenes sintéticas; DEBEN calibrarse en la prueba
 * física (pares genuinos e impostores del personal de la sucursal) y el servidor
 * rechaza cualquier marcaje por debajo de FINGERPRINT_MIN_SCORE.
 */
import type { FingerTemplate, Minutia } from './template';

export const DEFAULT_THRESHOLD = 40;
export const MIN_PAIRS = 12;

export type MatchOptions = {
    /** Rotación máxima admitida (rad). Lector de contacto: el dedo no gira mucho. */
    maxRotation?: number;
    distanceTolerance?: number;
    angleTolerance?: number;
};

export type MatchResult = { score: number; pairs: number };

const TWO_PI = Math.PI * 2;
const ROT_BIN = (8 * Math.PI) / 180;
const XY_BIN = 10;

function angleDiff(a: number, b: number): number {
    const d = Math.abs((((a - b) % TWO_PI) + TWO_PI) % TWO_PI);

    return Math.min(d, TWO_PI - d);
}

function wrap(a: number): number {
    return ((a % TWO_PI) + TWO_PI) % TWO_PI;
}

export function match(
    probe: FingerTemplate,
    gallery: FingerTemplate,
    options: MatchOptions = {},
): MatchResult {
    const maxRot = options.maxRotation ?? (45 * Math.PI) / 180;
    const dTol = options.distanceTolerance ?? 12;
    const aTol = options.angleTolerance ?? (22 * Math.PI) / 180;
    const P = probe.minutiae;
    const G = gallery.minutiae;
    if (P.length < 3 || G.length < 3) {
        return { score: 0, pairs: 0 };
    }

    // Votación de transformaciones.
    const votes = new Map<
        string,
        { n: number; rot: number; dx: number; dy: number }
    >();
    for (const p of P) {
        for (const g of G) {
            let rot = g.angle - p.angle;
            rot = Math.atan2(Math.sin(rot), Math.cos(rot));
            if (Math.abs(rot) > maxRot) {
                continue;
            }
            const c = Math.cos(rot);
            const s = Math.sin(rot);
            const dx = g.x - (p.x * c - p.y * s);
            const dy = g.y - (p.x * s + p.y * c);
            const key = `${Math.round(rot / ROT_BIN)}:${Math.round(dx / XY_BIN)}:${Math.round(dy / XY_BIN)}`;
            const cell = votes.get(key);
            // Los tipos se confunden con frecuencia: se admite, pero el voto pesa menos.
            const w = p.type === g.type ? 1 : 0.5;
            if (cell) {
                cell.n += w;
                cell.rot += rot * w;
                cell.dx += dx * w;
                cell.dy += dy * w;
            } else {
                votes.set(key, { n: w, rot: rot * w, dx: dx * w, dy: dy * w });
            }
        }
    }
    const top = [...votes.values()].sort((a, b) => b.n - a.n).slice(0, 6);

    let best = 0;
    for (const cell of top) {
        const rot = cell.rot / cell.n;
        const dx = cell.dx / cell.n;
        const dy = cell.dy / cell.n;
        best = Math.max(best, pairCount(P, G, rot, dx, dy, dTol, aTol));
    }

    const score = Math.round((100 * best) / Math.sqrt(P.length * G.length));

    return { score: Math.min(100, score), pairs: best };
}

function pairCount(
    P: Minutia[],
    G: Minutia[],
    rot: number,
    dx: number,
    dy: number,
    dTol: number,
    aTol: number,
): number {
    const c = Math.cos(rot);
    const s = Math.sin(rot);
    const candidates: { d: number; i: number; j: number }[] = [];
    P.forEach((p, i) => {
        const x = p.x * c - p.y * s + dx;
        const y = p.x * s + p.y * c + dy;
        const a = wrap(p.angle + rot);
        G.forEach((g, j) => {
            const d = Math.hypot(x - g.x, y - g.y);
            if (d <= dTol && angleDiff(a, g.angle) <= aTol) {
                candidates.push({ d, i, j });
            }
        });
    });
    candidates.sort((a, b) => a.d - b.d);
    const usedP = new Set<number>();
    const usedG = new Set<number>();
    let n = 0;
    for (const c2 of candidates) {
        if (usedP.has(c2.i) || usedG.has(c2.j)) {
            continue;
        }
        usedP.add(c2.i);
        usedG.add(c2.j);
        n++;
    }

    return n;
}

/** ¿Coincide según los umbrales vigentes? */
export function isMatch(
    result: MatchResult,
    threshold = DEFAULT_THRESHOLD,
    minPairs = MIN_PAIRS,
): boolean {
    return result.score >= threshold && result.pairs >= minPairs;
}
