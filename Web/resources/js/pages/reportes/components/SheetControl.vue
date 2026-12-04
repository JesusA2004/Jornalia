<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, FileUp, Printer } from '@lucide/vue';
import { computed, ref } from 'vue';
import EmptyState from '@/components/app/EmptyState.vue';
import FileDropzone from '@/components/app/FileDropzone.vue';
import FormField from '@/components/app/FormField.vue';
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
import { Textarea } from '@/components/ui/textarea';
import { formatDate } from '@/lib/format';
import type { ReportSheetControl } from '@/types/operacion';

/**
 * Control de firma de la lista semanal (ficha 06): qué hojas impresas se
 * entregaron firmadas (con su escaneo) y cuáles siguen pendientes.
 */
const props = defineProps<{
    control: ReportSheetControl;
    canRegister: boolean;
}>();

type Sheet = ReportSheetControl['sheets'][number];

const open = ref(false);
const current = ref<Sheet | null>(null);
const files = ref<File[]>([]);
const form = useForm({ file: null as File | null, notes: '' });

const pendingFirst = computed(() => props.control.sheets);

function register(sheet: Sheet): void {
    current.value = sheet;
    files.value = [];
    form.reset();
    form.clearErrors();
    open.value = true;
}

function submit(): void {
    if (!current.value) {
        return;
    }

    form.transform((data) => ({
        ...data,
        file: files.value[0] ?? null,
        notes: data.notes.trim() || null,
    })).post(current.value.register_url, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    });
}
</script>

<template>
    <section class="rounded-xl border bg-card shadow-elev-1">
        <header
            class="flex flex-wrap items-center gap-x-6 gap-y-2 border-b px-5 py-4"
        >
            <h2 class="mr-auto text-sm font-semibold">Control de firma</h2>
            <span class="flex items-center gap-1.5 text-sm">
                <Printer
                    class="size-4 text-muted-foreground"
                    aria-hidden="true"
                />
                Emitidas
                <strong class="numeric">{{ control.summary.issued }}</strong>
            </span>
            <span class="flex items-center gap-1.5 text-sm">
                <CircleCheck
                    class="size-4 text-success-soft-foreground"
                    aria-hidden="true"
                />
                Firmadas
                <strong class="numeric">{{ control.summary.signed }}</strong>
            </span>
            <span
                :class="[
                    'flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-sm',
                    control.summary.pending > 0
                        ? 'bg-danger-soft text-danger-soft-foreground'
                        : 'text-muted-foreground',
                ]"
            >
                <CircleAlert class="size-4" aria-hidden="true" />
                Pendientes de firma
                <strong class="numeric">{{ control.summary.pending }}</strong>
            </span>
        </header>

        <EmptyState
            v-if="control.sheets.length === 0"
            :icon="Printer"
            title="Sin listas emitidas en el periodo"
            description="Exporta el PDF para imprimir y recabar firmas."
        />

        <div v-else class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead
                    class="text-left text-xs text-muted-foreground uppercase"
                >
                    <tr class="border-b">
                        <th class="px-5 py-2 font-medium">Folio</th>
                        <th class="px-3 py-2 font-medium">Colaborador</th>
                        <th class="px-3 py-2 font-medium">Semana</th>
                        <th class="px-3 py-2 font-medium">Estado</th>
                        <th class="px-5 py-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="sheet in pendingFirst"
                        :key="sheet.id"
                        class="border-b last:border-0"
                    >
                        <td class="px-5 py-2.5 numeric whitespace-nowrap">
                            {{ sheet.folio }}
                        </td>
                        <td class="px-3 py-2.5">
                            {{ sheet.employee }}
                            <span
                                v-if="sheet.employee_number"
                                class="numeric text-muted-foreground"
                                >· {{ sheet.employee_number }}</span
                            >
                        </td>
                        <td class="px-3 py-2.5 whitespace-nowrap">
                            {{ sheet.week }}
                        </td>
                        <td class="px-3 py-2.5 whitespace-nowrap">
                            <span
                                v-if="sheet.status === 'signed'"
                                class="inline-flex rounded-full bg-success-soft px-2 py-0.5 text-xs font-medium text-success-soft-foreground"
                                >Firmada ·
                                {{ formatDate(sheet.signed_at, 'date') }}</span
                            >
                            <span
                                v-else-if="sheet.overdue"
                                class="inline-flex rounded-full bg-danger-soft px-2 py-0.5 text-xs font-medium text-danger-soft-foreground"
                                >Pendiente</span
                            >
                            <span
                                v-else
                                class="inline-flex rounded-full bg-surface-2 px-2 py-0.5 text-xs font-medium text-muted-foreground"
                                >Semana en curso</span
                            >
                        </td>
                        <td class="px-5 py-2.5 text-right whitespace-nowrap">
                            <Button
                                v-if="sheet.scan_url"
                                as="a"
                                :href="sheet.scan_url"
                                variant="ghost"
                                size="sm"
                                >Ver escaneo</Button
                            >
                            <Button
                                v-if="canRegister && sheet.status !== 'signed'"
                                variant="outline"
                                size="sm"
                                @click="register(sheet)"
                            >
                                <FileUp aria-hidden="true" />
                                Registrar firmada
                            </Button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>Registrar lista firmada</DialogTitle>
                <DialogDescription v-if="current"
                    >{{ current.folio }} ·
                    {{ current.employee }}</DialogDescription
                >
            </DialogHeader>
            <form class="grid gap-4" @submit.prevent="submit">
                <FormField
                    label="Escaneo de la lista firmada"
                    :error="form.errors.file"
                    required
                >
                    <FileDropzone
                        v-model="files"
                        :multiple="false"
                        accept="image/jpeg,image/png,application/pdf"
                    />
                </FormField>
                <FormField
                    label="Observaciones"
                    hint="Opcional"
                    :error="form.errors.notes"
                    v-slot="{ id, describedBy }"
                >
                    <Textarea
                        :id="id"
                        v-model="form.notes"
                        :aria-describedby="describedBy"
                        maxlength="500"
                        rows="2"
                    />
                </FormField>
                <DialogFooter>
                    <Button type="button" variant="ghost" @click="open = false"
                        >Cancelar</Button
                    >
                    <Button
                        type="submit"
                        :disabled="form.processing || files.length === 0"
                    >
                        <Spinner v-if="form.processing" />
                        Registrar
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
