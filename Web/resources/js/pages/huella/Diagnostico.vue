<script setup lang="ts">
import {
    Activity,
    Cable,
    Fingerprint,
    GitCompare,
    ScanLine,
    ShieldCheck,
    Usb,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import PageHeader from '@/components/app/PageHeader.vue';
import SectionCard from '@/components/app/SectionCard.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    DEFAULT_THRESHOLD,
    isMatch,
    match,
    MIN_PAIRS,
} from '@/kiosk/fingerprint/matcher';
import type { MatchResult } from '@/kiosk/fingerprint/matcher';
import {
    FingerprintReader,
    MIN_MINUTIAE,
    MIN_QUALITY,
    READER_LABELS,
} from '@/kiosk/fingerprint/reader';
import type {
    Capture,
    ReaderInfo,
    ReaderState,
} from '@/kiosk/fingerprint/reader';
import type { FingerTemplate } from '@/kiosk/fingerprint/template';
import type { HelpStep } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dispositivos' },
            { title: 'Diagnóstico de huella' },
        ],
    },
});

const help: HelpStep[] = [
    {
        title: 'Controlador',
        text: 'Instala WinUSB en el lector con Zadig (guía de sucursal). Sin eso Windows no lo deja usar.',
        icon: Cable,
    },
    {
        title: 'Navegador',
        text: 'Chrome o Edge en Windows, con HTTPS. La primera vez autoriza el lector con el botón.',
        icon: Usb,
    },
    {
        title: 'Captura',
        text: 'Coloca el dedo plano, sin moverlo. Revisa calidad y minucias; repite con varios dedos.',
        icon: ScanLine,
    },
    {
        title: 'Comparar',
        text: 'Captura A y B del mismo dedo (debe coincidir) y de dedos distintos (no debe). Anota los puntajes.',
        icon: GitCompare,
    },
    {
        title: 'Privacidad',
        text: 'La imagen sólo vive en esta pantalla; no se envía ni se guarda.',
        icon: ShieldCheck,
    },
];

const reader = new FingerprintReader();
const state = ref<ReaderState>('no_reader');
const error = ref<string | null>(null);
const busy = ref(false);
const last = ref<Capture | null>(null);
const canvas = ref<HTMLCanvasElement | null>(null);
const slotA = ref<FingerTemplate | null>(null);
const slotB = ref<FingerTemplate | null>(null);
const comparison = ref<MatchResult | null>(null);
const log = ref<string[]>([]);
const info = ref<ReaderInfo | null>(null);

const supported = FingerprintReader.supported();
const secure = typeof window !== 'undefined' && window.isSecureContext;

reader.onChange((s) => {
    state.value = s;
    error.value = reader.lastError;
    info.value = reader.info ? { ...reader.info } : null;
    log.value = [
        `${new Date().toLocaleTimeString('es-MX')} · ${READER_LABELS[s]}${reader.lastError ? ` · ${reader.lastError}` : ''}`,
        ...log.value,
    ].slice(0, 30);
});

const tone = computed(() => {
    switch (state.value) {
        case 'ready':
            return 'active';
        case 'error':
        case 'unsupported':
            return 'rejected';
        case 'low_quality':
        case 'needs_permission':
            return 'pending';
        default:
            return 'inactive';
    }
});

onMounted(() => void reader.start());
onBeforeUnmount(() => {
    wipePreview();
    void reader.stop();
});

function wipePreview(): void {
    last.value?.pixels.fill(0);
    const ctx = canvas.value?.getContext('2d');
    if (ctx && canvas.value) {
        ctx.clearRect(0, 0, canvas.value.width, canvas.value.height);
    }
}

async function capture(): Promise<void> {
    busy.value = true;
    wipePreview();
    try {
        const c = await reader.capture();
        last.value = c;
        if (c) {
            draw(c);
        }
    } finally {
        busy.value = false;
    }
}

function draw(c: Capture): void {
    const el = canvas.value;
    if (!el) {
        return;
    }
    el.width = c.width;
    el.height = c.height;
    const ctx = el.getContext('2d');
    if (!ctx) {
        return;
    }
    const img = ctx.createImageData(c.width, c.height);
    for (let i = 0; i < c.pixels.length; i++) {
        img.data[i * 4] =
            img.data[i * 4 + 1] =
            img.data[i * 4 + 2] =
                c.pixels[i];
        img.data[i * 4 + 3] = 255;
    }
    ctx.putImageData(img, 0, 0);
    for (const m of c.extraction.minutiae) {
        ctx.strokeStyle = m.type === 'ending' ? '#3ACDDE' : '#f59e0b';
        ctx.lineWidth = 1.5;
        ctx.beginPath();
        ctx.arc(m.x, m.y, 4, 0, Math.PI * 2);
        ctx.moveTo(m.x, m.y);
        ctx.lineTo(m.x + Math.cos(m.angle) * 10, m.y + Math.sin(m.angle) * 10);
        ctx.stroke();
    }
}

function keep(slot: 'A' | 'B'): void {
    if (!last.value) {
        return;
    }
    const t: FingerTemplate = {
        ...last.value.extraction,
        minutiae: [...last.value.extraction.minutiae],
    };
    if (slot === 'A') {
        slotA.value = t;
    } else {
        slotB.value = t;
    }
    comparison.value =
        slotA.value && slotB.value ? match(slotB.value, slotA.value) : null;
}
</script>

<template>
    <div class="flex flex-col gap-6">
        <PageHeader
            title="Diagnóstico de huella"
            description="Prueba del lector U.are.U en esta PC."
            :icon="Fingerprint"
            :help="help"
        >
            <template #meta>
                <StatusBadge :status="tone" :label="READER_LABELS[state]" />
            </template>
        </PageHeader>

        <Alert v-if="!supported" variant="destructive">
            <Usb />
            <AlertTitle>Este navegador no puede usar el lector</AlertTitle>
            <AlertDescription>
                {{
                    secure
                        ? 'Usa Chrome o Edge en Windows.'
                        : 'Abre el sitio con HTTPS.'
                }}
            </AlertDescription>
        </Alert>
        <Alert v-else-if="error" variant="destructive">
            <Cable />
            <AlertTitle>Lector</AlertTitle>
            <AlertDescription>{{ error }}</AlertDescription>
        </Alert>

        <div class="grid gap-6 lg:grid-cols-[1fr_22rem]">
            <SectionCard title="Captura" :icon="ScanLine">
                <div class="flex flex-col gap-4">
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="
                                state === 'needs_permission' ||
                                state === 'no_reader' ||
                                state === 'error'
                            "
                            variant="outline"
                            :disabled="!supported"
                            @click="reader.requestPermission()"
                        >
                            <Usb /> Autorizar lector
                        </Button>
                        <Button :disabled="busy || !info" @click="capture">
                            <Spinner v-if="busy" />
                            <Fingerprint v-else />
                            Capturar
                        </Button>
                        <Button
                            variant="outline"
                            :disabled="!last"
                            @click="keep('A')"
                            >Guardar como A</Button
                        >
                        <Button
                            variant="outline"
                            :disabled="!last"
                            @click="keep('B')"
                            >Guardar como B</Button
                        >
                    </div>
                    <div
                        class="flex min-h-72 items-center justify-center overflow-hidden rounded-xl bg-white"
                    >
                        <canvas
                            ref="canvas"
                            class="max-h-[29rem] w-auto"
                            :class="{ hidden: !last }"
                            aria-label="Vista previa de la huella (sólo en esta pantalla)"
                        />
                        <p v-if="!last" class="text-sm text-muted-foreground">
                            {{ READER_LABELS[state] }}
                        </p>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        Azul: terminación · Ámbar: bifurcación. La imagen se
                        borra al salir.
                    </p>
                </div>
            </SectionCard>

            <div class="flex flex-col gap-6">
                <SectionCard title="Lector" :icon="Usb">
                    <dl class="grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
                        <dt class="text-muted-foreground">WebUSB</dt>
                        <dd>{{ supported ? 'Sí' : 'No' }}</dd>
                        <dt class="text-muted-foreground">Modelo</dt>
                        <dd>{{ info?.name ?? '—' }}</dd>
                        <dt class="text-muted-foreground">Producto</dt>
                        <dd>
                            {{
                                info
                                    ? `05BA:${info.productId.toString(16).padStart(4, '0').toUpperCase()}`
                                    : '—'
                            }}
                        </dd>
                        <dt class="text-muted-foreground">Firmware</dt>
                        <dd>{{ info?.firmware ?? '—' }}</dd>
                        <dt class="text-muted-foreground">Hardware</dt>
                        <dd>{{ info?.hardware ?? '—' }}</dd>
                        <dt class="text-muted-foreground">Serie</dt>
                        <dd class="truncate">{{ info?.serial ?? '—' }}</dd>
                    </dl>
                </SectionCard>

                <SectionCard title="Última captura" :icon="Activity">
                    <dl
                        v-if="last"
                        class="grid grid-cols-2 gap-x-3 gap-y-2 text-sm"
                    >
                        <dt class="text-muted-foreground">Calidad</dt>
                        <dd
                            :class="
                                last.extraction.quality < MIN_QUALITY
                                    ? 'text-danger'
                                    : ''
                            "
                        >
                            {{ last.extraction.quality }} / 100 (mín.
                            {{ MIN_QUALITY }})
                        </dd>
                        <dt class="text-muted-foreground">Minucias</dt>
                        <dd
                            :class="
                                last.extraction.minutiae.length < MIN_MINUTIAE
                                    ? 'text-danger'
                                    : ''
                            "
                        >
                            {{ last.extraction.minutiae.length }} (mín.
                            {{ MIN_MINUTIAE }})
                        </dd>
                        <dt class="text-muted-foreground">Cobertura</dt>
                        <dd>
                            {{ Math.round(last.extraction.coverage * 100) }} %
                        </dd>
                        <dt class="text-muted-foreground">Coherencia</dt>
                        <dd>{{ last.extraction.coherence.toFixed(2) }}</dd>
                        <dt class="text-muted-foreground">Cifrada</dt>
                        <dd>{{ last.encrypted ? 'Sí (descifrada)' : 'No' }}</dd>
                        <dt class="text-muted-foreground">Tiempo</dt>
                        <dd>{{ last.ms }} ms</dd>
                    </dl>
                    <p v-else class="text-sm text-muted-foreground">
                        Sin captura.
                    </p>
                </SectionCard>

                <SectionCard title="Comparar A y B" :icon="GitCompare">
                    <dl class="grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
                        <dt class="text-muted-foreground">A</dt>
                        <dd>
                            {{
                                slotA
                                    ? `${slotA.minutiae.length} minucias`
                                    : '—'
                            }}
                        </dd>
                        <dt class="text-muted-foreground">B</dt>
                        <dd>
                            {{
                                slotB
                                    ? `${slotB.minutiae.length} minucias`
                                    : '—'
                            }}
                        </dd>
                        <template v-if="comparison">
                            <dt class="text-muted-foreground">Puntaje</dt>
                            <dd>
                                {{ comparison.score }} (umbral
                                {{ DEFAULT_THRESHOLD }})
                            </dd>
                            <dt class="text-muted-foreground">Pares</dt>
                            <dd>
                                {{ comparison.pairs }} (mín. {{ MIN_PAIRS }})
                            </dd>
                            <dt class="text-muted-foreground">Resultado</dt>
                            <dd>
                                <StatusBadge
                                    :status="
                                        isMatch(comparison)
                                            ? 'active'
                                            : 'rejected'
                                    "
                                    :label="
                                        isMatch(comparison)
                                            ? 'Coincide'
                                            : 'No coincide'
                                    "
                                />
                            </dd>
                        </template>
                    </dl>
                </SectionCard>

                <SectionCard title="Bitácora" :icon="Activity">
                    <ol
                        class="flex max-h-48 flex-col gap-1 overflow-auto font-mono text-xs text-muted-foreground"
                    >
                        <li v-for="(line, i) in log" :key="i">{{ line }}</li>
                    </ol>
                </SectionCard>
            </div>
        </div>
    </div>
</template>
