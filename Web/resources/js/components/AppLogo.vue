<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
import { BRAND } from '@/lib/brand';
import { cn } from '@/lib/utils';

/**
 * Logotipos oficiales Mr. Lana + mr.clock (archivos de marca sin modificar),
 * separados por una línea fina, como en el diseño aprobado por RH.
 */
const props = withDefaults(
    defineProps<{
        /** Altura de los logotipos. */
        size?: 'sm' | 'md' | 'lg' | 'xl';
        /** Muestra el logotipo del sistema (mr.clock). */
        withProduct?: boolean;
        /** Separador claro (fondos oscuros). */
        inverted?: boolean;
        class?: HTMLAttributes['class'];
    }>(),
    { size: 'md', withProduct: true, inverted: false },
);

const HEIGHTS = {
    sm: 'h-[30px]',
    md: 'h-9',
    lg: 'h-12',
    xl: 'h-16',
} as const;

const CLOCK_HEIGHTS = {
    sm: 'h-[25px]',
    md: 'h-[30px]',
    lg: 'h-10',
    xl: 'h-[54px]',
} as const;
</script>

<template>
    <span :class="cn('flex min-w-0 items-center gap-3', props.class)">
        <img
            :src="BRAND.logoUrl"
            alt="Mr. Lana"
            :class="cn('w-auto shrink-0 select-none', HEIGHTS[size])"
            draggable="false"
        />
        <template v-if="withProduct">
            <span
                aria-hidden="true"
                :class="
                    cn(
                        'h-7 w-px shrink-0',
                        inverted ? 'bg-white/15' : 'bg-border',
                    )
                "
            />
            <img
                :src="BRAND.clockLogoUrl"
                :alt="BRAND.product"
                :class="
                    cn(
                        'mt-1 w-auto shrink-0 select-none',
                        CLOCK_HEIGHTS[size],
                    )
                "
                draggable="false"
            />
        </template>
    </span>
</template>
