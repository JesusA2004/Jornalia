/**
 * Cliente de `/api/v1/kiosk/fingerprints/*` con el token del kiosco web (mismo
 * almacenamiento que pages/kiosco/lib/kioskApi.ts: `mrclock.kiosk.token`).
 */
export const TOKEN_KEY = 'mrclock.kiosk.token';
const BASE = '/api/v1/kiosk/fingerprints';

export class FingerprintApiError extends Error {
    constructor(
        message: string,
        readonly status: number,
        readonly code: string | null,
        readonly network = false,
    ) {
        super(message);
    }
}

export type RosterResponse = {
    revision: string;
    generated_at: string;
    enrollments: {
        id: string;
        employee_number: string;
        employee_name: string;
        finger: number;
        format: string;
        templates: string[];
    }[];
};

export type ConsentResponse = {
    employee_name: string;
    fingers: number[];
    max_fingers: number;
    captures_per_finger: number;
    document: {
        title: string;
        version: string | null;
        text: string;
        sha256: string;
    };
};

export type SyncResult = {
    client_uuid: string;
    result: 'created' | 'duplicate' | 'rejected';
    punch?: {
        id: string;
        type: string;
        server_time: string;
        status: string;
        employee_name: string;
    };
    error?: { message: string; code: string };
};

export function kioskToken(): string | null {
    return typeof window === 'undefined'
        ? null
        : window.localStorage.getItem(TOKEN_KEY);
}

export async function fpRequest<T>(
    path: string,
    body?: unknown,
    method: 'GET' | 'POST' = 'POST',
): Promise<T> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    const token = kioskToken();
    if (token) {
        headers.Authorization = `Bearer ${token}`;
    }
    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }
    let response: Response;
    try {
        response = await fetch(`${BASE}${path}`, {
            method,
            headers,
            ...(body === undefined ? {} : { body: JSON.stringify(body) }),
            credentials: 'omit',
            cache: 'no-store',
        });
    } catch {
        throw new FingerprintApiError(
            'Sin conexión con el servidor.',
            0,
            'network',
            true,
        );
    }
    if (response.status === 204) {
        return undefined as T;
    }
    const json = (await response.json().catch(() => ({}))) as {
        data?: T;
        message?: string;
        code?: string;
        errors?: Record<string, string[]>;
    };
    if (!response.ok) {
        const first = json.errors ? Object.values(json.errors)[0]?.[0] : null;
        throw new FingerprintApiError(
            first ?? json.message ?? 'No se pudo completar.',
            response.status,
            json.code ?? null,
        );
    }

    return json.data as T;
}

export const api = {
    key: () =>
        fpRequest<{
            secret: string;
            key_id: number;
            kiosk_id: string;
            issued_at: string;
        }>('/key'),
    roster: () => fpRequest<RosterResponse>('', undefined, 'GET'),
    status: (body: Record<string, unknown>) => fpRequest<void>('/status', body),
    consent: (employee_number: string, pin: string) =>
        fpRequest<ConsentResponse>('/consent', { employee_number, pin }),
    enroll: (body: Record<string, unknown>) =>
        fpRequest<{
            id: string;
            finger: number;
            finger_label: string;
            status: string;
        }>('/enrollments', body),
    punches: (punches: Record<string, unknown>[]) =>
        fpRequest<{ results: SyncResult[] }>('/punches', { punches }),
    next: (enrollmentId: string) =>
        fpRequest<{ next_type: string; next_label: string; allowed: string[] }>(
            `/next/${enrollmentId}`,
            undefined,
            'GET',
        ),
};
