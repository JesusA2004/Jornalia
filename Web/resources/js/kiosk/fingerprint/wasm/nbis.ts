/**
 * Carga opcional de NIST NBIS compilado a WebAssembly (build-nbis.sh). Si el módulo
 * no existe en `/build/nbis/nbis.js`, devuelve `null` y el kiosco usa la extracción
 * y comparación en TypeScript. ESTADO: el .wasm no se ha compilado (sin Emscripten en
 * desarrollo); este cargador queda listo para la prueba física.
 */
type NbisModule = {
    _malloc(n: number): number;
    _free(p: number): void;
    _nbis_extract(
        img: number,
        w: number,
        h: number,
        ppi: number,
        out: number,
        max: number,
    ): number;
    _nbis_match(p: number, np: number, g: number, ng: number): number;
    HEAPU8: Uint8Array;
    HEAP32: Int32Array;
};

let loading: Promise<NbisModule | null> | null = null;

export function loadNbis(
    url = '/build/nbis/nbis.js',
): Promise<NbisModule | null> {
    loading ??= (async () => {
        try {
            const head = await fetch(url, { method: 'HEAD' });
            if (!head.ok) {
                return null;
            }
            const mod = (await import(/* @vite-ignore */ url)) as {
                default: () => Promise<NbisModule>;
            };

            return await mod.default();
        } catch {
            return null;
        }
    })();

    return loading;
}

/** Minucias (x, y, θ en grados, calidad) con mindtct. */
export function nbisExtract(
    m: NbisModule,
    pixels: Uint8Array,
    w: number,
    h: number,
    ppi = 500,
): number[][] {
    const max = 150;
    const img = m._malloc(pixels.length);
    const out = m._malloc(max * 4 * 4);
    try {
        m.HEAPU8.set(pixels, img);
        const n = m._nbis_extract(img, w, h, ppi, out, max);
        const rows: number[][] = [];
        for (let i = 0; i < Math.max(0, n); i++) {
            const base = out / 4 + i * 4;
            rows.push(Array.from(m.HEAP32.subarray(base, base + 4)));
        }

        return rows;
    } finally {
        m._free(img);
        m._free(out);
    }
}

/** Puntaje de bozorth3 entre dos listas (x, y, θ). */
export function nbisMatch(
    m: NbisModule,
    probe: number[][],
    gallery: number[][],
): number {
    const pack = (rows: number[][]) => {
        const ptr = m._malloc(rows.length * 3 * 4);
        rows.forEach((r, i) =>
            m.HEAP32.set([r[0], r[1], r[2]], ptr / 4 + i * 3),
        );

        return ptr;
    };
    const p = pack(probe);
    const g = pack(gallery);
    try {
        return m._nbis_match(p, probe.length, g, gallery.length);
    } finally {
        m._free(p);
        m._free(g);
    }
}
