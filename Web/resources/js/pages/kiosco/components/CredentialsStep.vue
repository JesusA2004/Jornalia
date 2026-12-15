<script setup lang="ts">
import { ref } from 'vue';
import { Spinner } from '@/components/ui/spinner';
import type { KioskCredentials } from '../types';
import KioskKeypad from './KioskKeypad.vue';

/**
 * Identificación por código: número de empleado + NIP. Módulo reutilizable
 * (colaborador y gerente); quien lo usa decide qué hacer con las credenciales.
 */
defineProps<{ busy?: boolean; error?: string | null; title: string }>();
const emit = defineEmits<{ done: [credentials: KioskCredentials] }>();

const step = ref<'number' | 'pin'>('number');
const number = ref('');
const pin = ref('');

function next(): void {
    if (step.value === 'number') {
        step.value = 'pin';

        return;
    }
    emit('done', { employee_number: number.value, pin: pin.value });
}

function reset(): void {
    step.value = 'number';
    number.value = '';
    pin.value = '';
}

defineExpose({ reset });
</script>

<template>
    <div class="grid gap-6">
        <h2 class="text-center text-2xl font-semibold text-white">
            {{ title }}
        </h2>
        <KioskKeypad
            v-if="step === 'number'"
            :key="'n'"
            v-model="number"
            label="Número de empleado"
            :max-length="20"
            @submit="next"
        />
        <KioskKeypad
            v-else
            :key="'p'"
            v-model="pin"
            label="NIP"
            masked
            @submit="next"
        />
        <div class="flex min-h-6 items-center justify-center gap-2">
            <Spinner v-if="busy" class="size-5 text-brand" />
            <p v-else-if="error" class="text-center text-base text-red-300">
                {{ error }}
            </p>
        </div>
        <button
            v-if="step === 'pin'"
            type="button"
            class="mx-auto text-sm text-white/60 underline"
            @click="reset"
        >
            Cambiar número
        </button>
    </div>
</template>
