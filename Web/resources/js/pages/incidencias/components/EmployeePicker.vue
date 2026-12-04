<script setup lang="ts">
import { Search } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import {
    Popover,
    PopoverAnchor,
    PopoverContent,
} from '@/components/ui/popover';
import { cn } from '@/lib/utils';
import type { IncidenceFormEmployee } from '@/types/operacion';

/**
 * Buscador de colaborador por número o nombre. Muestra la selección como
 * «0119 · Luis Torres Mendoza · Córdoba · Gestor de crédito».
 */
const props = defineProps<{
    employees: IncidenceFormEmployee[];
    id?: string;
    invalid?: boolean;
    loading?: boolean;
}>();

const model = defineModel<string | null>({ default: null });

const open = ref(false);
const query = ref('');
const input = ref<HTMLInputElement | null>(null);

const selected = computed(
    () => props.employees.find((e) => e.value === model.value) ?? null,
);

const normalize = (text: string) =>
    text
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase();

const results = computed(() => {
    const q = normalize(query.value.trim());
    const list = q
        ? props.employees.filter((e) =>
              normalize(`${e.number} ${e.name}`).includes(q),
          )
        : props.employees;

    return list.slice(0, 60);
});

const detail = (e: IncidenceFormEmployee) =>
    [e.branch, e.position].filter(Boolean).join(' · ');

function choose(e: IncidenceFormEmployee): void {
    model.value = e.value;
    open.value = false;
    query.value = '';
}

watch(open, async (value) => {
    if (value) {
        await nextTick();
        input.value?.focus();
    }
});
</script>

<template>
    <Popover v-model:open="open">
        <PopoverAnchor as-child>
            <button
                :id="id"
                type="button"
                :aria-invalid="invalid || undefined"
                :aria-expanded="open"
                aria-haspopup="listbox"
                :class="
                    cn(
                        'flex h-11 w-full items-center gap-3 rounded-lg border border-input bg-card px-4 text-left text-[0.9375rem] shadow-xs transition-standard hover:border-border-strong focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/40 focus-visible:outline-none',
                        invalid && 'border-destructive',
                    )
                "
                @click="open = !open"
            >
                <Search
                    class="size-4 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
                <span v-if="selected" class="min-w-0 truncate">
                    <span class="font-semibold text-foreground"
                        >{{ selected.number }} · {{ selected.name }}</span
                    >
                    <span
                        v-if="detail(selected)"
                        class="ml-4 text-muted-foreground"
                        >· {{ detail(selected) }}</span
                    >
                </span>
                <span v-else class="text-muted-foreground">{{
                    loading ? 'Cargando colaboradores…' : 'Número o nombre'
                }}</span>
            </button>
        </PopoverAnchor>
        <PopoverContent
            align="start"
            class="w-(--reka-popover-trigger-width) p-0"
            @open-auto-focus.prevent
        >
            <div class="flex items-center gap-2 border-b px-3">
                <Search
                    class="size-4 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
                <input
                    ref="input"
                    v-model="query"
                    type="search"
                    placeholder="Número o nombre"
                    aria-label="Buscar colaborador"
                    class="h-10 w-full bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    @keydown.enter.prevent="results[0] && choose(results[0])"
                />
            </div>
            <ul role="listbox" class="max-h-72 overflow-y-auto p-1">
                <li v-for="e in results" :key="e.value">
                    <button
                        type="button"
                        role="option"
                        :aria-selected="e.value === model"
                        :class="
                            cn(
                                'flex w-full items-baseline gap-2 rounded-md px-3 py-2 text-left text-sm hover:bg-accent',
                                e.value === model && 'bg-brand-soft',
                            )
                        "
                        @click="choose(e)"
                    >
                        <span class="font-medium"
                            >{{ e.number }} · {{ e.name }}</span
                        >
                        <span
                            v-if="detail(e)"
                            class="truncate text-xs text-muted-foreground"
                            >{{ detail(e) }}</span
                        >
                    </button>
                </li>
                <li
                    v-if="results.length === 0"
                    class="px-3 py-6 text-center text-sm text-muted-foreground"
                >
                    Sin resultados.
                </li>
            </ul>
        </PopoverContent>
    </Popover>
</template>
