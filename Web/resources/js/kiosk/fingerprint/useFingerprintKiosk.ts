/**
 * Composable del kiosco con huella (para integrarse en pages/kiosco). Expone el estado
 * del lector, los pendientes de sincronizar y los flujos de marcaje (1:N local) y de
 * registro (3 capturas por dedo). Sin conexión el marcaje se guarda firmado en la cola
 * y se envía solo al reconectar. Nunca muestra «confirmado» sin respuesta del servidor.
 */
import { onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import { installKioskPwa } from '../pwa';
import { api, FingerprintApiError, kioskToken } from './api';
import { identify, prepareCandidates } from './identify';
import type { Candidate } from './identify';
import { FingerprintReader, isGoodCapture, READER_LABELS } from './reader';
import type { ReaderState } from './reader';
import { PUNCH_LABELS, proposeNext } from './sequence';
import type { PunchType } from './sequence';
import { kioskDb } from './store';
import { encodeTemplate, toBase64 } from './template';
import {
    enqueuePunch,
    flush,
    loadRoster,
    pendingCount,
    refreshRoster,
} from './sync';

export const APP_VERSION = 'web-huella-1';
const SYNC_EVERY_MS = 60_000;

export type PunchOutcome =
    | { status: 'confirmed'; name: string; type: PunchType; serverTime: string }
    | { status: 'queued'; name: string; type: PunchType }
    | { status: 'rejected'; name: string; message: string }
    | { status: 'no_match' | 'ambiguous' | 'low_quality' | 'no_reader' };

export function useFingerprintKiosk() {
    const reader = new FingerprintReader();
    const state = ref<ReaderState>('no_reader');
    const label = ref(READER_LABELS.no_reader);
    const pending = ref(0);
    const online = ref(
        typeof navigator === 'undefined' ? true : navigator.onLine,
    );
    const templates = ref(0);
    const lastSync = ref<string | null>(null);
    const syncError = ref<string | null>(null);
    const candidates = shallowRef<Candidate[]>([]);
    let timer: ReturnType<typeof setInterval> | null = null;

    reader.onChange((s) => {
        state.value = s;
        label.value = READER_LABELS[s];
    });

    async function reloadLocal(): Promise<void> {
        const roster = await loadRoster();
        candidates.value = prepareCandidates(roster);
        templates.value = roster.length;
        pending.value = await pendingCount();
    }

    async function sync(): Promise<void> {
        if (!online.value || !kioskToken()) {
            return;
        }
        try {
            await flush();
            const r = await refreshRoster();
            if (r) {
                lastSync.value = new Date().toISOString();
            }
            syncError.value = null;
        } catch (e) {
            syncError.value = e instanceof Error ? e.message : String(e);
        }
        await reloadLocal();
        await report();
    }

    async function report(): Promise<void> {
        const s = state.value;
        const status =
            s === 'unsupported' || s === 'needs_permission' || s === 'error'
                ? s
                : reader.info
                  ? 'ready'
                  : 'no_reader';
        const roster = await kioskDb().meta.get('roster');
        await api
            .status({
                status,
                product: reader.info?.name ?? null,
                firmware: reader.info?.firmware ?? null,
                pending: pending.value,
                templates: templates.value,
                revision:
                    roster && roster.id === 'roster' ? roster.revision : null,
                app_version: APP_VERSION,
            })
            .catch(() => undefined);
    }

    const goOnline = () => {
        online.value = true;
        void sync();
    };
    const goOffline = () => {
        online.value = false;
    };

    onMounted(async () => {
        installKioskPwa();
        window.addEventListener('online', goOnline);
        window.addEventListener('offline', goOffline);
        await reader.start();
        await reloadLocal();
        void sync();
        timer = setInterval(() => void sync(), SYNC_EVERY_MS);
    });

    onBeforeUnmount(() => {
        window.removeEventListener('online', goOnline);
        window.removeEventListener('offline', goOffline);
        if (timer) {
            clearInterval(timer);
        }
        void reader.stop();
    });

    /**
     * Siguiente marcaje: del servidor si hay conexión (con los tipos permitidos); sin
     * conexión, el propuesto por la cola local (el servidor valida al sincronizar).
     */
    async function nextType(
        enrollmentId: string,
    ): Promise<{ expected: PunchType; allowed: PunchType[] }> {
        if (online.value) {
            try {
                const next = await api.next(enrollmentId);

                return {
                    expected: next.next_type as PunchType,
                    allowed: next.allowed as PunchType[],
                };
            } catch (e) {
                if (!(e instanceof FingerprintApiError && e.network)) {
                    throw e;
                }
            }
        }
        const last = await kioskDb().last.get(enrollmentId);

        return {
            expected: proposeNext(last ?? null),
            allowed: ['clock_in', 'break_start', 'break_end', 'clock_out'],
        };
    }

    /**
     * Identifica la huella y propone el marcaje. `confirmType` permite que la UI muestre
     * el tipo propuesto y el colaborador lo confirme o elija otro.
     */
    async function identifyAndPunch(
        confirmType: (
            name: string,
            next: { expected: PunchType; allowed: PunchType[] },
        ) => Promise<PunchType | null>,
    ): Promise<PunchOutcome> {
        if (
            state.value === 'no_reader' ||
            state.value === 'unsupported' ||
            state.value === 'needs_permission'
        ) {
            return { status: 'no_reader' };
        }
        const capture = await reader.capture();
        if (!isGoodCapture(capture)) {
            return { status: 'low_quality' };
        }
        const probe = capture.extraction;
        capture.pixels.fill(0); // La imagen no se conserva.
        const result = identify(probe, candidates.value);
        if (result.status !== 'match') {
            return { status: result.status };
        }
        const name = result.entry.employee_name;
        const type = await confirmType(name, await nextType(result.entry.id));
        if (!type) {
            return { status: 'rejected', name, message: 'Cancelado.' };
        }
        const queued = await enqueuePunch({
            enrollmentId: result.entry.id,
            employeeName: name,
            type,
            score: result.score,
            offline: !online.value,
        });
        pending.value = await pendingCount();
        if (!online.value) {
            return { status: 'queued', name, type };
        }
        const results = await flush().catch(() => []);
        pending.value = await pendingCount();
        const mine = results.find((r) => r.client_uuid === queued.client_uuid);
        if (mine?.result === 'rejected') {
            return {
                status: 'rejected',
                name,
                message: mine.error?.message ?? 'Rechazado.',
            };
        }
        if (mine?.punch) {
            return {
                status: 'confirmed',
                name,
                type,
                serverTime: mine.punch.server_time,
            };
        }

        return { status: 'queued', name, type };
    }

    /** Una captura para el registro de un dedo (devuelve la plantilla en base64). */
    async function captureTemplate(): Promise<{
        template: string;
        minutiae: number;
        quality: number;
    } | null> {
        const capture = await reader.capture();
        if (!isGoodCapture(capture)) {
            return null;
        }
        capture.pixels.fill(0);
        const ex = capture.extraction;

        return {
            template: toBase64(encodeTemplate(ex)),
            minutiae: ex.minutiae.length,
            quality: ex.quality,
        };
    }

    return {
        reader,
        state,
        label,
        pending,
        online,
        templates,
        lastSync,
        syncError,
        sync,
        requestReader: () => reader.requestPermission(),
        identifyAndPunch,
        captureTemplate,
        consent: api.consent,
        enroll: api.enroll,
        punchLabel: (t: PunchType) => PUNCH_LABELS[t],
    };
}
