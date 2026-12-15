<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Camera,
    CheckCircle2,
    ClipboardList,
    KeyRound,
    Maximize,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Spinner } from '@/components/ui/spinner';
import { BRAND } from '@/lib/brand';
import RollCallFlow from './components/RollCallFlow.vue';
import SelfPunchFlow from './components/SelfPunchFlow.vue';
import {
    activate,
    forgetKiosk,
    KioskApiError,
    kioskToken,
    status,
} from './lib/kioskApi';
import { PUNCH_LABELS } from './types';
import type { KioskPunchReceipt, KioskStatus } from './types';

/**
 * Kiosco web de sucursal (tableta o PC con cualquier navegador). Se vincula con
 * el código de Dispositivos › Kioscos. Identificación por módulos: rostro
 * (cámara), código (número + NIP) y lista del gerente.
 */
type Mode = 'home' | 'face' | 'code' | 'roll_call' | 'done';

const IDLE_MS = 60_000;
const DONE_MS = 6_000;

const kiosk = ref<KioskStatus | null>(null);
const loading = ref(true);
const activationCode = ref('');
const activationError = ref<string | null>(null);
const activating = ref(false);
const mode = ref<Mode>('home');
const receipt = ref<KioskPunchReceipt | null>(null);
const now = ref(new Date());
const hasCamera = ref(false);
let clock: number | undefined;
let idle: number | undefined;

const time = computed(() =>
    now.value.toLocaleTimeString('es-MX', {
        hour: '2-digit',
        minute: '2-digit',
        timeZone: kiosk.value?.organization.timezone ?? undefined,
    }),
);
const date = computed(() =>
    now.value.toLocaleDateString('es-MX', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        timeZone: kiosk.value?.organization.timezone ?? undefined,
    }),
);

function home(): void {
    mode.value = 'home';
    receipt.value = null;
}

function touchIdle(): void {
    window.clearTimeout(idle);
    if (mode.value !== 'home') {
        idle = window.setTimeout(
            home,
            mode.value === 'done' ? DONE_MS : IDLE_MS,
        );
    }
}

function start(m: Mode): void {
    mode.value = m;
    touchIdle();
}

function onDone(r: KioskPunchReceipt): void {
    receipt.value = r;
    mode.value = 'done';
    touchIdle();
}

async function load(): Promise<void> {
    loading.value = true;
    try {
        kiosk.value = kioskToken() ? await status() : null;
    } catch (e) {
        if (e instanceof KioskApiError && e.status === 401) {
            forgetKiosk();
        }
        kiosk.value = null;
    } finally {
        loading.value = false;
    }
}

async function submitActivation(): Promise<void> {
    activating.value = true;
    activationError.value = null;
    try {
        kiosk.value = await activate(activationCode.value.trim());
    } catch (e) {
        activationError.value =
            e instanceof KioskApiError ? e.message : 'No se pudo activar.';
    } finally {
        activating.value = false;
    }
}

function fullscreen(): void {
    void document.documentElement.requestFullscreen?.().catch(() => undefined);
}

onMounted(async () => {
    clock = window.setInterval(() => (now.value = new Date()), 1000);
    window.addEventListener('pointerdown', touchIdle);
    hasCamera.value = Boolean(
        (
            await navigator.mediaDevices?.enumerateDevices?.().catch(() => [])
        )?.some((d) => d.kind === 'videoinput'),
    );
    await load();
});

onBeforeUnmount(() => {
    window.clearInterval(clock);
    window.clearTimeout(idle);
    window.removeEventListener('pointerdown', touchIdle);
});
</script>

<template>
    <Head title="Kiosco" />
    <div
        class="flex min-h-svh flex-col bg-[#05070a] text-white select-none"
        style="
            background-image: radial-gradient(
                circle at 50% -20%,
                rgb(58 205 222 / 0.18),
                transparent 60%
            );
        "
    >
        <header class="flex items-center justify-between gap-4 px-6 py-4">
            <span class="rounded-2xl bg-white px-4 py-2">
                <img
                    :src="BRAND.logoUrl"
                    :alt="BRAND.product"
                    class="h-8 w-auto"
                />
            </span>
            <div class="text-right">
                <p class="text-3xl font-semibold tabular-nums">{{ time }}</p>
                <p class="text-sm text-white/60 capitalize">{{ date }}</p>
            </div>
        </header>

        <main class="flex flex-1 items-center justify-center px-6 pb-10">
            <Spinner v-if="loading" class="size-10 text-brand" />

            <!-- Vinculación con el código de Dispositivos › Kioscos -->
            <form
                v-else-if="!kiosk"
                class="grid w-full max-w-md gap-5 text-center"
                @submit.prevent="submitActivation"
            >
                <h1 class="text-3xl font-semibold">Vincular kiosco</h1>
                <p class="text-white/60">Código de Dispositivos › Kioscos</p>
                <input
                    v-model="activationCode"
                    v-focus
                    class="h-16 rounded-2xl border border-white/15 bg-white/5 text-center text-3xl tracking-[0.25em] uppercase outline-none focus:border-brand"
                    placeholder="XXXXX-XXXXX"
                    aria-label="Código de activación"
                    autocomplete="off"
                />
                <p v-if="activationError" class="text-red-300">
                    {{ activationError }}
                </p>
                <button
                    type="submit"
                    class="flex h-14 items-center justify-center gap-2 rounded-2xl bg-brand text-lg font-bold text-brand-foreground disabled:opacity-40"
                    :disabled="!activationCode || activating"
                >
                    <Spinner v-if="activating" class="size-5" />
                    Activar
                </button>
            </form>

            <!-- Inicio -->
            <div
                v-else-if="mode === 'home'"
                class="grid w-full max-w-3xl gap-8 text-center"
            >
                <div>
                    <p class="text-white/60">{{ kiosk.branch?.name }}</p>
                    <h1 class="mt-1 text-4xl font-semibold">
                        Registra tu asistencia
                    </h1>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <button
                        v-if="hasCamera"
                        type="button"
                        class="flex h-44 flex-col items-center justify-center gap-3 rounded-3xl bg-brand text-2xl font-semibold text-brand-foreground active:scale-95"
                        @click="start('face')"
                    >
                        <Camera class="size-12" aria-hidden="true" />
                        Con rostro
                    </button>
                    <button
                        type="button"
                        :class="[
                            'flex h-44 flex-col items-center justify-center gap-3 rounded-3xl text-2xl font-semibold active:scale-95',
                            hasCamera
                                ? 'bg-white/10 text-white'
                                : 'bg-brand text-brand-foreground',
                        ]"
                        @click="start('code')"
                    >
                        <KeyRound class="size-12" aria-hidden="true" />
                        Con código
                    </button>
                </div>
                <button
                    type="button"
                    class="mx-auto flex items-center gap-2 rounded-full bg-white/5 px-6 py-3 text-white/80 active:scale-95"
                    @click="start('roll_call')"
                >
                    <ClipboardList class="size-5" aria-hidden="true" />
                    Lista del gerente
                </button>
            </div>

            <!-- Confirmación: sólo con respuesta del servidor -->
            <div
                v-else-if="mode === 'done' && receipt"
                class="grid justify-items-center gap-4 text-center"
                role="status"
            >
                <CheckCircle2 class="size-24 text-brand" aria-hidden="true" />
                <p class="text-4xl font-semibold">
                    {{ PUNCH_LABELS[receipt.type] }}
                </p>
                <p class="text-2xl">{{ receipt.employee_name }}</p>
                <p class="text-xl text-white/70 tabular-nums">
                    {{
                        new Date(receipt.server_time).toLocaleTimeString(
                            'es-MX',
                            {
                                hour: '2-digit',
                                minute: '2-digit',
                                timeZone:
                                    kiosk.organization.timezone ?? undefined,
                            },
                        )
                    }}
                </p>
                <p
                    v-if="receipt.recorded_by_manager"
                    class="rounded-full bg-amber-400/15 px-4 py-1 text-amber-200"
                >
                    Registrado por gerente
                </p>
                <button
                    type="button"
                    class="mt-4 rounded-2xl bg-white/10 px-8 py-3 text-lg"
                    @click="home"
                >
                    Listo
                </button>
            </div>

            <!-- Módulos de identificación -->
            <div v-else class="grid w-full max-w-2xl gap-6">
                <SelfPunchFlow
                    v-if="mode === 'face' || mode === 'code'"
                    :use-camera="mode === 'face'"
                    @done="onDone"
                />
                <RollCallFlow v-else-if="mode === 'roll_call'" @done="onDone" />
                <button
                    type="button"
                    class="mx-auto flex items-center gap-2 text-white/60"
                    @click="home"
                >
                    <ArrowLeft class="size-5" aria-hidden="true" />
                    Inicio
                </button>
            </div>
        </main>

        <footer
            class="flex items-center justify-between px-6 py-3 text-xs text-white/40"
        >
            <span>{{ kiosk?.name }}</span>
            <button
                type="button"
                class="flex items-center gap-1"
                aria-label="Pantalla completa"
                @click="fullscreen"
            >
                <Maximize class="size-4" aria-hidden="true" />
            </button>
        </footer>
    </div>
</template>
