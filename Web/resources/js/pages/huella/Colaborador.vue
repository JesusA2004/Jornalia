<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import {
    Fingerprint,
    MonitorSmartphone,
    ShieldCheck,
    ShieldOff,
    UserCheck,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import EmployeeController from '@/actions/App/Http/Controllers/Web/Admin/EmployeeController';
import FingerprintEnrollmentController from '@/actions/App/Http/Controllers/Web/Biometrics/FingerprintEnrollmentController';
import ConfirmDialog from '@/components/app/ConfirmDialog.vue';
import DateTimeDisplay from '@/components/app/DateTimeDisplay.vue';
import EmptyState from '@/components/app/EmptyState.vue';
import FormField from '@/components/app/FormField.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import SectionCard from '@/components/app/SectionCard.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import type { HelpStep } from '@/types';
import type { FingerprintPageProps, FingerprintRow } from './types';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Personal' },
            { title: 'Colaboradores', href: '/colaboradores' },
            { title: 'Huella' },
        ],
    },
});

const props = defineProps<FingerprintPageProps>();

const help: HelpStep[] = [
    {
        title: 'Dónde se registra',
        text: 'Sólo en el kiosco activado de la sucursal, con autorización de un gerente o RH.',
        icon: MonitorSmartphone,
    },
    {
        title: 'Consentimiento',
        text: 'El colaborador acepta en el kiosco el consentimiento de huella vigente (Documentos › HUELLA).',
        icon: UserCheck,
    },
    {
        title: 'Privacidad',
        text: 'Sólo se guardan plantillas de minucias cifradas; nunca imágenes de la huella.',
        icon: ShieldCheck,
    },
    {
        title: 'Revocar o cancelar',
        text: 'Revocar deja de usarla; el kiosco la quita al conectarse. Cancelar (ARCO) vacía la plantilla.',
        icon: ShieldOff,
    },
];

const activeCount = computed(
    () => props.enrollments.filter((e) => e.active).length,
);

function rowStatus(row: FingerprintRow): { status: string; label?: string } {
    if (row.template_erased_at) {
        return { status: 'revoked', label: 'Cancelada' };
    }

    return row.active ? { status: 'active' } : { status: 'revoked' };
}

const target = ref<FingerprintRow | null>(null);
const revokeOpen = ref(false);
const eraseOpen = ref(false);
const revokeForm = useForm({ reason: '' });
const eraseForm = useForm({ reason: '', confirm: false });

function askRevoke(row: FingerprintRow): void {
    target.value = row;
    revokeForm.reset();
    revokeForm.clearErrors();
    revokeOpen.value = true;
}

function askErase(row: FingerprintRow): void {
    target.value = row;
    eraseForm.reset();
    eraseForm.clearErrors();
    eraseOpen.value = true;
}

function submitRevoke(): void {
    if (!target.value) {
        return;
    }
    revokeForm.submit(
        FingerprintEnrollmentController.revoke({
            employee: props.employee.id,
            enrollment: target.value.id,
        }),
        { preserveScroll: true, onSuccess: () => (revokeOpen.value = false) },
    );
}

function submitErase(): void {
    if (!target.value) {
        return;
    }
    eraseForm.submit(
        FingerprintEnrollmentController.erase({
            employee: props.employee.id,
            enrollment: target.value.id,
        }),
        { preserveScroll: true, onSuccess: () => (eraseOpen.value = false) },
    );
}
</script>

<template>
    <div class="flex flex-col gap-6">
        <PageHeader
            title="Huella digital"
            :description="`${employee.full_name} · ${employee.employee_number}`"
            :icon="Fingerprint"
            :help="help"
            :back-href="EmployeeController.show(employee.id)"
            back-label="Expediente"
        >
            <template #meta>
                <StatusBadge
                    :status="activeCount ? 'active' : 'inactive'"
                    :label="
                        activeCount
                            ? `${activeCount} de 2 dedos`
                            : 'Sin registro'
                    "
                />
            </template>
        </PageHeader>

        <Alert v-if="!consentDocument">
            <ShieldCheck />
            <AlertTitle>Falta el consentimiento</AlertTitle>
            <AlertDescription
                >Publica en Documentos el consentimiento con clave HUELLA o
                BIOMETRIA.</AlertDescription
            >
        </Alert>

        <SectionCard title="Registros" :icon="Fingerprint" padding="none">
            <EmptyState
                v-if="!enrollments.length"
                :icon="Fingerprint"
                title="Sin huellas"
                description="Se registran en el kiosco de la sucursal."
            />
            <ul v-else class="divide-y">
                <li
                    v-for="row in enrollments"
                    :key="row.id"
                    class="flex flex-wrap items-center gap-4 p-4"
                >
                    <div class="flex min-w-0 flex-1 flex-col gap-1">
                        <div class="flex items-center gap-2">
                            <span class="font-medium">{{
                                row.finger_label
                            }}</span>
                            <StatusBadge v-bind="rowStatus(row)" size="sm" />
                        </div>
                        <p class="text-xs text-muted-foreground">
                            <DateTimeDisplay :value="row.consent_at" />
                            · {{ row.capture_count }} capturas ({{
                                row.minutiae.join(' / ')
                            }}
                            minucias)
                            <span v-if="row.authorized_by">
                                · autorizó {{ row.authorized_by }}</span
                            >
                        </p>
                        <p
                            v-if="row.revocation_reason"
                            class="text-xs text-muted-foreground"
                        >
                            {{ row.revocation_reason
                            }}<span v-if="row.revoked_by">
                                · {{ row.revoked_by }}</span
                            >
                        </p>
                    </div>
                    <div class="flex gap-2">
                        <Button
                            v-if="row.active"
                            size="sm"
                            variant="outline"
                            @click="askRevoke(row)"
                            >Revocar</Button
                        >
                        <Button
                            v-if="!row.template_erased_at"
                            size="sm"
                            variant="ghost"
                            @click="askErase(row)"
                            >Cancelar (ARCO)</Button
                        >
                    </div>
                </li>
            </ul>
        </SectionCard>

        <ConfirmDialog
            v-model:open="revokeOpen"
            title="Revocar huella"
            confirm-label="Revocar"
            tone="danger"
            :loading="revokeForm.processing"
            :close-on-confirm="false"
            @confirm="submitRevoke"
        >
            <FormField
                label="Motivo"
                :error="revokeForm.errors.reason"
                required
                v-slot="{ id }"
            >
                <Textarea
                    :id="id"
                    v-model="revokeForm.reason"
                    rows="3"
                    maxlength="250"
                />
            </FormField>
        </ConfirmDialog>

        <ConfirmDialog
            v-model:open="eraseOpen"
            title="Cancelar plantilla (ARCO)"
            description="Vacía la plantilla de forma definitiva."
            confirm-label="Cancelar plantilla"
            tone="danger"
            :loading="eraseForm.processing"
            :close-on-confirm="false"
            @confirm="submitErase"
        >
            <div class="flex flex-col gap-4">
                <FormField
                    label="Folio o motivo de la solicitud"
                    :error="eraseForm.errors.reason"
                    required
                    v-slot="{ id }"
                >
                    <Textarea
                        :id="id"
                        v-model="eraseForm.reason"
                        rows="3"
                        maxlength="250"
                    />
                </FormField>
                <div class="flex items-center gap-2">
                    <Checkbox
                        id="fp-erase-confirm"
                        v-model="eraseForm.confirm"
                    />
                    <Label for="fp-erase-confirm"
                        >Confirmo la cancelación</Label
                    >
                </div>
                <p v-if="eraseForm.errors.confirm" class="text-xs text-danger">
                    {{ eraseForm.errors.confirm }}
                </p>
            </div>
        </ConfirmDialog>
    </div>
</template>
