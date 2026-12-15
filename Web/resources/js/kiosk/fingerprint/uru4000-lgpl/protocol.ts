/*! @license LGPL-2.1-or-later — adaptación del controlador uru4000 de libfprint (Daniel Drake, Timo Teräs). Fuente y licencia: resources/js/kiosk/fingerprint/uru4000-lgpl/ */
/*
 * Protocolo USB de los lectores DigitalPersona U.are.U 4000/4000B/4500.
 *
 * Adaptación a TypeScript (WebUSB) de la lógica del controlador `uru4000` de
 * libfprint (libfprint/drivers/uru4000.c):
 *   Copyright (C) 2007-2008 Daniel Drake <dsd@gentoo.org>
 *   Copyright (C) 2012 Timo Teräs <timo.teras@iki.fi>
 * Adaptación: Copyright (C) 2026 Mr. Clock.
 *
 * This library is free software; you can redistribute it and/or modify it under
 * the terms of the GNU Lesser General Public License as published by the Free
 * Software Foundation; either version 2.1 of the License, or (at your option)
 * any later version. See ./LICENSE.
 *
 * Esta carpeta es un módulo separado bajo LGPL-2.1 (se carga con import dinámico);
 * el resto del kiosco no deriva de él y conserva la licencia del proyecto.
 *
 * ESTADO: pendiente de prueba física con el lector (no hay hardware en desarrollo).
 */

export const DP_VENDOR_ID = 0x05ba;

/** Productos DigitalPersona del id_table de libfprint. 0x000a = U.are.U 4000B / 4500. */
export const DP_PRODUCTS: Record<number, { name: string; rotate180: boolean }> =
    {
        0x0007: { name: 'U.are.U 4000', rotate180: false },
        0x0008: { name: 'U.are.U 4000 (teclado)', rotate180: false },
        0x000a: { name: 'U.are.U 4000B / 4500', rotate180: true },
    };

/** Números de endpoint (WebUSB usa el número, sin el bit de dirección). */
export const EP_INTR = 1;
export const EP_DATA = 2;
export const USB_RQ = 0x04;
export const IRQ_LENGTH = 64;

export const IMAGE_WIDTH = 384;
export const IMAGE_HEIGHT = 290;
export const HEADER_BYTES = 64;
export const IMAGE_BYTES = HEADER_BYTES + IMAGE_WIDTH * IMAGE_HEIGHT;

/** Umbral de ruido para detectar imagen cifrada (ENC_THRESHOLD). */
export const ENC_THRESHOLD = 5000;

export const IRQ = {
    SCANPWR_ON: 0x56aa,
    FINGER_ON: 0x0101,
    FINGER_OFF: 0x0200,
    DEATH: 0x0800,
} as const;

export const REG = {
    HWSTAT: 0x07,
    SCRAMBLE_DATA_INDEX: 0x33,
    SCRAMBLE_DATA_KEY: 0x34,
    MODE: 0x4e,
    DEVICE_INFO: 0xf0,
} as const;

export const MODE = {
    INIT: 0x00,
    AWAIT_FINGER_ON: 0x10,
    AWAIT_FINGER_OFF: 0x12,
    CAPTURE: 0x20,
    CAPTURE_AUX: 0x30,
    OFF: 0x70,
    READY: 0x80,
} as const;

export const BLOCKF = {
    CHANGE_KEY: 0x80,
    NO_KEY_UPDATE: 0x04,
    ENCRYPTED: 0x02,
    NOT_PRESENT: 0x01,
} as const;

/** Encabezado de 64 bytes de la imagen (struct uru4k_image). */
export type ImageHeader = {
    numLines: number;
    keyNumber: number;
    blocks: { flags: number; numLines: number }[];
};

export function parseHeader(buf: Uint8Array): ImageHeader {
    const blocks: ImageHeader['blocks'] = [];
    for (let i = 0; i < 15; i++) {
        blocks.push({ flags: buf[16 + i * 2], numLines: buf[17 + i * 2] });
    }

    return {
        numLines: buf[4] | (buf[5] << 8),
        keyNumber: buf[6],
        blocks,
    };
}

/** Registro de desplazamiento con retroalimentación lineal (update_key). */
export function updateKey(key: number): number {
    let bit = (key & 0x9248144d) >>> 0;
    bit = (bit ^ (bit << 16)) >>> 0;
    bit = (bit ^ (bit << 8)) >>> 0;
    bit = (bit ^ (bit << 4)) >>> 0;
    bit = (bit ^ (bit << 2)) >>> 0;
    bit = (bit ^ (bit << 1)) >>> 0;

    return ((bit & 0x80000000) | (key >>> 1)) >>> 0;
}

/** Descifra `length` bytes desde `offset` (do_decode). Devuelve la llave siguiente. */
export function decodeBlock(
    data: Uint8Array,
    offset: number,
    length: number,
    key: number,
): number {
    let k = key >>> 0;
    let i = 0;
    for (; i < length - 1; i++) {
        const xorbyte =
            ((k >>> 4) & 1) |
            (((k >>> 8) & 1) << 1) |
            (((k >>> 11) & 1) << 2) |
            (((k >>> 14) & 1) << 3) |
            (((k >>> 18) & 1) << 4) |
            (((k >>> 21) & 1) << 5) |
            (((k >>> 24) & 1) << 6) |
            (((k >>> 29) & 1) << 7);
        k = updateKey(k);
        data[offset + i] = data[offset + i + 1] ^ xorbyte;
    }
    data[offset + i] = 0;

    return updateKey(k);
}

/**
 * Ruido entre las dos primeras líneas presentes (calc_dev2): si supera
 * ENC_THRESHOLD, la imagen viene cifrada.
 */
export function noiseLevel(img: Uint8Array, header: ImageHeader): number {
    const rows: number[] = [];
    let r = 0;
    for (const b of header.blocks) {
        if (rows.length >= 2) {
            break;
        }
        if (b.flags & BLOCKF.NOT_PRESENT) {
            continue;
        }
        for (let j = 0; j < b.numLines && rows.length < 2; j++) {
            rows.push(r++);
        }
    }
    if (rows.length < 2) {
        return 0;
    }
    const a = HEADER_BYTES + rows[0] * IMAGE_WIDTH;
    const c = HEADER_BYTES + rows[1] * IMAGE_WIDTH;
    let mean = 0;
    for (let i = 0; i < IMAGE_WIDTH; i++) {
        mean += img[a + i] + img[c + i];
    }
    mean = Math.trunc(mean / IMAGE_WIDTH);
    let res = 0;
    for (let i = 0; i < IMAGE_WIDTH; i++) {
        const dev = img[a + i] + img[c + i] - mean;
        res += dev * dev;
    }

    return Math.trunc(res / IMAGE_WIDTH);
}

/**
 * Descifra en sitio los bloques marcados como cifrados (IMAGING_DECODE). Si un
 * bloque pide cambio de llave devuelve `false`: hay que pedir otra llave al lector
 * con el nuevo número y repetir.
 */
export function decodeImage(
    img: Uint8Array,
    header: ImageHeader,
    key: number,
    state: { block: number; linesDone: number },
): boolean {
    let k = key >>> 0;
    while (state.block < 15 && state.linesDone < header.numLines) {
        const b = header.blocks[state.block];
        if (b.numLines === 0) {
            break;
        }
        if (state.linesDone + b.numLines > IMAGE_HEIGHT) {
            throw new Error('Imagen inválida: el bloque excede el alto.');
        }
        if (b.flags & BLOCKF.CHANGE_KEY) {
            b.flags &= ~BLOCKF.CHANGE_KEY;
            header.keyNumber = (header.keyNumber + 1) & 0xff;

            return false;
        }
        const offset = HEADER_BYTES + state.linesDone * IMAGE_WIDTH;
        const bytes = IMAGE_WIDTH * b.numLines;
        switch (b.flags & (BLOCKF.NO_KEY_UPDATE | BLOCKF.ENCRYPTED)) {
            case BLOCKF.ENCRYPTED:
                k = decodeBlock(img, offset, bytes, k);
                break;
            case 0:
                for (let r = 0; r < bytes; r++) {
                    k = updateKey(k);
                }
                break;
        }
        if ((b.flags & BLOCKF.NOT_PRESENT) === 0) {
            state.linesDone += b.numLines;
        }
        state.block++;
    }

    return true;
}

/**
 * Arma la imagen final (IMAGING_REPORT_IMAGE): copia los bloques, invierte los tonos
 * (FPI_IMAGE_COLORS_INVERTED) y, en 4000B/4500, la gira 180° (V+H flip) para dejar
 * crestas oscuras sobre fondo claro.
 */
export function assembleImage(
    img: Uint8Array,
    header: ImageHeader,
    rotate180: boolean,
): Uint8Array {
    // Sin datos = 0 → blanco tras invertir.
    const out = new Uint8Array(IMAGE_WIDTH * IMAGE_HEIGHT);
    let to = 0;
    let r = 0;
    for (const b of header.blocks) {
        if (r >= header.numLines || b.numLines === 0) {
            break;
        }
        if (
            r + b.numLines > IMAGE_HEIGHT ||
            to + b.numLines * IMAGE_WIDTH > out.length
        ) {
            throw new Error('Imagen inválida: el bloque excede el búfer.');
        }
        const src = HEADER_BYTES + r * IMAGE_WIDTH;
        out.set(img.subarray(src, src + b.numLines * IMAGE_WIDTH), to);
        if ((b.flags & BLOCKF.NOT_PRESENT) === 0) {
            r += b.numLines;
        }
        to += b.numLines * IMAGE_WIDTH;
    }
    for (let i = 0; i < out.length; i++) {
        out[i] = 255 - out[i];
    }
    if (rotate180) {
        out.reverse();
    }

    return out;
}
