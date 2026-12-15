<script setup lang="ts">
import {
    CheckCircle2,
    CloudOff,
    Fingerprint,
    RotateCcw,
    XCircle,
} from '@lucide/vue';
import { onMounted, ref } from 'vue';
import PunchPicker from '@/pages/kiosco/components/PunchPicker.vue';
import type { PunchType } from '../sequence';
import { PUNCH_LABELS } from '../sequence';
import type { PunchOutcome, useFingerprintKiosk } from '../useFingerprintKiosk';

/**
 * Marcaje con huella: identificación 1:N local, propuesta del siguiente marcaje y
 * envío. Sin conexión queda «pendiente de sincronizar» (nunca «confirmado»).
 */
const props = defineProps<{
    fp: ReturnType<typeof useFingerprintKiosk>;
    timezone?: string | null;
}>();
const emit = defineEmits<{ close: [] }>();

const { label, state } = props.fp;
const phase = ref<'scan' | 'confirm' | 'result'>('scan');
const name = ref('');
const next = ref<{ expected: PunchType; allowed: PunchType[] } | null>(null);
const outcome = ref<PunchOutcome | null>(null);
let resolvePick: ((t: PunchType | null) => void) | null = null;

async function run(): Promise<void> {
    phase.value = 'scan';
    outcome.value = null;
    outcome.value = await props.fp.identifyAndPunch((who, proposal) => {
        name.value = who;
        next.value = proposal;
        phase.value = 'confirm';

        return new Promise((resolve) => (resolvePick = resolve));
    });
    phase.value = 'result';
}

function pick(t: PunchType | null): void {
    resolvePick?.(t);
    resolvePick = null;
    phase.value = 'scan';
}

function time(iso: string): string {
    return new Date(iso).toLocaleTimeString('es-MX', {
        hour: '2-digit',
        minute: '2-digit',
        timeZone: props.timezone ?? undefined,
    });
}

const MESSAGES: Record<string, string> = {
    no_match: 'Huella no reconocida',
    ambiguous: 'No se pudo distinguir. Usa tu código.',
    low_quality: 'Lectura débil. Coloca el dedo plano.',
    no_reader: 'Lector no disponible',
};

onMounted(run);
</script>

<template>
    <div class="grid justify-items-center gap-6 text-center text-white">
        <template v-if="phase === 'scan'">
            <div
                class="flex size-40 items-center justify-center rounded-full bg-brand/15 ring-4 ring-brand/40"
                :class="{ 'animate-pulse': state === 'place_finger' }"
            >
                <Fingerprint class="size-24 text-brand" aria-hidden="true" />
            </div>
            <p class="text-3xl font-semibold" role="status">{{ label }}</p>
        </template>

        <template v-else-if="phase === 'confirm' && next">
            <p class="text-2xl">{{ name }}</p>
            <div class="w-full max-w-xl">
                <PunchPicker
                    :allowed="next.allowed"
                    :expected="next.expected"
                    @pick="pick"
                />
            </div>
            <button
                type="button"
                class="text-white/60 underline"
                @click="pick(null)"
            >
                No soy yo
            </button>
        </template>

        <template v-else-if="outcome">
            <template v-if="outcome.status === 'confirmed'">
                <CheckCircle2 class="size-24 text-brand" aria-hidden="true" />
                <p class="text-4xl font-semibold">
                    {{ PUNCH_LABELS[outcome.type] }}
                </p>
                <p class="text-2xl">{{ outcome.name }}</p>
                <p class="text-xl text-white/70 tabular-nums">
                    {{ time(outcome.serverTime) }}
                </p>
            </template>
            <template v-else-if="outcome.status === 'queued'">
                <CloudOff class="size-24 text-amber-300" aria-hidden="true" />
                <p class="text-3xl font-semibold">
                    {{ PUNCH_LABELS[outcome.type] }} guardada
                </p>
                <p class="text-2xl">{{ outcome.name }}</p>
                <p
                    class="rounded-full bg-amber-400/15 px-4 py-1 text-amber-200"
                >
                    Sin conexión · se enviará sola
                </p>
            </template>
            <template v-else>
                <XCircle class="size-24 text-red-300" aria-hidden="true" />
                <p class="text-2xl font-semibold">
                    {{
                        outcome.status === 'rejected'
                            ? outcome.message
                            : MESSAGES[outcome.status]
                    }}
                </p>
            </template>
            <div class="flex gap-3">
                <button
                    type="button"
                    class="flex items-center gap-2 rounded-2xl bg-white/10 px-6 py-3 text-lg"
                    @click="run"
                >
                    <RotateCcw class="size-5" aria-hidden="true" />
                    Otra vez
                </button>
                <button
                    type="button"
                    class="rounded-2xl bg-brand px-8 py-3 text-lg font-semibold text-brand-foreground"
                    @click="emit('close')"
                >
                    Listo
                </button>
            </div>
        </template>
    </div>
</template>
