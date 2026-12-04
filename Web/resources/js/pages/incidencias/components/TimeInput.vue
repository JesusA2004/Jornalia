<script setup lang="ts">
import { Clock } from '@lucide/vue';
import { cn } from '@/lib/utils';

/** Hora HH:MM (24 h) con ícono de reloj; acepta «1030» y lo escribe «10:30». */
defineProps<{ id?: string; invalid?: boolean; placeholder?: string }>();

const model = defineModel<string | null>({ default: null });

function onInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    const digits = target.value.replace(/\D/g, '').slice(0, 4);
    const value =
        digits.length > 2 ? `${digits.slice(0, 2)}:${digits.slice(2)}` : digits;
    target.value = value;
    model.value = value || null;
}

function onBlur(): void {
    const value = model.value ?? '';
    const match = /^(\d{1,2}):?(\d{0,2})$/.exec(value);

    if (!match) {
        return;
    }

    const hours = Math.min(23, Number(match[1]));
    const minutes = Math.min(59, Number(match[2] || '0'));
    model.value = `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`;
}
</script>

<template>
    <div
        :class="
            cn(
                'flex h-11 items-center gap-3 rounded-lg border border-input bg-card px-4 shadow-xs transition-standard focus-within:border-ring focus-within:ring-3 focus-within:ring-ring/40',
                invalid && 'border-destructive',
            )
        "
    >
        <Clock
            class="size-4 shrink-0 text-muted-foreground"
            aria-hidden="true"
        />
        <input
            :id="id"
            :value="model ?? ''"
            type="text"
            inputmode="numeric"
            autocomplete="off"
            maxlength="5"
            :placeholder="placeholder ?? '10:30'"
            :aria-invalid="invalid || undefined"
            class="w-full bg-transparent numeric text-[0.9375rem] outline-none placeholder:text-muted-foreground"
            @input="onInput"
            @blur="onBlur"
        />
    </div>
</template>
