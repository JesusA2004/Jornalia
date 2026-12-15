/**
 * Almacén local del kiosco en IndexedDB (Dexie). Todo lo sensible va cifrado con la
 * clave AES-GCM no exportable del kiosco (crypto.ts):
 *
 *  - `meta`: claves del kiosco (CryptoKey no exportables) y revisión del padrón.
 *  - `templates`: plantillas de la sucursal (sólo las autorizadas que envía el servidor).
 *  - `queue`: marcajes pendientes de sincronizar (idempotentes por `client_uuid`).
 *  - `last`: último marcaje local por registro de huella (para proponer el siguiente).
 *
 * Es una caché del equipo: el servidor es la fuente de verdad y la revocación remota
 * vacía estas tablas en la siguiente conexión. Nunca se guardan imágenes de huella.
 */
import Dexie from 'dexie';
import type { Table } from 'dexie';
import type { KioskKeys, Sealed } from './crypto';

export type MetaRow =
    | {
          id: 'keys';
          keys: KioskKeys;
          kioskId: string;
          keyId: number;
          tokenTag: string;
      }
    | { id: 'roster'; revision: string; syncedAt: string; count: number };

export type TemplateRow = { id: string; sealed: Sealed };

/** Contenido descifrado de un registro del padrón. */
export type RosterEntry = {
    id: string;
    employee_number: string;
    employee_name: string;
    finger: number;
    templates: string[];
};

export type QueueState = 'pending' | 'rejected';

export type QueueRow = {
    client_uuid: string;
    state: QueueState;
    created_at: string;
    attempts: number;
    sealed: Sealed;
    error?: { code: string; message: string };
};

/** Marcaje en cola (descifrado). */
export type QueuedPunch = {
    client_uuid: string;
    enrollment_id: string;
    employee_name: string;
    type: string;
    device_time: string;
    timezone: string;
    captured_offline: boolean;
    score: number;
    signature: string;
};

export type LastRow = { id: string; type: string; at: string };

export class KioskDb extends Dexie {
    meta!: Table<MetaRow, string>;
    templates!: Table<TemplateRow, string>;
    queue!: Table<QueueRow, string>;
    last!: Table<LastRow, string>;

    constructor(name = 'mrclock-kiosk') {
        super(name);
        this.version(1).stores({
            meta: 'id',
            templates: 'id',
            queue: 'client_uuid, state, created_at',
            last: 'id',
        });
    }
}

let instance: KioskDb | null = null;

export function kioskDb(): KioskDb {
    instance ??= new KioskDb();

    return instance;
}

/** Vacía las tablas locales (kiosco revocado o reactivado): las plantillas quedan inservibles. */
export async function wipeLocal(
    db: KioskDb = kioskDb(),
    keepQueue = false,
): Promise<void> {
    await db.transaction(
        'rw',
        [db.meta, db.templates, db.last, db.queue],
        async () => {
            await db.meta.clear();
            await db.templates.clear();
            await db.last.clear();
            if (!keepQueue) {
                await db.queue.clear();
            }
        },
    );
}

/**
 * Kiosco revocado: se quitan las plantillas (dejan de poder usarse). La clave y la cola
 * se conservan cifradas para enviar lo pendiente si el kiosco se reactiva.
 */
export async function wipeTemplates(db: KioskDb = kioskDb()): Promise<void> {
    await db.transaction('rw', [db.meta, db.templates, db.last], async () => {
        await db.templates.clear();
        await db.last.clear();
        await db.meta.delete('roster');
    });
}
