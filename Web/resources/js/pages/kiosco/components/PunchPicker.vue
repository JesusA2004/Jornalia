<script setup lang="ts">
import { Coffee, LogIn, LogOut, Utensils } from '@lucide/vue';
import type { Component } from 'vue';
import { PUNCH_LABELS, PUNCH_ORDER } from '../types';
import type { PunchType } from '../types';

/** Los 4 marcajes del día como botones grandes; sólo los permitidos se habilitan. */
const props = defineProps<{
    allowed: PunchType[];
    expected: PunchType;
    disabled?: boolean;
}>();
const emit = defineEmits<{ pick: [type: PunchType] }>();

const ICONS: Record<PunchType, Component> = {
    clock_in: LogIn,
    break_start: Utensils,
    break_end: Coffee,
    clock_out: LogOut,
};

const enabled = (t: PunchType) => props.allowed.includes(t);
</script>

<template>
    <div class="grid grid-cols-2 gap-4">
        <button
            v-for="t in PUNCH_ORDER"
            :key="t"
            type="button"
            :disabled="disabled || !enabled(t)"
            :class="[
                'flex h-36 flex-col items-center justify-center gap-3 rounded-3xl text-xl font-semibold transition active:scale-95 disabled:opacity-25',
                t === expected && enabled(t)
                    ? 'bg-brand text-brand-foreground shadow-[0_0_40px_-8px] shadow-brand'
                    : 'bg-white/10 text-white',
            ]"
            @click="emit('pick', t)"
        >
            <component :is="ICONS[t]" class="size-10" aria-hidden="true" />
            {{ PUNCH_LABELS[t] }}
        </button>
    </div>
</template>
