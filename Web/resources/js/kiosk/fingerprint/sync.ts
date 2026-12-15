/**
 * Sincronización del kiosco con el servidor:
 *
 *  - `ensureKeys()`: pide la clave del kiosco UNA vez por activación y la guarda como
 *    CryptoKey no exportable. Si el token cambió (reactivación), vuelve a cifrar la
 *    cola pendiente con la clave nueva antes de descartar la anterior.
 *  - `refreshRoster()`: descarga SÓLO las plantillas autorizadas de la sucursal y
 *    reemplaza las locales (lo revocado desaparece).
 *  - `enqueuePunch()` / `flush()`: cola de marcajes firmados (HMAC), envío automático
 *    e idempotente por `client_uuid` al reconectar.
 *  - Kiosco revocado (401): se vacían las plantillas locales.
 */
import { api, FingerprintApiError, kioskToken } from './api';
import type { SyncResult } from './api';
import { canonical, importKioskSecret, seal, signHex, unseal } from './crypto';
import type { KioskKeys } from './crypto';
import { kioskDb, wipeTemplates } from './store';
import type { KioskDb, MetaRow, QueuedPunch, RosterEntry } from './store';

type KeysRow = Extract<MetaRow, { id: 'keys' }>;

async function tokenTag(): Promise<string> {
    const token = kioskToken() ?? '';
    const digest = await crypto.subtle.digest(
        'SHA-256',
        new TextEncoder().encode(token),
    );

    return Array.from(new Uint8Array(digest).slice(0, 8), (b) =>
        b.toString(16).padStart(2, '0'),
    ).join('');
}

export async function loadKeys(
    db: KioskDb = kioskDb(),
): Promise<KeysRow | null> {
    const row = await db.meta.get('keys');

    return row && row.id === 'keys' ? row : null;
}

/**
 * Claves vigentes para el token actual. `null` si no hay conexión y nunca se obtuvieron.
 */
export async function ensureKeys(
    db: KioskDb = kioskDb(),
): Promise<KeysRow | null> {
    const tag = await tokenTag();
    const current = await loadKeys(db);
    if (current && current.tokenTag === tag) {
        return current;
    }
    let issued;
    try {
        issued = await api.key();
    } catch (e) {
        if (e instanceof FingerprintApiError && e.status === 401) {
            await wipeTemplates(db);
        }
        if (
            e instanceof FingerprintApiError &&
            e.code === 'fingerprint_key_already_issued'
        ) {
            // Se entregó pero este navegador la perdió: hay que reactivar el kiosco.
            throw new FingerprintApiError(
                'Activa el kiosco de nuevo para usar huella.',
                409,
                e.code,
            );
        }

        return current;
    }
    const keys = await importKioskSecret(issued.secret);
    const row: KeysRow = {
        id: 'keys',
        keys,
        kioskId: issued.kiosk_id,
        keyId: issued.key_id,
        tokenTag: tag,
    };
    if (current) {
        await reseal(db, current.keys, keys);
    }
    await db.transaction('rw', [db.meta, db.templates, db.last], async () => {
        await db.templates.clear();
        await db.last.clear();
        await db.meta.put(row);
    });

    return row;
}

/** Vuelve a cifrar la cola pendiente con la clave nueva (las firmas no cambian). */
async function reseal(
    db: KioskDb,
    from: KioskKeys,
    to: KioskKeys,
): Promise<void> {
    const rows = await db.queue.toArray();
    for (const row of rows) {
        try {
            const value = await unseal<QueuedPunch>(from.store, row.sealed);
            await db.queue.put({ ...row, sealed: await seal(to.store, value) });
        } catch {
            // Ilegible: se conserva como rechazada para que quede a la vista.
            await db.queue.put({
                ...row,
                state: 'rejected',
                error: { code: 'unreadable', message: 'No se pudo leer.' },
            });
        }
    }
}

export async function refreshRoster(
    db: KioskDb = kioskDb(),
): Promise<{ count: number; revision: string } | null> {
    const keys = await ensureKeys(db);
    if (!keys) {
        return null;
    }
    let roster;
    try {
        roster = await api.roster();
    } catch (e) {
        if (e instanceof FingerprintApiError && e.status === 401) {
            await wipeTemplates(db);
        }
        throw e;
    }
    const rows = await Promise.all(
        roster.enrollments.map(async (e) => ({
            id: e.id,
            sealed: await seal(keys.keys.store, {
                id: e.id,
                employee_number: e.employee_number,
                employee_name: e.employee_name,
                finger: e.finger,
                templates: e.templates,
            } satisfies RosterEntry),
        })),
    );
    await db.transaction('rw', [db.templates, db.meta], async () => {
        // Foto completa del servidor: lo que no viene (revocado, cancelado, otra sucursal) se quita.
        await db.templates.clear();
        await db.templates.bulkPut(rows);
        await db.meta.put({
            id: 'roster',
            revision: roster.revision,
            syncedAt: new Date().toISOString(),
            count: rows.length,
        });
    });

    return { count: rows.length, revision: roster.revision };
}

export async function loadRoster(
    db: KioskDb = kioskDb(),
): Promise<RosterEntry[]> {
    const keys = await loadKeys(db);
    if (!keys) {
        return [];
    }
    const rows = await db.templates.toArray();
    const out: RosterEntry[] = [];
    for (const row of rows) {
        try {
            out.push(await unseal<RosterEntry>(keys.keys.store, row.sealed));
        } catch {
            // Cifrado con otra clave: se ignora hasta la siguiente descarga.
        }
    }

    return out;
}

/** Fecha y hora UTC sin milisegundos (misma cadena que se firma y se envía). */
export function deviceTimeNow(now = new Date()): string {
    return now.toISOString().replace(/\.\d{3}Z$/, 'Z');
}

export async function enqueuePunch(
    input: {
        enrollmentId: string;
        employeeName: string;
        type: string;
        score: number;
        offline: boolean;
    },
    db: KioskDb = kioskDb(),
): Promise<QueuedPunch> {
    const keys = await loadKeys(db);
    if (!keys) {
        throw new Error('El kiosco no tiene clave de huella.');
    }
    const clientUuid = crypto.randomUUID();
    const deviceTime = deviceTimeNow();
    const signature = await signHex(
        keys.keys.hmac,
        canonical(
            clientUuid,
            input.type,
            deviceTime,
            input.enrollmentId,
            keys.kioskId,
            input.score,
        ),
    );
    const punch: QueuedPunch = {
        client_uuid: clientUuid,
        enrollment_id: input.enrollmentId,
        employee_name: input.employeeName,
        type: input.type,
        device_time: deviceTime,
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
        captured_offline: input.offline,
        score: input.score,
        signature,
    };
    await db.transaction('rw', [db.queue, db.last], async () => {
        await db.queue.put({
            client_uuid: clientUuid,
            state: 'pending',
            created_at: deviceTime,
            attempts: 0,
            sealed: await seal(keys.keys.store, punch),
        });
        await db.last.put({
            id: input.enrollmentId,
            type: input.type,
            at: deviceTime,
        });
    });

    return punch;
}

export async function pendingCount(db: KioskDb = kioskDb()): Promise<number> {
    return db.queue.where('state').equals('pending').count();
}

let flushing: Promise<SyncResult[]> | null = null;

/**
 * Envía la cola pendiente (lotes de 50). Lo aceptado o duplicado sale de la cola; lo
 * rechazado queda marcado con el motivo. Sin red, todo queda pendiente.
 */
export function flush(db: KioskDb = kioskDb()): Promise<SyncResult[]> {
    flushing ??= (async () => {
        const out: SyncResult[] = [];
        try {
            const keys = await loadKeys(db);
            if (!keys) {
                return out;
            }
            const rows = await db.queue
                .where('state')
                .equals('pending')
                .sortBy('created_at');
            for (let i = 0; i < rows.length; i += 50) {
                const batch = rows.slice(i, i + 50);
                const items: QueuedPunch[] = [];
                for (const row of batch) {
                    items.push(
                        await unseal<QueuedPunch>(keys.keys.store, row.sealed),
                    );
                }
                const sentAt = deviceTimeNow();
                const { results } = await api.punches(
                    items.map(({ employee_name: _name, ...rest }) => ({
                        ...rest,
                        synced_at: sentAt,
                    })),
                );
                for (const r of results) {
                    const row = batch.find(
                        (b) => b.client_uuid === r.client_uuid,
                    );
                    if (!row) {
                        continue;
                    }
                    if (r.result === 'rejected') {
                        await db.queue.put({
                            ...row,
                            state: 'rejected',
                            attempts: row.attempts + 1,
                            error: {
                                code: r.error?.code ?? 'rejected',
                                message: r.error?.message ?? 'Rechazado.',
                            },
                        });
                    } else {
                        // Confirmado por el servidor: ya no es necesario en este equipo.
                        await db.queue.delete(r.client_uuid);
                    }
                    out.push(r);
                }
            }
        } catch (e) {
            if (e instanceof FingerprintApiError && e.status === 401) {
                await wipeTemplates(db);
            }
            if (!(e instanceof FingerprintApiError && e.network)) {
                throw e;
            }
        } finally {
            flushing = null;
        }

        return out;
    })();

    return flushing;
}
