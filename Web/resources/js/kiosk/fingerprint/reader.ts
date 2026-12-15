/**
 * Lector de huella del kiosco por WebUSB (Chrome/Edge, HTTPS, controlador WinUSB).
 *
 * Estados: sin soporte · sin lector · falta permiso · conectando · listo · coloca el
 * dedo · capturando · levanta el dedo · calidad baja · error. Se reconecta solo cuando
 * el lector vuelve a conectarse (evento `connect` de navigator.usb).
 *
 * El controlador del protocolo (LGPL-2.1, ./uru4000-lgpl) se carga con import
 * dinámico como módulo separado. La imagen de la huella sólo existe en memoria.
 */
import { extractMinutiae } from './minutiae';
import type { Extraction } from './minutiae';

export type ReaderState =
    | 'unsupported'
    | 'no_reader'
    | 'needs_permission'
    | 'connecting'
    | 'ready'
    | 'place_finger'
    | 'capturing'
    | 'lift_finger'
    | 'low_quality'
    | 'error';

export const READER_LABELS: Record<ReaderState, string> = {
    unsupported: 'Navegador sin WebUSB',
    no_reader: 'Sin lector',
    needs_permission: 'Autoriza el lector',
    connecting: 'Conectando…',
    ready: 'Listo',
    place_finger: 'Coloca el dedo',
    capturing: 'Leyendo…',
    lift_finger: 'Levanta el dedo',
    low_quality: 'Calidad baja, repite',
    error: 'Error del lector',
};

export const DP_VENDOR_ID = 0x05ba;
export const READER_FILTERS: USBDeviceFilter[] = [
    { vendorId: DP_VENDOR_ID, productId: 0x000a },
    { vendorId: DP_VENDOR_ID, productId: 0x0007 },
    { vendorId: DP_VENDOR_ID, productId: 0x0008 },
];

/** Calidad mínima para aceptar una captura (calibrar en la prueba física). */
export const MIN_QUALITY = 45;
export const MIN_MINUTIAE = 12;

export type Capture = {
    extraction: Extraction;
    /** Sólo para la vista previa del diagnóstico; descartar después. */
    pixels: Uint8Array;
    width: number;
    height: number;
    encrypted: boolean;
    ms: number;
};

export type ReaderInfo = {
    name: string;
    productId: number;
    firmware: string | null;
    hardware: string | null;
    serial: string | null;
};

type Driver = {
    info: {
        name: string;
        productId: number;
        firmware: string | null;
        hardware: string | null;
    };
    open(): Promise<void>;
    close(): Promise<void>;
    waitFingerOn(timeoutMs?: number): Promise<void>;
    waitFingerOff(timeoutMs?: number): Promise<void>;
    capture(): Promise<{
        pixels: Uint8Array;
        width: number;
        height: number;
        encrypted: boolean;
    }>;
};

export class FingerprintReader {
    state: ReaderState = 'no_reader';
    info: ReaderInfo | null = null;
    lastError: string | null = null;
    private device: USBDevice | null = null;
    private driver: Driver | null = null;
    private listeners = new Set<(s: ReaderState) => void>();
    private busy = false;

    static supported(): boolean {
        return (
            typeof navigator !== 'undefined' &&
            !!navigator.usb &&
            window.isSecureContext
        );
    }

    onChange(fn: (s: ReaderState) => void): () => void {
        this.listeners.add(fn);

        return () => this.listeners.delete(fn);
    }

    private set(state: ReaderState, error: string | null = null): void {
        this.state = state;
        this.lastError = error;
        this.listeners.forEach((fn) => fn(state));
    }

    /** Busca un lector ya autorizado y escucha conexiones/desconexiones. */
    async start(): Promise<void> {
        if (!FingerprintReader.supported()) {
            this.set('unsupported');

            return;
        }
        const usb = navigator.usb as USB;
        usb.addEventListener(
            'connect',
            (e) => void this.attach((e as USBConnectionEvent).device),
        );
        usb.addEventListener('disconnect', (e) => {
            if ((e as USBConnectionEvent).device === this.device) {
                this.device = null;
                this.driver = null;
                this.set('no_reader');
            }
        });
        const devices = (await usb.getDevices()).filter(
            (d) => d.vendorId === DP_VENDOR_ID,
        );
        if (devices.length) {
            await this.attach(devices[0]);
        } else {
            this.set('needs_permission');
        }
    }

    /** Debe llamarse desde un gesto del usuario (clic): pide permiso para el lector. */
    async requestPermission(): Promise<void> {
        if (!FingerprintReader.supported()) {
            this.set('unsupported');

            return;
        }
        try {
            const device = await (navigator.usb as USB).requestDevice({
                filters: READER_FILTERS,
            });
            await this.attach(device);
        } catch (e) {
            this.set(
                'needs_permission',
                e instanceof Error ? e.message : String(e),
            );
        }
    }

    private async attach(device: USBDevice): Promise<void> {
        if (device.vendorId !== DP_VENDOR_ID || this.driver) {
            return;
        }
        this.set('connecting');
        try {
            const { Uru4000 } = await import('./uru4000-lgpl/driver');
            const driver = new Uru4000(device);
            await driver.open();
            this.device = device;
            this.driver = driver;
            this.info = {
                name: driver.info.name,
                productId: driver.info.productId,
                firmware: driver.info.firmware,
                hardware: driver.info.hardware,
                serial: device.serialNumber ?? null,
            };
            this.set('ready');
        } catch (e) {
            this.set('error', describeUsbError(e));
        }
    }

    async stop(): Promise<void> {
        await this.driver?.close();
        this.driver = null;
        this.device = null;
        this.set('no_reader');
    }

    /**
     * Una captura completa: espera el dedo, lee la imagen, extrae minucias y espera a que
     * se levante el dedo. Si la calidad es baja, el estado queda en `low_quality`.
     */
    async capture(timeoutMs = 30_000): Promise<Capture | null> {
        if (!this.driver || this.busy) {
            return null;
        }
        this.busy = true;
        try {
            this.set('place_finger');
            await this.driver.waitFingerOn(timeoutMs);
            this.set('capturing');
            const t0 = performance.now();
            const raw = await this.driver.capture();
            const extraction = extractMinutiae(
                raw.pixels,
                raw.width,
                raw.height,
            );
            const ms = Math.round(performance.now() - t0);
            this.set('lift_finger');
            await this.driver.waitFingerOff(15_000).catch(() => undefined);
            const ok =
                extraction.quality >= MIN_QUALITY &&
                extraction.minutiae.length >= MIN_MINUTIAE;
            this.set(ok ? 'ready' : 'low_quality');

            return {
                extraction,
                pixels: raw.pixels,
                width: raw.width,
                height: raw.height,
                encrypted: raw.encrypted,
                ms,
            };
        } catch (e) {
            this.set('error', describeUsbError(e));

            return null;
        } finally {
            this.busy = false;
        }
    }
}

export function isGoodCapture(c: Capture | null): c is Capture {
    return (
        !!c &&
        c.extraction.quality >= MIN_QUALITY &&
        c.extraction.minutiae.length >= MIN_MINUTIAE
    );
}

function describeUsbError(e: unknown): string {
    const msg = e instanceof Error ? e.message : String(e);
    if (/Access denied|SecurityError|Unable to claim/i.test(msg)) {
        return 'Windows no permite usar el lector: instala el controlador WinUSB con Zadig y cierra otros programas del lector.';
    }

    return msg;
}
