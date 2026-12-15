/**
 * Punto ÚNICO de envío de marcajes del kiosco web (colaborador o lista del
 * gerente). Cada marcaje se arma una sola vez con su `client_uuid`, de modo que
 * puede reintentarse sin duplicar (el servidor es idempotente) y, más adelante,
 * encolarse sin conexión. Nunca muestra «registrado» sin respuesta del servidor.
 */
import { ref } from 'vue';
import { kioskRequest, KioskApiError } from '../lib/kioskApi';
import type {
    KioskCredentials,
    KioskPunchReceipt,
    PendingPunch,
    PunchType,
} from '../types';

export function buildSelfPunch(
    credentials: KioskCredentials,
    type: PunchType,
    faceVerificationId: string | null = null,
): PendingPunch {
    return {
        kind: 'self',
        client_uuid: crypto.randomUUID(),
        device_time: new Date().toISOString(),
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
        type,
        credentials,
        face_verification_id: faceVerificationId,
    };
}

export function buildRollCallPunch(
    manager: KioskCredentials,
    employeeId: number,
    type: PunchType,
    noticeSha256: string,
): PendingPunch {
    return {
        kind: 'roll_call',
        client_uuid: crypto.randomUUID(),
        device_time: new Date().toISOString(),
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
        type,
        credentials: manager,
        employee_id: employeeId,
        notice_sha256: noticeSha256,
    };
}

/** Envía un marcaje ya armado. Lanza `KioskApiError` si el servidor lo rechaza o no responde. */
export function sendPunch(punch: PendingPunch): Promise<KioskPunchReceipt> {
    const common = {
        ...punch.credentials,
        type: punch.type,
        client_uuid: punch.client_uuid,
        device_time: punch.device_time,
        timezone: punch.timezone,
    };

    if (punch.kind === 'roll_call') {
        return kioskRequest<KioskPunchReceipt>('/roll-call/punches', {
            ...common,
            employee_id: punch.employee_id,
            notice_accepted: true,
            notice_sha256: punch.notice_sha256,
        });
    }

    return kioskRequest<KioskPunchReceipt>('/punches', {
        ...common,
        face_verification_id: punch.face_verification_id ?? null,
    });
}

export function usePunchSender() {
    const sending = ref(false);
    const error = ref<string | null>(null);
    /** Último marcaje que no llegó por falta de conexión (se puede reintentar tal cual). */
    const unsent = ref<PendingPunch | null>(null);

    async function submit(
        punch: PendingPunch,
    ): Promise<KioskPunchReceipt | null> {
        sending.value = true;
        error.value = null;
        try {
            const receipt = await sendPunch(punch);
            unsent.value = null;

            return receipt;
        } catch (e) {
            const err =
                e instanceof KioskApiError
                    ? e
                    : new KioskApiError('No se pudo registrar.', 0, null);
            error.value = err.message;
            unsent.value = err.network ? punch : null;

            return null;
        } finally {
            sending.value = false;
        }
    }

    return { sending, error, unsent, submit };
}
