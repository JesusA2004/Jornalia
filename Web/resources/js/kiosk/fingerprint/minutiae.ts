/**
 * Extracción de minucias en TypeScript puro (implementación propia, sin código de
 * terceros). Alternativa a NIST mindtct compilado a WebAssembly (ver ./wasm/).
 *
 *  1. Normalización y segmentación por bloques (varianza) → máscara de huella.
 *  2. Campo de orientación por gradientes (Sobel) suavizado en ángulo doble.
 *  3. Realce: suavizado a lo largo de la cresta y binarización contra la media
 *     perpendicular (filtro orientado).
 *  4. Adelgazamiento (Zhang-Suen) y número de cruce: 1 = terminación, 3 = bifurcación.
 *  5. Depuración: borde de la máscara, pares demasiado cercanos (crestas rotas,
 *     espolones) y límite por calidad (coherencia del bloque).
 *
 * Las imágenes sólo existen en memoria durante la captura; nunca se guardan.
 * Umbrales PENDIENTES de calibración con el lector real (prueba física).
 */
import type { FingerTemplate, Minutia } from './template';

export type ExtractOptions = {
    block?: number;
    /** Desviación estándar mínima de un bloque para considerarlo huella. */
    minBlockStd?: number;
    /** Distancia mínima entre minucias (px). */
    minDistance?: number;
    /** Distancia mínima al borde de la máscara (px). */
    borderMargin?: number;
    maxMinutiae?: number;
};

export type Extraction = FingerTemplate & {
    /** Fracción del área con huella (0–1). */
    coverage: number;
    /** Coherencia media de la orientación (0–1). */
    coherence: number;
};

const DEFAULTS: Required<ExtractOptions> = {
    block: 12,
    minBlockStd: 12,
    minDistance: 8,
    borderMargin: 14,
    maxMinutiae: 100,
};

export function extractMinutiae(
    pixels: Uint8Array,
    width: number,
    height: number,
    options: ExtractOptions = {},
): Extraction {
    const o = { ...DEFAULTS, ...options };
    const n = width * height;
    const img = new Float32Array(n);
    for (let i = 0; i < n; i++) {
        img[i] = pixels[i];
    }

    // 1. Segmentación por bloques.
    const bw = Math.ceil(width / o.block);
    const bh = Math.ceil(height / o.block);
    const blockMask = new Uint8Array(bw * bh);
    for (let by = 0; by < bh; by++) {
        for (let bx = 0; bx < bw; bx++) {
            let s = 0;
            let s2 = 0;
            let c = 0;
            for (
                let y = by * o.block;
                y < Math.min(height, (by + 1) * o.block);
                y++
            ) {
                for (
                    let x = bx * o.block;
                    x < Math.min(width, (bx + 1) * o.block);
                    x++
                ) {
                    const v = img[y * width + x];
                    s += v;
                    s2 += v * v;
                    c++;
                }
            }
            const mean = s / c;
            const std = Math.sqrt(Math.max(0, s2 / c - mean * mean));
            blockMask[by * bw + bx] = std >= o.minBlockStd ? 1 : 0;
        }
    }
    const mask = new Uint8Array(n);
    let covered = 0;
    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            const m =
                blockMask[
                    Math.floor(y / o.block) * bw + Math.floor(x / o.block)
                ];
            mask[y * width + x] = m;
            covered += m;
        }
    }

    // Normalización local (media 0, var 1) dentro de la máscara.
    const normalized = localNormalize(img, width, height, 8);

    // 2. Orientación por bloques.
    const { theta, coherence } = orientationField(
        normalized,
        width,
        height,
        o.block,
        bw,
        bh,
    );

    // 3. Realce orientado y binarización.
    const ridge = new Uint8Array(n);
    for (let y = 2; y < height - 2; y++) {
        for (let x = 2; x < width - 2; x++) {
            const i = y * width + x;
            if (!mask[i]) {
                continue;
            }
            const t =
                theta[Math.floor(y / o.block) * bw + Math.floor(x / o.block)];
            const ct = Math.cos(t);
            const st = Math.sin(t);
            // Suavizado a lo largo de la cresta (dirección t).
            let along = 0;
            for (let k = -3; k <= 3; k++) {
                along += sample(
                    normalized,
                    width,
                    height,
                    x + k * ct,
                    y + k * st,
                );
            }
            along /= 7;
            // Media perpendicular (dirección t + 90°).
            let perp = 0;
            let cnt = 0;
            for (let k = -6; k <= 6; k++) {
                const px = x - k * st;
                const py = y + k * ct;
                let a = 0;
                for (let j = -2; j <= 2; j++) {
                    a += sample(
                        normalized,
                        width,
                        height,
                        px + j * ct,
                        py + j * st,
                    );
                }
                perp += a / 5;
                cnt++;
            }
            perp /= cnt;
            // Crestas oscuras: valor por debajo de la media local.
            ridge[i] = along < perp ? 1 : 0;
        }
    }

    // 4. Adelgazamiento y número de cruce.
    thin(ridge, width, height);
    const raw: Minutia[] = [];
    const dist = distanceToBackground(mask, width, height, o.borderMargin + 2);
    for (let y = 1; y < height - 1; y++) {
        for (let x = 1; x < width - 1; x++) {
            const i = y * width + x;
            if (!ridge[i] || dist[i] < o.borderMargin) {
                continue;
            }
            const cn = crossingNumber(ridge, width, x, y);
            if (cn !== 1 && cn !== 3) {
                continue;
            }
            const bi = Math.floor(y / o.block) * bw + Math.floor(x / o.block);
            const angle = minutiaAngle(ridge, width, height, x, y);
            if (angle === null) {
                continue;
            }
            raw.push({
                x,
                y,
                angle,
                type: cn === 1 ? 'ending' : 'bifurcation',
                quality: Math.round(coherence[bi] * 127),
            });
        }
    }

    // 5. Depuración de pares cercanos (crestas rotas, espolones, ruido).
    const removed = new Uint8Array(raw.length);
    for (let a = 0; a < raw.length; a++) {
        for (let b = a + 1; b < raw.length; b++) {
            if (
                Math.hypot(raw[a].x - raw[b].x, raw[a].y - raw[b].y) <
                o.minDistance
            ) {
                removed[a] = 1;
                removed[b] = 1;
            }
        }
    }
    const minutiae = raw
        .filter((_, i) => !removed[i])
        .sort((a, b) => b.quality - a.quality)
        .slice(0, o.maxMinutiae);

    let cohSum = 0;
    let cohCount = 0;
    for (let i = 0; i < blockMask.length; i++) {
        if (blockMask[i]) {
            cohSum += coherence[i];
            cohCount++;
        }
    }
    const meanCoherence = cohCount ? cohSum / cohCount : 0;
    const coverage = covered / n;

    return {
        width,
        height,
        minutiae,
        coverage,
        coherence: meanCoherence,
        quality: qualityScore(coverage, meanCoherence, minutiae.length),
    };
}

/** Calidad global 0–100 (cobertura, coherencia y número de minucias). */
export function qualityScore(
    coverage: number,
    coherence: number,
    minutiae: number,
): number {
    const c = Math.min(1, coverage / 0.45);
    const m = Math.min(1, minutiae / 30);

    return Math.round(100 * (0.35 * c + 0.4 * coherence + 0.25 * m));
}

function sample(
    img: Float32Array,
    w: number,
    h: number,
    x: number,
    y: number,
): number {
    const xi = Math.max(0, Math.min(w - 1, Math.round(x)));
    const yi = Math.max(0, Math.min(h - 1, Math.round(y)));

    return img[yi * w + xi];
}

function localNormalize(
    img: Float32Array,
    w: number,
    h: number,
    r: number,
): Float32Array {
    // Integrales para media y varianza locales.
    const W = w + 1;
    const s = new Float64Array(W * (h + 1));
    const s2 = new Float64Array(W * (h + 1));
    for (let y = 0; y < h; y++) {
        let row = 0;
        let row2 = 0;
        for (let x = 0; x < w; x++) {
            const v = img[y * w + x];
            row += v;
            row2 += v * v;
            s[(y + 1) * W + x + 1] = s[y * W + x + 1] + row;
            s2[(y + 1) * W + x + 1] = s2[y * W + x + 1] + row2;
        }
    }
    const out = new Float32Array(w * h);
    for (let y = 0; y < h; y++) {
        const y0 = Math.max(0, y - r);
        const y1 = Math.min(h, y + r + 1);
        for (let x = 0; x < w; x++) {
            const x0 = Math.max(0, x - r);
            const x1 = Math.min(w, x + r + 1);
            const c = (y1 - y0) * (x1 - x0);
            const sum =
                s[y1 * W + x1] -
                s[y0 * W + x1] -
                s[y1 * W + x0] +
                s[y0 * W + x0];
            const sum2 =
                s2[y1 * W + x1] -
                s2[y0 * W + x1] -
                s2[y1 * W + x0] +
                s2[y0 * W + x0];
            const mean = sum / c;
            const std = Math.sqrt(Math.max(1, sum2 / c - mean * mean));
            out[y * w + x] = (img[y * w + x] - mean) / std;
        }
    }

    return out;
}

function orientationField(
    img: Float32Array,
    w: number,
    h: number,
    block: number,
    bw: number,
    bh: number,
): { theta: Float32Array; coherence: Float32Array } {
    const vx = new Float32Array(bw * bh);
    const vy = new Float32Array(bw * bh);
    const energy = new Float32Array(bw * bh);
    for (let y = 1; y < h - 1; y++) {
        for (let x = 1; x < w - 1; x++) {
            const i = y * w + x;
            const gx =
                img[i - w + 1] +
                2 * img[i + 1] +
                img[i + w + 1] -
                img[i - w - 1] -
                2 * img[i - 1] -
                img[i + w - 1];
            const gy =
                img[i + w - 1] +
                2 * img[i + w] +
                img[i + w + 1] -
                img[i - w - 1] -
                2 * img[i - w] -
                img[i - w + 1];
            const b = Math.floor(y / block) * bw + Math.floor(x / block);
            vx[b] += 2 * gx * gy;
            vy[b] += gx * gx - gy * gy;
            energy[b] += gx * gx + gy * gy;
        }
    }
    // Suavizado 3×3 en ángulo doble.
    const theta = new Float32Array(bw * bh);
    const coherence = new Float32Array(bw * bh);
    for (let by = 0; by < bh; by++) {
        for (let bx = 0; bx < bw; bx++) {
            let sx = 0;
            let sy = 0;
            let se = 0;
            for (let dy = -1; dy <= 1; dy++) {
                for (let dx = -1; dx <= 1; dx++) {
                    const yy = by + dy;
                    const xx = bx + dx;
                    if (yy < 0 || xx < 0 || yy >= bh || xx >= bw) {
                        continue;
                    }
                    sx += vx[yy * bw + xx];
                    sy += vy[yy * bw + xx];
                    se += energy[yy * bw + xx];
                }
            }
            const b = by * bw + bx;
            // Dirección del gradiente + 90° = dirección de la cresta.
            theta[b] = 0.5 * Math.atan2(sx, sy) + Math.PI / 2;
            coherence[b] = se > 0 ? Math.min(1, Math.hypot(sx, sy) / se) : 0;
        }
    }

    return { theta, coherence };
}

const NX = [0, 1, 1, 1, 0, -1, -1, -1];
const NY = [-1, -1, 0, 1, 1, 1, 0, -1];

function neighbors(img: Uint8Array, w: number, x: number, y: number): number[] {
    const out: number[] = [];
    for (let k = 0; k < 8; k++) {
        out.push(img[(y + NY[k]) * w + x + NX[k]]);
    }

    return out;
}

/** Zhang-Suen en sitio. */
export function thin(img: Uint8Array, w: number, h: number): void {
    let changed = true;
    const del: number[] = [];
    while (changed) {
        changed = false;
        for (let pass = 0; pass < 2; pass++) {
            del.length = 0;
            for (let y = 1; y < h - 1; y++) {
                for (let x = 1; x < w - 1; x++) {
                    const i = y * w + x;
                    if (!img[i]) {
                        continue;
                    }
                    const p = neighbors(img, w, x, y); // P2..P9
                    const b = p.reduce((a, v) => a + v, 0);
                    if (b < 2 || b > 6) {
                        continue;
                    }
                    let a = 0;
                    for (let k = 0; k < 8; k++) {
                        if (p[k] === 0 && p[(k + 1) % 8] === 1) {
                            a++;
                        }
                    }
                    if (a !== 1) {
                        continue;
                    }
                    if (pass === 0) {
                        if (
                            p[0] * p[2] * p[4] !== 0 ||
                            p[2] * p[4] * p[6] !== 0
                        ) {
                            continue;
                        }
                    } else if (
                        p[0] * p[2] * p[6] !== 0 ||
                        p[0] * p[4] * p[6] !== 0
                    ) {
                        continue;
                    }
                    del.push(i);
                }
            }
            if (del.length) {
                changed = true;
                for (const i of del) {
                    img[i] = 0;
                }
            }
        }
    }
}

export function crossingNumber(
    img: Uint8Array,
    w: number,
    x: number,
    y: number,
): number {
    const p = neighbors(img, w, x, y);
    let t = 0;
    for (let k = 0; k < 8; k++) {
        t += Math.abs(p[k] - p[(k + 1) % 8]);
    }

    return t / 2;
}

/**
 * Ángulo de la minucia siguiendo sus ramas ~10 px por el esqueleto. Terminación: de la
 * cresta hacia el punto. Bifurcación: opuesto a la media de las tres ramas.
 */
function minutiaAngle(
    img: Uint8Array,
    w: number,
    h: number,
    x: number,
    y: number,
): number | null {
    const ends: [number, number][] = [];
    for (let k = 0; k < 8; k++) {
        const sx = x + NX[k];
        const sy = y + NY[k];
        if (!img[sy * w + sx]) {
            continue;
        }
        const end = trace(img, w, h, x, y, sx, sy, 10);
        if (end) {
            ends.push(end);
        }
    }
    if (ends.length === 0) {
        return null;
    }
    let mx = 0;
    let my = 0;
    for (const [ex, ey] of ends) {
        mx += ex - x;
        my += ey - y;
    }
    const a = Math.atan2(-my, -mx);

    return (a + 2 * Math.PI) % (2 * Math.PI);
}

function trace(
    img: Uint8Array,
    w: number,
    h: number,
    ox: number,
    oy: number,
    sx: number,
    sy: number,
    steps: number,
): [number, number] | null {
    let px = ox;
    let py = oy;
    let cx = sx;
    let cy = sy;
    for (let s = 0; s < steps; s++) {
        let next: [number, number] | null = null;
        for (let k = 0; k < 8; k++) {
            const nx = cx + NX[k];
            const ny = cy + NY[k];
            if (nx < 1 || ny < 1 || nx >= w - 1 || ny >= h - 1) {
                continue;
            }
            if (
                (nx === px && ny === py) ||
                (nx === ox && ny === oy) ||
                !img[ny * w + nx]
            ) {
                continue;
            }
            if (Math.abs(nx - px) <= 1 && Math.abs(ny - py) <= 1) {
                continue;
            }
            next = [nx, ny];
            break;
        }
        if (!next) {
            break;
        }
        px = cx;
        py = cy;
        [cx, cy] = next;
    }

    return Math.hypot(cx - ox, cy - oy) >= 3 ? [cx, cy] : null;
}

/** Distancia (tablero de ajedrez, acotada) de cada píxel al fondo. */
function distanceToBackground(
    mask: Uint8Array,
    w: number,
    h: number,
    cap: number,
): Uint8Array {
    const d = new Uint8Array(w * h);
    for (let i = 0; i < d.length; i++) {
        d[i] = mask[i] ? cap : 0;
    }
    for (let y = 0; y < h; y++) {
        for (let x = 0; x < w; x++) {
            const i = y * w + x;
            if (!d[i]) {
                continue;
            }
            let v = d[i];
            if (x === 0 || y === 0) {
                v = 0;
            } else {
                v = Math.min(
                    v,
                    d[i - 1] + 1,
                    d[i - w] + 1,
                    d[i - w - 1] + 1,
                    d[i - w + 1] + 1,
                );
            }
            d[i] = v;
        }
    }
    for (let y = h - 1; y >= 0; y--) {
        for (let x = w - 1; x >= 0; x--) {
            const i = y * w + x;
            if (!d[i]) {
                continue;
            }
            let v = d[i];
            if (x === w - 1 || y === h - 1) {
                v = 0;
            } else {
                v = Math.min(
                    v,
                    d[i + 1] + 1,
                    d[i + w] + 1,
                    d[i + w + 1] + 1,
                    d[i + w - 1] + 1,
                );
            }
            d[i] = v;
        }
    }

    return d;
}
