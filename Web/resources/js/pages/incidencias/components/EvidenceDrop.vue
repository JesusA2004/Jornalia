<script setup lang="ts">
import { Check, Paperclip, Upload, X } from '@lucide/vue';
import { ref, useId } from 'vue';
import { cn } from '@/lib/utils';

/**
 * Archivo del justificante (PDF o foto): zona «Arrastra o selecciona el
 * archivo» y debajo cada archivo cargado con palomita.
 */
const props = withDefaults(
    defineProps<{
        id?: string;
        invalid?: boolean;
        maxFiles?: number;
        maxSizeMb?: number;
        label?: string;
    }>(),
    {
        invalid: false,
        maxFiles: 3,
        maxSizeMb: 10,
        label: 'Arrastra o selecciona el archivo',
    },
);

const files = defineModel<File[]>({ default: () => [] });

const ACCEPT =
    'application/pdf,image/jpeg,image/png,image/webp,image/heic,image/heif';
const inputId = props.id ?? `evidence-${useId()}`;
const dragging = ref(false);
const rejected = ref<string | null>(null);

function add(list: FileList | null): void {
    rejected.value = null;

    for (const file of Array.from(list ?? [])) {
        const okType =
            ACCEPT.split(',').includes(file.type) ||
            /\.(pdf|jpe?g|png|webp|heic|heif)$/i.test(file.name);

        if (!okType) {
            rejected.value = `«${file.name}» no es PDF ni imagen.`;
            continue;
        }

        if (file.size > props.maxSizeMb * 1024 * 1024) {
            rejected.value = `«${file.name}» excede ${props.maxSizeMb} MB.`;
            continue;
        }

        if (files.value.length >= props.maxFiles) {
            rejected.value = `Máximo ${props.maxFiles} archivos.`;
            break;
        }

        files.value = [...files.value, file];
    }
}

function onDrop(event: DragEvent): void {
    dragging.value = false;
    add(event.dataTransfer?.files ?? null);
}

function onPick(event: Event): void {
    const target = event.target as HTMLInputElement;
    add(target.files);
    target.value = '';
}

function remove(index: number): void {
    files.value = files.value.filter((_, i) => i !== index);
}
</script>

<template>
    <div class="grid gap-2.5">
        <label
            :for="inputId"
            :class="
                cn(
                    'flex h-[5.5rem] cursor-pointer items-center justify-center gap-2.5 rounded-xl border border-dashed border-brand/50 bg-brand-soft/40 px-4 text-[0.9375rem] font-medium text-brand-strong transition-standard hover:bg-brand-soft/70',
                    dragging && 'border-brand bg-brand-soft',
                    invalid && 'border-destructive',
                )
            "
            @dragover.prevent="dragging = true"
            @dragleave.prevent="dragging = false"
            @drop.prevent="onDrop"
        >
            <Upload class="size-5" aria-hidden="true" />
            {{ label }}
            <input
                :id="inputId"
                type="file"
                class="sr-only"
                :accept="ACCEPT"
                :multiple="maxFiles > 1"
                @change="onPick"
            />
        </label>

        <ul v-if="files.length > 0" class="grid gap-2">
            <li
                v-for="(file, index) in files"
                :key="`${file.name}-${index}`"
                class="group flex h-11 items-center gap-3 rounded-lg border border-brand/25 bg-brand-soft/40 px-4 text-sm"
            >
                <Paperclip
                    class="size-4 shrink-0 text-brand-strong"
                    aria-hidden="true"
                />
                <span class="min-w-0 flex-1 truncate">{{ file.name }}</span>
                <Check
                    class="size-4 shrink-0 text-brand-strong group-hover:hidden"
                    aria-label="Cargado"
                />
                <button
                    type="button"
                    class="hidden size-5 shrink-0 items-center justify-center rounded text-muted-foreground group-hover:inline-flex hover:text-foreground"
                    :aria-label="`Quitar ${file.name}`"
                    @click="remove(index)"
                >
                    <X class="size-4" aria-hidden="true" />
                </button>
            </li>
        </ul>
        <p v-if="rejected" class="text-xs text-danger-soft-foreground">
            {{ rejected }}
        </p>
    </div>
</template>
