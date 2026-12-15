/**
 * Pruebas con imágenes SINTÉTICAS (no hay lector en desarrollo): rejilla de crestas
 * con dislocaciones (cada una produce una minucia conocida). Validan el pipeline y la
 * comparación; los umbrales reales se calibran en la prueba física.
 */
import { describe, expect, it } from 'vite-plus/test';
import { isMatch, match } from './matcher';
import { extractMinutiae } from './minutiae';
import {
    decodeTemplate,
    encodeTemplate,
    fromBase64,
    toBase64,
} from './template';
import {
    assembleImage,
    decodeBlock,
    HEADER_BYTES,
    IMAGE_WIDTH,
    noiseLevel,
    parseHeader,
    updateKey,
} from './uru4000-lgpl/protocol';

const W = 384;
const H = 290;

type Finger = {
    dislocations: { x: number; y: number; q: number }[];
    tilt: number;
};

function rng(seed: number): () => number {
    let s = seed >>> 0;

    return () => {
        s = (Math.imul(s, 1664525) + 1013904223) >>> 0;

        return s / 2 ** 32;
    };
}

function makeFinger(seed: number): Finger {
    const r = rng(seed);
    const dislocations = [];
    for (let i = 0; i < 26; i++) {
        dislocations.push({
            x: 80 + r() * 220,
            y: 60 + r() * 170,
            q: r() < 0.5 ? 1 : -1,
        });
    }

    return { dislocations, tilt: (r() - 0.5) * 0.8 };
}

/** Imagen de la huella vista con rotación `rot` y traslación (dx, dy). */
function render(
    f: Finger,
    rot = 0,
    dx = 0,
    dy = 0,
    noise = 0,
    seed = 7,
): Uint8Array {
    const r = rng(seed);
    const out = new Uint8Array(W * H).fill(255);
    const c = Math.cos(-rot);
    const s = Math.sin(-rot);
    const cx = W / 2;
    const cy = H / 2;
    for (let y = 0; y < H; y++) {
        for (let x = 0; x < W; x++) {
            // Coordenadas en el marco de la huella (transformación inversa).
            const x0 = x - cx - dx;
            const y0 = y - cy - dy;
            const u = x0 * c - y0 * s + cx;
            const v = x0 * s + y0 * c + cy;
            const ex = (u - cx) / 150;
            const ey = (v - cy) / 125;
            if (ex * ex + ey * ey > 1) {
                continue;
            }
            const ct = Math.cos(f.tilt);
            const st = Math.sin(f.tilt);
            let phase =
                (2 * Math.PI * (u * ct + v * st)) / 9 + 0.6 * Math.sin(v / 40);
            for (const d of f.dislocations) {
                phase += d.q * Math.atan2(v - d.y, u - d.x);
            }
            const val = 128 + 100 * Math.cos(phase) + (r() - 0.5) * 2 * noise;
            out[y * W + x] = Math.max(0, Math.min(255, Math.round(val)));
        }
    }

    return out;
}

describe('plantilla mrclock-minutiae-v1', () => {
    it('codifica y decodifica sin perder datos útiles', () => {
        const t = {
            width: W,
            height: H,
            quality: 77,
            minutiae: [
                {
                    x: 10,
                    y: 20,
                    angle: 1.5,
                    type: 'ending' as const,
                    quality: 90,
                },
                {
                    x: 300,
                    y: 250,
                    angle: 5.9,
                    type: 'bifurcation' as const,
                    quality: 40,
                },
            ],
        };
        const back = decodeTemplate(fromBase64(toBase64(encodeTemplate(t))));
        expect(back.quality).toBe(77);
        expect(back.minutiae).toHaveLength(2);
        expect(back.minutiae[1]).toMatchObject({
            x: 300,
            y: 250,
            type: 'bifurcation',
            quality: 40,
        });
        expect(Math.abs(back.minutiae[0].angle - 1.5)).toBeLessThan(0.03);
    });

    it('rechaza datos que no son plantilla', () => {
        expect(() =>
            decodeTemplate(
                new Uint8Array([1, 2, 3, 4, 0, 0, 0, 0, 0, 0, 0, 0]),
            ),
        ).toThrow();
    });
});

describe('protocolo U.are.U (libfprint uru4000)', () => {
    it('el LFSR es determinista y de 32 bits', () => {
        let k = 0x12345678;
        for (let i = 0; i < 1000; i++) {
            k = updateKey(k);
            expect(k).toBeGreaterThanOrEqual(0);
            expect(k).toBeLessThan(2 ** 32);
        }
        expect(updateKey(0)).toBe(0);
    });

    it('cifrar con el flujo y descifrar devuelve la línea original', () => {
        // do_decode: data[i] = data[i+1] ^ xor(key_i). Se construye el cifrado inverso.
        const plain = Uint8Array.from(
            { length: IMAGE_WIDTH },
            (_, i) => (i * 7) & 0xff,
        );
        const key = 0xdeadbeef;
        const enc = new Uint8Array(HEADER_BYTES + IMAGE_WIDTH + 1);
        let k = key;
        for (let i = 0; i < IMAGE_WIDTH - 1; i++) {
            const x =
                ((k >>> 4) & 1) |
                (((k >>> 8) & 1) << 1) |
                (((k >>> 11) & 1) << 2) |
                (((k >>> 14) & 1) << 3) |
                (((k >>> 18) & 1) << 4) |
                (((k >>> 21) & 1) << 5) |
                (((k >>> 24) & 1) << 6) |
                (((k >>> 29) & 1) << 7);
            k = updateKey(k);
            enc[HEADER_BYTES + i + 1] = plain[i] ^ x;
        }
        decodeBlock(enc, HEADER_BYTES, IMAGE_WIDTH, key);
        expect(
            Array.from(
                enc.subarray(HEADER_BYTES, HEADER_BYTES + IMAGE_WIDTH - 1),
            ),
        ).toEqual(Array.from(plain.subarray(0, IMAGE_WIDTH - 1)));
    });

    it('arma la imagen invertida y detecta ruido de imagen cifrada', () => {
        const raw = new Uint8Array(HEADER_BYTES + IMAGE_WIDTH * 290);
        raw[4] = 2; // num_lines = 2
        raw[16] = 0; // block 0 flags
        raw[17] = 2; // block 0 lines
        raw.fill(10, HEADER_BYTES, HEADER_BYTES + IMAGE_WIDTH * 2);
        const header = parseHeader(raw);
        expect(header.numLines).toBe(2);
        expect(noiseLevel(raw, header)).toBe(0);
        const img = assembleImage(raw, header, false);
        expect(img[0]).toBe(245);
        expect(img[IMAGE_WIDTH * 10]).toBe(255);

        const r = rng(3);
        for (let i = HEADER_BYTES; i < HEADER_BYTES + IMAGE_WIDTH * 2; i++) {
            raw[i] = Math.floor(r() * 256);
        }
        expect(noiseLevel(raw, header)).toBeGreaterThan(5000);
    });
});

describe('extracción y comparación de minucias (sintéticas)', () => {
    const a = makeFinger(11);
    const b = makeFinger(29);
    const ta = extractMinutiae(render(a), W, H);

    it('encuentra minucias cerca de las dislocaciones sembradas', () => {
        expect(ta.minutiae.length).toBeGreaterThanOrEqual(12);
        expect(ta.coverage).toBeGreaterThan(0.3);
        const near = a.dislocations.filter((d) =>
            ta.minutiae.some((m) => Math.hypot(m.x - d.x, m.y - d.y) < 10),
        ).length;
        expect(near / a.dislocations.length).toBeGreaterThan(0.4);
    });

    it('la misma huella girada y desplazada coincide', () => {
        const moved = extractMinutiae(render(a, 0.15, 12, -8, 25, 9), W, H);
        const result = match(moved, ta);
        expect(isMatch(result)).toBe(true);
    });

    it('huellas distintas no coinciden', () => {
        const tb = extractMinutiae(render(b, 0.05, 5, 5, 25, 5), W, H);
        const result = match(tb, ta);
        expect(isMatch(result)).toBe(false);
    });

    it('la calidad es baja sin huella', () => {
        const blank = extractMinutiae(new Uint8Array(W * H).fill(255), W, H);
        expect(blank.minutiae).toHaveLength(0);
        expect(blank.quality).toBeLessThan(20);
    });
});
