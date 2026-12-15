/*! @license LGPL-2.1-or-later — adaptación del controlador uru4000 de libfprint (Daniel Drake, Timo Teräs). Fuente y licencia: resources/js/kiosk/fingerprint/uru4000-lgpl/ */
/*
 * Controlador WebUSB de los lectores DigitalPersona U.are.U 4000/4000B/4500.
 *
 * Adaptación a TypeScript de las máquinas de estado del controlador `uru4000` de
 * libfprint (inicialización, reinicio de energía, encendido, espera de dedo,
 * captura y descifrado):
 *   Copyright (C) 2007-2008 Daniel Drake <dsd@gentoo.org>
 *   Copyright (C) 2012 Timo Teräs <timo.teras@iki.fi>
 * Adaptación: Copyright (C) 2026 Mr. Clock.
 *
 * This library is free software; you can redistribute it and/or modify it under
 * the terms of the GNU Lesser General Public License as published by the Free
 * Software Foundation; either version 2.1 of the License, or (at your option)
 * any later version. See ./LICENSE.
 *
 * Requisitos: Chrome/Edge en Windows con el lector en el controlador WinUSB (Zadig),
 * página en HTTPS y `navigator.usb.requestDevice()` desde un gesto del usuario.
 *
 * ESTADO: pendiente de prueba física con el lector (no hay hardware en desarrollo).
 * La autenticación reto-respuesta AES de los lectores Microsoft v2 no se incluye: los
 * DigitalPersona no la usan (auth_cr = FALSE en libfprint).
 */
import {
    assembleImage,
    decodeImage,
    DP_PRODUCTS,
    ENC_THRESHOLD,
    EP_DATA,
    EP_INTR,
    HEADER_BYTES,
    IMAGE_BYTES,
    IMAGE_HEIGHT,
    IMAGE_WIDTH,
    IRQ,
    IRQ_LENGTH,
    MODE,
    noiseLevel,
    parseHeader,
    REG,
    USB_RQ,
} from './protocol';

export type RawCapture = {
    /** Escala de grises 8 bits, crestas oscuras. SÓLO en memoria. */
    pixels: Uint8Array;
    width: number;
    height: number;
    encrypted: boolean;
    lines: number;
};

export type UruInfo = {
    productId: number;
    name: string;
    hardware: string | null;
    firmware: string | null;
};

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

const hex = (a: number, b: number) =>
    a.toString(16).padStart(2, '0') + b.toString(16).padStart(2, '0');

export class Uru4000 {
    private iface = 0;
    private irqRunning = false;
    private irqWaiters: {
        type: number;
        resolve: () => void;
        reject: (e: Error) => void;
    }[] = [];
    private lastIrq: number | null = null;
    private readonly rotate180: boolean;
    info: UruInfo;

    constructor(private readonly device: USBDevice) {
        const product = DP_PRODUCTS[device.productId];
        this.rotate180 = product?.rotate180 ?? false;
        this.info = {
            productId: device.productId,
            name: product?.name ?? device.productName ?? 'Lector desconocido',
            hardware: null,
            firmware: null,
        };
    }

    /** Abre el dispositivo, reclama la interfaz de fabricante y enciende el sensor. */
    async open(): Promise<void> {
        if (!this.device.opened) {
            await this.device.open();
        }
        if (this.device.configuration === null) {
            await this.device.selectConfiguration(1);
        }
        const iface = this.device.configuration?.interfaces.find(
            (i) =>
                i.alternate.interfaceClass === 255 &&
                i.alternate.interfaceSubclass === 255 &&
                i.alternate.interfaceProtocol === 255,
        );
        if (!iface) {
            throw new Error('No se encontró la interfaz del lector.');
        }
        this.iface = iface.interfaceNumber;
        await this.device.claimInterface(this.iface);
        this.startIrq();
        await this.init();
    }

    async close(): Promise<void> {
        try {
            await this.writeReg(REG.MODE, MODE.OFF);
        } catch {
            // El lector pudo desconectarse.
        }
        this.irqRunning = false;
        this.failWaiters(new Error('Lector cerrado.'));
        try {
            await this.device.releaseInterface(this.iface);
            await this.device.close();
        } catch {
            // Ya cerrado.
        }
    }

    /** Espera a que se coloque un dedo (IRQ 0x0101). */
    async waitFingerOn(timeoutMs = 0): Promise<void> {
        const wait = this.waitIrq(IRQ.FINGER_ON, timeoutMs);
        await this.writeReg(REG.MODE, MODE.AWAIT_FINGER_ON);
        await wait;
    }

    /** Espera a que se retire el dedo (IRQ 0x0200). */
    async waitFingerOff(timeoutMs = 0): Promise<void> {
        const wait = this.waitIrq(IRQ.FINGER_OFF, timeoutMs);
        await this.writeReg(REG.MODE, MODE.AWAIT_FINGER_OFF);
        await wait;
    }

    /** Captura una imagen (IMAGING_*). Reintenta si el encabezado no es coherente. */
    async capture(attempts = 3): Promise<RawCapture> {
        for (let attempt = 0; attempt < attempts; attempt++) {
            const pending = this.device.transferIn(EP_DATA, IMAGE_BYTES);
            await this.writeReg(REG.MODE, MODE.CAPTURE);
            const result = await pending;
            if (!result.data) {
                continue;
            }
            const buf = new Uint8Array(IMAGE_BYTES);
            buf.set(
                new Uint8Array(
                    result.data.buffer,
                    result.data.byteOffset,
                    Math.min(result.data.byteLength, IMAGE_BYTES),
                ),
            );
            const header = parseHeader(buf);
            if (
                header.numLines >= IMAGE_HEIGHT ||
                result.data.byteLength <
                    header.numLines * IMAGE_WIDTH + HEADER_BYTES
            ) {
                continue;
            }

            const encrypted = noiseLevel(buf, header) >= ENC_THRESHOLD;
            if (encrypted) {
                const state = { block: 0, linesDone: 0 };
                for (let i = 0; i < 16; i++) {
                    const seed = crypto.getRandomValues(new Uint32Array(1))[0];
                    await this.writeRegs(
                        REG.SCRAMBLE_DATA_INDEX,
                        new Uint8Array([
                            header.keyNumber,
                            seed & 0xff,
                            (seed >>> 8) & 0xff,
                            (seed >>> 16) & 0xff,
                            (seed >>> 24) & 0xff,
                        ]),
                    );
                    const k = await this.readRegs(REG.SCRAMBLE_DATA_KEY, 4);
                    const key =
                        ((k[0] | (k[1] << 8) | (k[2] << 16) | (k[3] << 24)) ^
                            seed) >>>
                        0;
                    if (decodeImage(buf, header, key, state)) {
                        break;
                    }
                }
            }

            return {
                pixels: assembleImage(buf, header, this.rotate180),
                width: IMAGE_WIDTH,
                height: IMAGE_HEIGHT,
                encrypted,
                lines: header.numLines,
            };
        }
        throw new Error('El lector no entregó una imagen válida.');
    }

    // ---- Inicialización (init_run_state / rebootpwr / powerup) ----

    private async init(): Promise<void> {
        for (let round = 0; round < 3; round++) {
            let hwstat = (await this.readRegs(REG.HWSTAT, 1))[0];
            if ((hwstat & 0x84) === 0x84) {
                hwstat = await this.rebootPower(hwstat);
            }
            if ((hwstat & 0x80) === 0) {
                await this.writeReg(REG.HWSTAT, hwstat | 0x80);
            }
            this.lastIrq = null;
            const scanPower = this.waitIrq(IRQ.SCANPWR_ON, 300);
            await this.powerUp(hwstat);
            try {
                await scanPower;
            } catch {
                if (this.lastIrq !== IRQ.SCANPWR_ON) {
                    continue;
                }
            }
            const info = await this.readRegs(REG.DEVICE_INFO, 16);
            this.info.hardware = hex(info[10], info[11]);
            this.info.firmware = hex(info[4], info[5]);

            return;
        }
        throw new Error('El lector no encendió (3 intentos).');
    }

    private async rebootPower(hwstat: number): Promise<number> {
        await this.writeReg(REG.HWSTAT, hwstat & 0xf);
        for (let i = 0; i < 100; i++) {
            const value = (await this.readRegs(REG.HWSTAT, 1))[0];
            if (value & 0x1) {
                return value;
            }
            await sleep(10);
        }
        throw new Error('No se pudo reiniciar la energía del lector.');
    }

    private async powerUp(hwstat: number): Promise<void> {
        const target = hwstat & 0xf;
        for (let i = 0; i < 100; i++) {
            await this.writeReg(REG.HWSTAT, target);
            const value = (await this.readRegs(REG.HWSTAT, 1))[0];
            if ((value & 0x80) === 0) {
                return;
            }
            await sleep(10);
        }
        throw new Error('No se pudo encender el lector.');
    }

    // ---- Interrupciones ----

    private startIrq(): void {
        this.irqRunning = true;
        void (async () => {
            while (this.irqRunning) {
                try {
                    const r = await this.device.transferIn(EP_INTR, IRQ_LENGTH);
                    if (!r.data || r.data.byteLength < 2) {
                        continue;
                    }
                    // Tipo en big-endian (GUINT16_FROM_BE).
                    const type = r.data.getUint16(0, false);
                    this.lastIrq = type;
                    this.irqWaiters = this.irqWaiters.filter((w) => {
                        if (w.type === type) {
                            w.resolve();

                            return false;
                        }

                        return true;
                    });
                } catch (e) {
                    this.irqRunning = false;
                    this.failWaiters(
                        e instanceof Error ? e : new Error(String(e)),
                    );
                }
            }
        })();
    }

    private waitIrq(type: number, timeoutMs: number): Promise<void> {
        return new Promise<void>((resolve, reject) => {
            const waiter = { type, resolve, reject };
            this.irqWaiters.push(waiter);
            if (timeoutMs > 0) {
                setTimeout(() => {
                    if (this.irqWaiters.includes(waiter)) {
                        this.irqWaiters = this.irqWaiters.filter(
                            (w) => w !== waiter,
                        );
                        reject(new Error('Tiempo de espera agotado.'));
                    }
                }, timeoutMs);
            }
        });
    }

    private failWaiters(error: Error): void {
        const waiters = this.irqWaiters;
        this.irqWaiters = [];
        waiters.forEach((w) => w.reject(error));
    }

    // ---- Registros (transferencias de control de fabricante) ----

    private async readRegs(reg: number, length: number): Promise<Uint8Array> {
        const r = await this.device.controlTransferIn(
            {
                requestType: 'vendor',
                recipient: 'device',
                request: USB_RQ,
                value: reg,
                index: 0,
            },
            length,
        );
        if (r.status !== 'ok' || !r.data) {
            throw new Error(
                `Lectura de registro 0x${reg.toString(16)} fallida.`,
            );
        }

        return new Uint8Array(
            r.data.buffer,
            r.data.byteOffset,
            r.data.byteLength,
        );
    }

    private async writeRegs(reg: number, values: Uint8Array): Promise<void> {
        const r = await this.device.controlTransferOut(
            {
                requestType: 'vendor',
                recipient: 'device',
                request: USB_RQ,
                value: reg,
                index: 0,
            },
            values as BufferSource,
        );
        if (r.status !== 'ok' || r.bytesWritten !== values.length) {
            throw new Error(
                `Escritura de registro 0x${reg.toString(16)} fallida.`,
            );
        }
    }

    private writeReg(reg: number, value: number): Promise<void> {
        return this.writeRegs(reg, new Uint8Array([value]));
    }
}
