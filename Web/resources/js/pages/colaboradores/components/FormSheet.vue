<script setup lang="ts">
import type { LucideIcon } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';

/**
 * Ventana centrada con formulario: encabezado, cuerpo desplazable y pie fijo.
 */
withDefaults(
    defineProps<{
        title: string;
        description?: string;
        icon?: LucideIcon;
        submitLabel?: string;
        processing?: boolean;
        disabled?: boolean;
        tone?: 'default' | 'danger';
    }>(),
    {
        submitLabel: 'Guardar',
        processing: false,
        disabled: false,
        tone: 'default',
    },
);

const open = defineModel<boolean>('open', { default: false });
const emit = defineEmits<{ submit: [] }>();
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="flex max-h-[90dvh] flex-col gap-0 overflow-hidden p-0 sm:max-w-2xl"
        >
            <form
                class="flex min-h-0 flex-1 flex-col"
                novalidate
                @submit.prevent="emit('submit')"
            >
                <DialogHeader class="border-b px-6 py-5">
                    <div class="flex items-center gap-3 pr-6">
                        <span
                            v-if="icon"
                            :class="[
                                'flex size-10 shrink-0 items-center justify-center rounded-xl',
                                tone === 'danger'
                                    ? 'bg-danger-soft text-danger-soft-foreground'
                                    : 'bg-brand-soft text-brand-soft-foreground',
                            ]"
                        >
                            <component
                                :is="icon"
                                class="size-5"
                                aria-hidden="true"
                            />
                        </span>
                        <div class="min-w-0">
                            <DialogTitle class="font-display text-lg">{{
                                title
                            }}</DialogTitle>
                            <DialogDescription v-if="description">{{
                                description
                            }}</DialogDescription>
                        </div>
                    </div>
                </DialogHeader>

                <div class="min-h-0 flex-1 overflow-y-auto px-6 py-6">
                    <div class="grid gap-5">
                        <slot />
                    </div>
                </div>

                <DialogFooter
                    class="flex-row justify-end gap-2 border-t bg-surface-2 px-6 py-4 sm:justify-end"
                >
                    <Button type="button" variant="ghost" @click="open = false"
                        >Cancelar</Button
                    >
                    <Button
                        type="submit"
                        :variant="tone === 'danger' ? 'destructive' : 'default'"
                        :disabled="processing || disabled"
                    >
                        <Spinner v-if="processing" />
                        {{ submitLabel }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
