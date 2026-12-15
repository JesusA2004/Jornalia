<script setup lang="ts">
import { Delete } from '@lucide/vue';

/** Teclado numérico grande para pantallas táctiles (también acepta el teclado físico). */
const model = defineModel<string>({ required: true });
const props = withDefaults(
    defineProps<{ label: string; masked?: boolean; maxLength?: number }>(),
    { masked: false, maxLength: 12 },
);
const emit = defineEmits<{ submit: [] }>();

const KEYS = ['1', '2', '3', '4', '5', '6', '7', '8', '9'];

function press(key: string): void {
    if (model.value.length < props.maxLength) {
        model.value += key;
    }
}

function back(): void {
    model.value = model.value.slice(0, -1);
}

function onKey(event: KeyboardEvent): void {
    if (/^[0-9A-Za-z]$/.test(event.key)) {
        press(event.key.toUpperCase());
    } else if (event.key === 'Backspace') {
        back();
    } else if (event.key === 'Enter' && model.value) {
        emit('submit');
    }
}
</script>

<template>
    <div
        class="mx-auto grid w-full max-w-sm gap-4 outline-none"
        tabindex="0"
        v-focus
        @keydown="onKey"
    >
        <div class="text-center">
            <p class="text-sm tracking-wide text-white/60 uppercase">
                {{ label }}
            </p>
            <p
                class="mt-2 h-14 rounded-2xl border border-white/15 bg-white/5 text-4xl leading-[3.5rem] font-semibold tracking-[0.3em] text-white"
                aria-live="polite"
            >
                {{ masked ? '•'.repeat(model.length) : model }}
            </p>
        </div>
        <div class="grid grid-cols-3 gap-3">
            <button
                v-for="k in KEYS"
                :key="k"
                type="button"
                class="h-16 rounded-2xl bg-white/10 text-2xl font-semibold text-white transition active:scale-95 active:bg-brand active:text-brand-foreground"
                @click="press(k)"
            >
                {{ k }}
            </button>
            <button
                type="button"
                class="flex h-16 items-center justify-center rounded-2xl bg-white/5 text-white/80 active:scale-95"
                aria-label="Borrar"
                @click="back"
            >
                <Delete class="size-7" aria-hidden="true" />
            </button>
            <button
                type="button"
                class="h-16 rounded-2xl bg-white/10 text-2xl font-semibold text-white active:scale-95 active:bg-brand active:text-brand-foreground"
                @click="press('0')"
            >
                0
            </button>
            <button
                type="button"
                class="h-16 rounded-2xl bg-brand text-lg font-bold text-brand-foreground active:scale-95 disabled:opacity-40"
                :disabled="!model"
                @click="emit('submit')"
            >
                OK
            </button>
        </div>
    </div>
</template>
