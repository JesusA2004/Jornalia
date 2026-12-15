/**
 * Cliente HTTP del kiosco web contra `/api/v1/kiosk/*` (mismo API que el kiosco
 * de la app). El token del kiosco es propio del equipo de la sucursal (no es una
 * sesión de usuario) y se guarda en este navegador.
 */
import type {
    FaceChallenge,
    KioskCredentials,
    KioskIdentity,
    KioskRollCallRoster,
    KioskStatus,
} from '../types';

const TOKEN_KEY = 'mrclock.kiosk.token';
const DEVICE_KEY = 'mrclock.kiosk.device';
const BASE = '/api/v1/kiosk';

export const APP_VERSION = 'web-1';

export class KioskApiError extends Error {
    constructor(
        message: string,
        public readonly status: number,
        public readonly code: string | null,
        /** Sin respuesta del servidor (red caída o tiempo agotado). */
        public readonly network = false,
    ) {
        super(message);
    }
}

export function kioskToken(): string | null {
    return window.localStorage.getItem(TOKEN_KEY);
}

export function forgetKiosk(): void {
    window.localStorage.removeItem(TOKEN_KEY);
}

export function deviceUuid(): string {
    let id = window.localStorage.getItem(DEVICE_KEY);
    if (!id) {
        id = crypto.randomUUID();
        window.localStorage.setItem(DEVICE_KEY, id);
    }

    return id;
}

async function request<T>(
    path: string,
    body?: Record<string, unknown> | FormData,
    method: 'GET' | 'POST' = 'POST',
): Promise<T> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    const token = kioskToken();
    if (token) {
        headers.Authorization = `Bearer ${token}`;
    }

    let payload: BodyInit | undefined;
    if (body instanceof FormData) {
        payload = body;
    } else if (body) {
        headers['Content-Type'] = 'application/json';
        payload = JSON.stringify(body);
    }

    let response: Response;
    try {
        const init: RequestInit = { method, headers, credentials: 'omit' };
        if (payload !== undefined) {
            init.body = payload;
        }
        response = await fetch(`${BASE}${path}`, init);
    } catch {
        throw new KioskApiError(
            'Sin conexión con el servidor.',
            0,
            'network',
            true,
        );
    }

    const json = (await response.json().catch(() => ({}))) as {
        data?: T;
        message?: string;
        code?: string;
        errors?: Record<string, string[]>;
    };
    if (!response.ok) {
        const first = json.errors ? Object.values(json.errors)[0]?.[0] : null;
        throw new KioskApiError(
            first ?? json.message ?? 'No se pudo completar.',
            response.status,
            json.code ?? null,
        );
    }

    return json.data as T;
}

export async function activate(code: string): Promise<KioskStatus> {
    const result = await request<{ token: string; kiosk: KioskStatus }>(
        '/activate',
        {
            activation_code: code,
            device: {
                device_uuid: deviceUuid(),
                platform: 'web',
                os_version: navigator.platform || null,
                app_version: APP_VERSION,
                model: navigator.userAgent.slice(0, 120),
            },
        },
    );
    window.localStorage.setItem(TOKEN_KEY, result.token);

    return result.kiosk;
}

export const status = () => request<KioskStatus>('/status', undefined, 'GET');

export const identify = (c: KioskCredentials) =>
    request<KioskIdentity>('/identify', c);

export const rollCallRoster = (c: KioskCredentials) =>
    request<KioskRollCallRoster>('/roll-call/roster', c);

export const faceChallenge = (c: KioskCredentials) =>
    request<FaceChallenge>('/face/challenge', c);

export function faceVerify(
    c: KioskCredentials,
    challengeId: string,
    frames: Blob[],
    offsets: number[],
): Promise<{ id: string; result: string }> {
    const form = new FormData();
    form.append('employee_number', c.employee_number);
    form.append('pin', c.pin);
    form.append('challenge_id', challengeId);
    form.append('mirrored', '1');
    frames.forEach((f, i) => form.append('frames[]', f, `f${i}.jpg`));
    offsets.forEach((o) => form.append('timestamps[]', String(o)));

    return request('/face/verify', form);
}

export { request as kioskRequest };
