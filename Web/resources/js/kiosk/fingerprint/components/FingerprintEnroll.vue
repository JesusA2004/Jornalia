<script setup lang="ts">
import { CheckCircle2, Fingerprint, ShieldCheck } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Spinner } from '@/components/ui/spinner';
import CredentialsStep from '@/pages/kiosco/components/CredentialsStep.vue';
import type { KioskCredentials } from '@/pages/kiosco/types';
import type { ConsentResponse } from '../api';
import { FingerprintApiError } from '../api';
import type { useFingerprintKiosk } from '../useFingerprintKiosk';

/**
 * Registro de huella en el kiosco: colaborador (número + NIP) → consentimiento
 * expreso → autoriza gerente o RH (`fingerprints.enroll`) → dedo → 3 capturas.
 * Sólo se envían plantillas de minucias; la imagen no sale de la pantalla.
 */
const props = defineProps<{ fp: ReturnType<typeof useFingerprintKiosk> }>();
const emit = defineEmits<{ close: [] }>();

type Step =
    | 'employee'
    | 'consent'
    | 'authorizer'
    | 'finger'
    | 'capture'
    | 'done';

const FINGERS: { value: number; label: string }[] = [
    { value: 2, label: 'Índice derecho' },
    { value: 7, label: 'Índice izquierdo' },
    { value: 3, label: 'Medio derecho' },
    { value: 8, label: 'Medio izquierdo' },
    { value: 1, label: 'Pulgar derecho' },
    { value: 6, label: 'Pulgar izquierdo' },
];

const { label } = props.fp;
const step = ref<Step>('employee');
const busy = ref(false);
const error = ref<string | null>(null);
const employee = ref<KioskCredentials | null>(null);
const authorizer = ref<KioskCredentials | null>(null);
const consent = ref<ConsentResponse | null>(null);
const finger = ref<number | null>(null);
const templates = ref<string[]>([]);
const enrolled = ref<string | null>(null);

const total = computed(() => consent.value?.captures_per_finger ?? 3);

function fail(e: unknown): void {
    error.value = e instanceof Error ? e.message : 'No se pudo completar.';
}

async function onEmployee(c: KioskCredentials): Promise<void> {
    busy.value = true;
    error.value = null;
    try {
        consent.value = await props.fp.consent(c.employee_number, c.pin);
        employee.value = c;
        step.value = 'consent';
    } catch (e) {
        fail(e);
    } finally {
        busy.value = false;
    }
}

function onAuthorizer(c: KioskCredentials): void {
    authorizer.value = c;
    step.value = 'finger';
}

async function chooseFinger(value: number): Promise<void> {
    finger.value = value;
    templates.value = [];
    step.value = 'capture';
    await captureLoop();
}

async function captureLoop(): Promise<void> {
    error.value = null;
    let failures = 0;
    while (templates.value.length < total.value) {
        const t = await props.fp.captureTemplate();
        if (!t) {
            failures++;
            const broken = [
                'error',
                'no_reader',
                'unsupported',
                'needs_permission',
            ].includes(props.fp.state.value);
            if (broken || failures >= 6) {
                error.value = broken
                    ? 'Lector no disponible.'
                    : 'No se logró una lectura clara. Prueba otro dedo.';
                templates.value = [];
                step.value = 'finger';

                return;
            }
            error.value = 'Lectura débil. Coloca el dedo plano y repite.';
            continue;
        }
        error.value = null;
        templates.value = [...templates.value, t.template];
    }
    await submit();
}

async function submit(): Promise<void> {
    if (
        !employee.value ||
        !authorizer.value ||
        !consent.value ||
        !finger.value
    ) {
        return;
    }
    busy.value = true;
    try {
        const r = await props.fp.enroll({
            employee_number: employee.value.employee_number,
            pin: employee.value.pin,
            consent_accepted: true,
            consent_sha256: consent.value.document.sha256,
            authorizer_number: authorizer.value.employee_number,
            authorizer_pin: authorizer.value.pin,
            finger: finger.value,
            templates: templates.value,
            quality: { reader: props.fp.reader.info?.name ?? null },
        });
        enrolled.value = r.finger_label;
        consent.value = {
            ...consent.value,
            fingers: [...new Set([...consent.value.fingers, r.finger])],
        };
        step.value = 'done';
        void props.fp.sync();
    } catch (e) {
        fail(e);
        if (
            e instanceof FingerprintApiError &&
            [
                'kiosk_invalid_credentials',
                'fingerprint_forbidden',
                'fingerprint_self_authorization',
            ].includes(e.code ?? '')
        ) {
            step.value = 'authorizer';
        } else {
            step.value = 'finger';
        }
    } finally {
        busy.value = false;
        templates.value = [];
    }
}
</script>

<template>
    <div class="grid gap-6 text-white">
        <CredentialsStep
            v-if="step === 'employee'"
            title="Registro de huella · colaborador"
            :busy="busy"
            :error="error"
            @done="onEmployee"
        />

        <div v-else-if="step === 'consent' && consent" class="grid gap-5">
            <h2 class="text-center text-2xl font-semibold">
                {{ consent.employee_name }}
            </h2>
            <div
                class="max-h-72 overflow-auto rounded-2xl bg-white/5 p-5 text-left text-base whitespace-pre-line text-white/85"
            >
                <p class="mb-3 flex items-center gap-2 font-semibold">
                    <ShieldCheck class="size-5 text-brand" aria-hidden="true" />
                    {{ consent.document.title }}
                    <span v-if="consent.document.version">
                        v{{ consent.document.version }}</span
                    >
                </p>
                {{ consent.document.text }}
            </div>
            <div class="grid grid-cols-2 gap-4">
                <button
                    type="button"
                    class="h-16 rounded-2xl bg-white/10 text-lg"
                    @click="emit('close')"
                >
                    No acepto
                </button>
                <button
                    type="button"
                    class="h-16 rounded-2xl bg-brand text-lg font-semibold text-brand-foreground"
                    @click="step = 'authorizer'"
                >
                    Acepto
                </button>
            </div>
        </div>

        <CredentialsStep
            v-else-if="step === 'authorizer'"
            title="Autoriza gerente o RH"
            :error="error"
            @done="onAuthorizer"
        />

        <div v-else-if="step === 'finger'" class="grid gap-5 text-center">
            <h2 class="text-2xl font-semibold">Elige el dedo</h2>
            <p v-if="error" class="text-red-300">{{ error }}</p>
            <div class="grid grid-cols-2 gap-4">
                <button
                    v-for="f in FINGERS"
                    :key="f.value"
                    type="button"
                    :class="[
                        'h-20 rounded-2xl text-lg font-semibold active:scale-95',
                        consent?.fingers.includes(f.value)
                            ? 'bg-brand/20 text-brand'
                            : 'bg-white/10',
                    ]"
                    @click="chooseFinger(f.value)"
                >
                    {{ f.label }}
                </button>
            </div>
        </div>

        <div
            v-else-if="step === 'capture'"
            class="grid justify-items-center gap-5 text-center"
        >
            <Fingerprint class="size-24 text-brand" aria-hidden="true" />
            <p class="text-3xl font-semibold" role="status">{{ label }}</p>
            <div class="flex gap-3" aria-label="Capturas">
                <span
                    v-for="i in total"
                    :key="i"
                    :class="[
                        'size-4 rounded-full',
                        i <= templates.length ? 'bg-brand' : 'bg-white/20',
                    ]"
                />
            </div>
            <p v-if="error" class="text-red-300">{{ error }}</p>
            <Spinner v-if="busy" class="size-6 text-brand" />
        </div>

        <div
            v-else-if="step === 'done'"
            class="grid justify-items-center gap-4 text-center"
        >
            <CheckCircle2 class="size-24 text-brand" aria-hidden="true" />
            <p class="text-3xl font-semibold">{{ enrolled }} registrado</p>
            <div class="flex gap-3">
                <button
                    v-if="
                        consent && consent.fingers.length < consent.max_fingers
                    "
                    type="button"
                    class="rounded-2xl bg-white/10 px-6 py-3 text-lg"
                    @click="step = 'finger'"
                >
                    Otro dedo
                </button>
                <button
                    type="button"
                    class="rounded-2xl bg-brand px-8 py-3 text-lg font-semibold text-brand-foreground"
                    @click="emit('close')"
                >
                    Terminar
                </button>
            </div>
        </div>
    </div>
</template>
