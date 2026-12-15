/**
 * Claves del kiosco en Web Crypto. El secreto que entrega el servidor UNA vez
 * (POST /api/v1/kiosk/fingerprints/key) se convierte de inmediato en dos claves NO
 * exportables y el valor en claro se descarta:
 *
 *  - AES-GCM 256 (HKDF info `mrclock-kiosk-store`): cifra las plantillas y la cola en
 *    IndexedDB.
 *  - HMAC-SHA256 (HKDF info `mrclock-kiosk-hmac`): firma cada marcaje; el servidor lo
 *    verifica con la misma derivación (KioskFingerprintKeys::sign).
 *
 * Los CryptoKey no exportables se guardan tal cual en IndexedDB (clonado estructurado).
 */
export const HKDF_INFO_HMAC = 'mrclock-kiosk-hmac';
export const HKDF_INFO_STORE = 'mrclock-kiosk-store';

export type KioskKeys = { store: CryptoKey; hmac: CryptoKey };

export type Sealed = { iv: Uint8Array; data: ArrayBuffer };

const enc = new TextEncoder();

function b64ToBytes(b64: string): Uint8Array {
    const s = atob(b64);
    const out = new Uint8Array(s.length);
    for (let i = 0; i < s.length; i++) {
        out[i] = s.charCodeAt(i);
    }

    return out;
}

export async function importKioskSecret(secretB64: string): Promise<KioskKeys> {
    const raw = b64ToBytes(secretB64);
    const base = await crypto.subtle.importKey(
        'raw',
        raw as BufferSource,
        'HKDF',
        false,
        ['deriveKey'],
    );
    raw.fill(0);
    const params = (info: string): HkdfParams => ({
        name: 'HKDF',
        hash: 'SHA-256',
        salt: new Uint8Array(0),
        info: enc.encode(info),
    });
    const store = await crypto.subtle.deriveKey(
        params(HKDF_INFO_STORE),
        base,
        { name: 'AES-GCM', length: 256 },
        false,
        ['encrypt', 'decrypt'],
    );
    const hmac = await crypto.subtle.deriveKey(
        params(HKDF_INFO_HMAC),
        base,
        { name: 'HMAC', hash: 'SHA-256', length: 256 },
        false,
        ['sign'],
    );

    return { store, hmac };
}

export async function seal(key: CryptoKey, value: unknown): Promise<Sealed> {
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const data = await crypto.subtle.encrypt(
        { name: 'AES-GCM', iv: iv as BufferSource },
        key,
        enc.encode(JSON.stringify(value)),
    );

    return { iv, data };
}

export async function unseal<T>(key: CryptoKey, sealed: Sealed): Promise<T> {
    const plain = await crypto.subtle.decrypt(
        { name: 'AES-GCM', iv: sealed.iv as BufferSource },
        key,
        sealed.data,
    );

    return JSON.parse(new TextDecoder().decode(plain)) as T;
}

/** `client_uuid|type|device_time|enrollment_uuid|kiosk_uuid|score` (igual que el servidor). */
export function canonical(
    clientUuid: string,
    type: string,
    deviceTime: string,
    enrollmentId: string,
    kioskId: string,
    score: number,
): string {
    return [
        clientUuid,
        type,
        deviceTime,
        enrollmentId,
        kioskId,
        String(score),
    ].join('|');
}

export async function signHex(
    key: CryptoKey,
    message: string,
): Promise<string> {
    const sig = new Uint8Array(
        await crypto.subtle.sign('HMAC', key, enc.encode(message)),
    );

    return Array.from(sig, (b) => b.toString(16).padStart(2, '0')).join('');
}
