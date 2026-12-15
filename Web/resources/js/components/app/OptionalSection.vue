<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { cn } from '@/lib/utils';

/**
 * Sección plegable para datos opcionales (cerrada por defecto).
 */
withDefaults(defineProps<{ title?: string; defaultOpen?: boolean }>(), {
    title: 'Más datos (opcional)',
    defaultOpen: false,
});
</script>

<template>
    <Collapsible
        v-slot="{ open }"
        :default-open="defaultOpen"
        class="rounded-xl border border-dashed"
    >
        <CollapsibleTrigger
            class="flex w-full items-center justify-between gap-2 rounded-xl px-4 py-3 text-left text-sm font-medium text-muted-foreground transition-standard hover:bg-accent hover:text-foreground"
        >
            {{ title }}
            <ChevronDown
                :class="cn('size-4 transition-transform', open && 'rotate-180')"
                aria-hidden="true"
            />
        </CollapsibleTrigger>
        <CollapsibleContent class="px-4 pt-1 pb-4">
            <slot />
        </CollapsibleContent>
    </Collapsible>
</template>
