<script setup lang="ts">
import { Camera } from '@lucide/vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Spinner } from '@/components/ui/spinner';
import { faceChallenge, faceVerify, KioskApiError } from '../lib/kioskApi';
import type { KioskCredentials } from '../types';

/**
 * Verificación facial con la cámara del navegador (mismo servicio facial y reto de
 * prueba de vida que el kiosco de la app). Emite el id de la verificación vigente.
 */
const props = defineProps<{ credentials: KioskCredentials }>();
const emit = defineEmits<{
    verified: [id: string];
    failed: [message: string];
}>();

const FRAMES = 8;
const STEP_MS = 1600;

const video = ref<HTMLVideoElement | null>(null);
const instruction = ref('Mira a la cámara');
const busy = ref(true);
let stream: MediaStream | null = null;

function stop(): void {
    stream?.getTracks().forEach((t) => t.stop());
    stream = null;
}

function grab(): Promise<Blob | null> {
    const v = video.value;
    if (!v || !v.videoWidth) {
        return Promise.resolve(null);
    }
    const canvas = document.createElement('canvas');
    const scale = Math.min(1, 720 / v.videoWidth);
    canvas.width = Math.round(v.videoWidth * scale);
    canvas.height = Math.round(v.videoHeight * scale);
    const ctx = canvas.getContext('2d');
    if (!ctx) {
        return Promise.resolve(null);
    }
    // Espejado como la vista selfie (`mirrored = 1`).
    ctx.translate(canvas.width, 0);
    ctx.scale(-1, 1);
    ctx.drawImage(v, 0, 0, canvas.width, canvas.height);

    return new Promise((resolve) =>
        canvas.toBlob((b) => resolve(b), 'image/jpeg', 0.85),
    );
}

const wait = (ms: number) => new Promise((r) => setTimeout(r, ms));

async function run(): Promise<void> {
    try {
        stream = await navigator.mediaDevices.getUserMedia({
            video: { facingMode: 'user', width: { ideal: 1280 } },
            audio: false,
        });
    } catch {
        emit('failed', 'No hay cámara disponible. Usa la lista del gerente.');

        return;
    }
    if (video.value) {
        video.value.srcObject = stream;
        await video.value.play().catch(() => undefined);
    }

    try {
        const challenge = await faceChallenge(props.credentials);
        busy.value = false;
        const start = performance.now();
        const frames: Blob[] = [];
        const offsets: number[] = [];
        const steps = challenge.steps.length ? challenge.steps : [];
        const total = Math.max(1, steps.length) * STEP_MS;
        const every = total / FRAMES;

        for (let i = 0; i < FRAMES; i++) {
            const step =
                steps[
                    Math.min(
                        steps.length - 1,
                        Math.floor((i * every) / STEP_MS),
                    )
                ];
            if (step) {
                instruction.value = step.label;
            }
            await wait(every);
            const blob = await grab();
            if (blob) {
                frames.push(blob);
                offsets.push(Math.round(performance.now() - start));
            }
        }

        busy.value = true;
        instruction.value = 'Verificando…';
        const result = await faceVerify(
            props.credentials,
            challenge.id,
            frames,
            offsets,
        );
        stop();
        if (result.result === 'match') {
            emit('verified', result.id);
        } else {
            emit('failed', 'No se pudo verificar tu rostro. Intenta de nuevo.');
        }
    } catch (e) {
        stop();
        emit(
            'failed',
            e instanceof KioskApiError
                ? e.message
                : 'No se pudo verificar tu rostro.',
        );
    }
}

onMounted(run);
onBeforeUnmount(stop);
</script>

<template>
    <div class="grid justify-items-center gap-5">
        <div
            class="relative aspect-[3/4] w-72 overflow-hidden rounded-[2rem] border-4 border-brand bg-black"
        >
            <video
                ref="video"
                class="size-full -scale-x-100 object-cover"
                playsinline
                muted
            />
            <Camera
                v-if="busy"
                class="absolute inset-0 m-auto size-12 text-white/30"
                aria-hidden="true"
            />
        </div>
        <p
            class="flex items-center gap-2 text-2xl font-semibold text-white"
            aria-live="assertive"
        >
            <Spinner v-if="busy" class="size-5 text-brand" />
            {{ instruction }}
        </p>
    </div>
</template>
