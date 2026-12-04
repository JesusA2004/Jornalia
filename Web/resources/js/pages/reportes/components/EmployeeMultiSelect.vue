<script setup lang="ts">
import { ChevronDown, Search } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import type { SelectOption } from '@/types';

/**
 * Selección múltiple de colaboradores para los filtros comunes de Reportes.
 * Sin selección = todos los colaboradores del alcance («Seleccionar todos (N)»).
 */
const props = defineProps<{
    options: SelectOption[];
    total: number;
}>();

const model = defineModel<string[]>({ default: () => [] });
const term = ref('');

const normalize = (text: string) =>
    text
        .toLocaleLowerCase('es')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '');

const visible = computed(() => {
    const q = normalize(term.value.trim());

    if (q === '') {
        return props.options;
    }

    return props.options.filter((o) =>
        normalize(`${o.label} ${o.description ?? ''}`).includes(q),
    );
});

const summary = computed(() => {
    const count = model.value.length;

    if (count === 0) {
        return `Seleccionar todos (${props.total})`;
    }

    if (count === 1) {
        return (
            props.options.find((o) => o.value === model.value[0])?.label ??
            '1 seleccionado'
        );
    }

    return `${count} seleccionados`;
});

const isSelected = (value: string) => model.value.includes(value);

function toggle(value: string, checked: boolean | 'indeterminate'): void {
    model.value =
        checked === true
            ? [...model.value.filter((v) => v !== value), value]
            : model.value.filter((v) => v !== value);
}
</script>

<template>
    <Popover>
        <PopoverTrigger as-child>
            <button
                type="button"
                class="inline-flex h-9 items-center gap-1.5 rounded-md border bg-card px-3 text-sm whitespace-nowrap shadow-elev-1 transition-standard outline-none hover:bg-accent/40 focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-input/30"
            >
                <span class="text-muted-foreground">Colaboradores:</span>
                <span class="max-w-56 truncate font-semibold">{{
                    summary
                }}</span>
                <ChevronDown
                    class="size-4 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
            </button>
        </PopoverTrigger>
        <PopoverContent align="start" class="w-80 p-0">
            <div class="relative border-b p-2">
                <Search
                    class="pointer-events-none absolute top-1/2 left-4.5 size-4 -translate-y-1/2 text-muted-foreground"
                    aria-hidden="true"
                />
                <Input
                    v-model="term"
                    class="h-8 pl-8"
                    placeholder="Nombre o número…"
                    aria-label="Buscar colaborador"
                />
            </div>
            <label
                class="flex cursor-pointer items-center gap-2.5 border-b px-3 py-2 text-sm font-medium hover:bg-accent/40"
            >
                <Checkbox
                    :model-value="model.length === 0"
                    @update:model-value="(v) => v === true && (model = [])"
                />
                Seleccionar todos ({{ total }})
            </label>
            <ul class="max-h-72 overflow-y-auto py-1">
                <li v-for="option in visible" :key="option.value">
                    <label
                        class="flex cursor-pointer items-center gap-2.5 px-3 py-1.5 text-sm hover:bg-accent/40"
                    >
                        <Checkbox
                            :model-value="isSelected(option.value)"
                            @update:model-value="(v) => toggle(option.value, v)"
                        />
                        <span class="min-w-0 flex-1 truncate">{{
                            option.label
                        }}</span>
                        <span
                            v-if="option.description"
                            class="numeric text-xs text-muted-foreground"
                            >{{ option.description }}</span
                        >
                    </label>
                </li>
                <li
                    v-if="visible.length === 0"
                    class="px-3 py-4 text-center text-sm text-muted-foreground"
                >
                    Sin resultados.
                </li>
            </ul>
        </PopoverContent>
    </Popover>
</template>
