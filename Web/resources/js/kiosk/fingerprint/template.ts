/**
 * Plantilla de minucias `mrclock-minutiae-v1` (misma forma que valida el servidor en
 * App\Domain\Biometrics\Fingerprint\FingerprintTemplate). Sólo coordenadas, ángulo,
 * tipo y calidad: no permite reconstruir la imagen de la huella.
 *
 *   0..3 'MCM1' · 4..5 ancho · 6..7 alto · 8 calidad 0–100 · 9 reservado ·
 *   10..11 N · N × (x u16, y u16, ángulo u8 [0–255 = 0–2π], tipo<<7 | calidad 0–127)
 */
export type MinutiaType = 'ending' | 'bifurcation';

export type Minutia = {
    x: number;
    y: number;
    /** Radianes en [0, 2π). */
    angle: number;
    type: MinutiaType;
    /** 0–127. */
    quality: number;
};

export type FingerTemplate = {
    width: number;
    height: number;
    quality: number;
    minutiae: Minutia[];
};

export const TEMPLATE_FORMAT = 'mrclock-minutiae-v1';
const MAGIC = [0x4d, 0x43, 0x4d, 0x31]; // 'MCM1'
const TWO_PI = Math.PI * 2;

export function encodeTemplate(t: FingerTemplate): Uint8Array {
    const n = Math.min(t.minutiae.length, 150);
    const out = new Uint8Array(12 + n * 6);
    const view = new DataView(out.buffer);
    out.set(MAGIC, 0);
    view.setUint16(4, t.width, true);
    view.setUint16(6, t.height, true);
    out[8] = Math.max(0, Math.min(100, Math.round(t.quality)));
    view.setUint16(10, n, true);
    for (let i = 0; i < n; i++) {
        const m = t.minutiae[i];
        const o = 12 + i * 6;
        view.setUint16(
            o,
            Math.max(0, Math.min(t.width - 1, Math.round(m.x))),
            true,
        );
        view.setUint16(
            o + 2,
            Math.max(0, Math.min(t.height - 1, Math.round(m.y))),
            true,
        );
        const a = ((m.angle % TWO_PI) + TWO_PI) % TWO_PI;
        out[o + 4] = Math.round((a / TWO_PI) * 256) & 0xff;
        out[o + 5] =
            (m.type === 'bifurcation' ? 0x80 : 0) |
            (Math.max(0, Math.min(127, Math.round(m.quality))) & 0x7f);
    }

    return out;
}

export function decodeTemplate(bytes: Uint8Array): FingerTemplate {
    if (bytes.length < 12 || MAGIC.some((b, i) => bytes[i] !== b)) {
        throw new Error('Plantilla no válida.');
    }
    const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
    const n = view.getUint16(10, true);
    if (bytes.length !== 12 + n * 6) {
        throw new Error('Plantilla truncada.');
    }
    const minutiae: Minutia[] = [];
    for (let i = 0; i < n; i++) {
        const o = 12 + i * 6;
        minutiae.push({
            x: view.getUint16(o, true),
            y: view.getUint16(o + 2, true),
            angle: (bytes[o + 4] / 256) * TWO_PI,
            type: bytes[o + 5] & 0x80 ? 'bifurcation' : 'ending',
            quality: bytes[o + 5] & 0x7f,
        });
    }

    return {
        width: view.getUint16(4, true),
        height: view.getUint16(6, true),
        quality: bytes[8],
        minutiae,
    };
}

export function toBase64(bytes: Uint8Array): string {
    let s = '';
    for (const b of bytes) {
        s += String.fromCharCode(b);
    }

    return btoa(s);
}

export function fromBase64(b64: string): Uint8Array {
    const s = atob(b64);
    const out = new Uint8Array(s.length);
    for (let i = 0; i < s.length; i++) {
        out[i] = s.charCodeAt(i);
    }

    return out;
}
