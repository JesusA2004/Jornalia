<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { CalendarDays, ShieldCheck, UserPlus, UserRound } from '@lucide/vue';
import { computed, reactive } from 'vue';
import EmployeeController from '@/actions/App/Http/Controllers/Web/Admin/EmployeeController';
import DatePicker from '@/components/app/DatePicker.vue';
import FormField from '@/components/app/FormField.vue';
import OptionalSection from '@/components/app/OptionalSection.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import SectionCard from '@/components/app/SectionCard.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import type { HelpStep } from '@/types';
import AssignmentFields from './components/AssignmentFields.vue';
import { todayIso } from './lib';
import type { AssignmentModel, EmployeeCreateProps } from './types';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Personal' },
            { title: 'Colaboradores', href: '/colaboradores' },
            { title: 'Nuevo' },
        ],
    },
});

const props = defineProps<EmployeeCreateProps>();

// Sólo lo indispensable. Número de empleado, contrato, modalidad, razón
// social y centro de trabajo los asigna el servidor.
const form = useForm({
    first_name: '',
    last_name: '',
    second_last_name: '',
    starts_on: todayIso() as string | null,
    birth_date: null as string | null,
    curp: '',
    rfc: '',
    nss: '',
});

const assignment = reactive<AssignmentModel>({
    work_center_id: null,
    branch_id:
        props.options.branches.length === 1
            ? props.options.branches[0].value
            : null,
    department_id: null,
    subdepartment_id: null,
    area_id: null,
    position_id: null,
    employee_group_id: null,
    supervisor_employee_id: null,
    schedule_id: null,
    attendance_policy_id: null,
});

const errors = computed(() => form.errors as Record<string, string>);

const valid = computed(() =>
    Boolean(
        form.first_name.trim() &&
        form.last_name.trim() &&
        form.starts_on &&
        assignment.branch_id,
    ),
);

function submit(): void {
    form.transform((data) => ({
        ...data,
        branch_id: assignment.branch_id,
        schedule_id: assignment.schedule_id,
        supervisor_employee_id: assignment.supervisor_employee_id,
        curp: props.can.sensitive ? data.curp : '',
        rfc: props.can.sensitive ? data.rfc : '',
        nss: props.can.sensitive ? data.nss : '',
    })).submit(EmployeeController.store(), { preserveScroll: true });
}

const help: HelpStep[] = [
    {
        title: 'Datos mínimos',
        text: 'Nombre, sucursal y fecha de ingreso. El número de empleado se genera solo.',
        icon: UserRound,
    },
    {
        title: 'Fecha de ingreso',
        text: 'Es la base de la antigüedad y las vacaciones.',
        icon: CalendarDays,
    },
    {
        title: 'Datos oficiales',
        text: 'CURP, RFC y NSS son opcionales, se guardan cifrados y sólo los ve quien tiene permiso.',
        icon: ShieldCheck,
    },
];
</script>

<template>
    <PageHeader
        title="Nuevo colaborador"
        description="Sólo lo indispensable."
        :icon="UserPlus"
        :back-href="EmployeeController.index.url()"
        back-label="Colaboradores"
        :help="help"
        help-title="Alta de colaborador"
    />

    <form class="grid max-w-5xl gap-6" novalidate @submit.prevent="submit">
        <SectionCard title="Colaborador" :icon="UserRound" divided>
            <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                <FormField
                    label="Nombre(s)"
                    :error="errors.first_name"
                    required
                    v-slot="{ id, invalid }"
                >
                    <Input
                        :id="id"
                        v-model="form.first_name"
                        autocomplete="off"
                        :aria-invalid="invalid || undefined"
                        v-focus
                    />
                </FormField>
                <FormField
                    label="Apellido paterno"
                    :error="errors.last_name"
                    required
                    v-slot="{ id, invalid }"
                >
                    <Input
                        :id="id"
                        v-model="form.last_name"
                        autocomplete="off"
                        :aria-invalid="invalid || undefined"
                    />
                </FormField>
                <FormField
                    label="Apellido materno"
                    :error="errors.second_last_name"
                    hint="Opcional"
                    v-slot="{ id, invalid }"
                >
                    <Input
                        :id="id"
                        v-model="form.second_last_name"
                        autocomplete="off"
                        :aria-invalid="invalid || undefined"
                    />
                </FormField>
                <FormField
                    label="Fecha de ingreso"
                    :error="errors.starts_on"
                    required
                    v-slot="{ id, invalid }"
                >
                    <DatePicker
                        :id="id"
                        v-model="form.starts_on"
                        dropdowns
                        :invalid="invalid"
                    />
                </FormField>
            </div>

            <AssignmentFields
                v-model="assignment"
                class="mt-5 lg:grid-cols-3"
                :options="options"
                :errors="errors"
                :only="['branch_id', 'schedule_id', 'supervisor_employee_id']"
                branch-required
            />

            <OptionalSection title="Datos oficiales (opcional)" class="mt-6">
                <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
                    <FormField
                        label="Fecha de nacimiento"
                        :error="errors.birth_date"
                        v-slot="{ id, invalid }"
                    >
                        <DatePicker
                            :id="id"
                            v-model="form.birth_date"
                            :max="todayIso()"
                            dropdowns
                            clearable
                            :invalid="invalid"
                        />
                    </FormField>
                    <template v-if="can.sensitive">
                        <FormField
                            label="CURP"
                            :error="errors.curp"
                            v-slot="{ id, invalid }"
                        >
                            <Input
                                :id="id"
                                v-model="form.curp"
                                maxlength="18"
                                class="font-mono uppercase"
                                autocomplete="off"
                                :aria-invalid="invalid || undefined"
                            />
                        </FormField>
                        <FormField
                            label="RFC"
                            :error="errors.rfc"
                            v-slot="{ id, invalid }"
                        >
                            <Input
                                :id="id"
                                v-model="form.rfc"
                                maxlength="13"
                                class="font-mono uppercase"
                                autocomplete="off"
                                :aria-invalid="invalid || undefined"
                            />
                        </FormField>
                        <FormField
                            label="NSS"
                            :error="errors.nss"
                            v-slot="{ id, invalid }"
                        >
                            <Input
                                :id="id"
                                v-model="form.nss"
                                maxlength="11"
                                inputmode="numeric"
                                class="font-mono"
                                autocomplete="off"
                                :aria-invalid="invalid || undefined"
                            />
                        </FormField>
                    </template>
                </div>
            </OptionalSection>
        </SectionCard>

        <div class="flex justify-end">
            <Button
                type="submit"
                size="lg"
                :disabled="form.processing || !valid"
            >
                <Spinner v-if="form.processing" />
                <UserPlus v-else aria-hidden="true" />
                Dar de alta
            </Button>
        </div>
    </form>
</template>
