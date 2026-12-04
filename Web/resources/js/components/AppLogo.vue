<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
import { BRAND } from '@/lib/brand';
import { cn } from '@/lib/utils';

/** Logotipo mr.clock (archivo de marca sin modificar). */
const props = withDefaults(
    defineProps<{
        size?: 'sm' | 'md' | 'lg' | 'xl';
        /** Se conserva por compatibilidad; ya no muestra un segundo logo. */
        withProduct?: boolean;
        inverted?: boolean;
        class?: HTMLAttributes['class'];
    }>(),
    { size: 'md', withProduct: true, inverted: false },
);

const HEIGHTS = {
    sm: 'h-9',
    md: 'h-11',
    lg: 'h-14',
    xl: 'h-[4.5rem]',
} as const;
</script>

<template>
    <span :class="cn('flex min-w-0 items-center', props.class)">
        <img
            :src="BRAND.logoUrl"
            :alt="BRAND.product"
            :class="cn('w-auto shrink-0 select-none', HEIGHTS[size])"
            draggable="false"
        />
    </span>
</template>
