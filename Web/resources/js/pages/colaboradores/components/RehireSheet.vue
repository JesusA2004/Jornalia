<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { UserRoundPlus } from '@lucide/vue';
import { computed, reactive, watch } from 'vue';
import EmploymentController from '@/actions/App/Http/Controllers/Web/Admin/EmploymentController';
import DatePicker from '@/components/app/DatePicker.vue';
import FormField from '@/components/app/FormField.vue';
import { todayIso } from '../lib';
import type {
    Assignment,
    AssignmentModel,
    EmployeeFormOptions,
} from '../types';
import AssignmentFields from './AssignmentFields.vue';
import FormSheet from './FormSheet.vue';

const props = defineProps<{
    employeeId: number;
    last: Assignment | null;
    lastEndsOn: string | null;
    options: EmployeeFormOptions;
}>();

const open = defineModel<boolean>('open', { default: false });

// Contrato, modalidad y razón social los asigna el servidor; el resto de la
// asignación (departamento, puesto…) se conserva de la última relación.
const form = useForm({
    starts_on: todayIso() as string | null,
});

const assignment = reactive<AssignmentModel>({
    work_center_id: null,
    branch_id: null,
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

const minDate = computed(() => {
    if (!props.lastEndsOn) {
        return undefined;
    }

    const d = new Date(`${props.lastEndsOn}T12:00:00Z`);
    d.setUTCDate(d.getUTCDate() + 1);

    return d.toISOString().slice(0, 10);
});

const str = (v: number | null | undefined) =>
    v === null || v === undefined ? null : String(v);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    form.reset();
    form.clearErrors();
    assignment.work_center_id = str(props.last?.work_center_id);
    assignment.branch_id = str(props.last?.branch_id);
    assignment.department_id = str(props.last?.department_id);
    assignment.subdepartment_id = str(props.last?.subdepartment_id);
    assignment.area_id = str(props.last?.area_id);
    assignment.position_id = str(props.last?.position_id);
    assignment.employee_group_id = str(props.last?.employee_group_id);
    assignment.supervisor_employee_id = str(props.last?.supervisor_employee_id);
    assignment.schedule_id = str(props.last?.schedule_id);
    assignment.attendance_policy_id = str(props.last?.attendance_policy_id);
});

function submit(): void {
    form.transform((data) => ({ ...data, ...assignment })).submit(
        EmploymentController.rehire(props.employeeId),
        {
            preserveScroll: true,
            onSuccess: () => {
                open.value = false;
            },
        },
    );
}
</script>

<template>
    <FormSheet
        v-model:open="open"
        title="Reingreso"
        description="Abre una nueva relación laboral; la anterior se conserva."
        :icon="UserRoundPlus"
        submit-label="Registrar reingreso"
        :processing="form.processing"
        :disabled="!form.starts_on || !assignment.branch_id"
        @submit="submit"
    >
        <div class="grid gap-5 sm:grid-cols-2">
            <FormField
                label="Fecha de reingreso"
                :error="errors.starts_on"
                required
                v-slot="{ id, invalid }"
            >
                <DatePicker
                    :id="id"
                    v-model="form.starts_on"
                    :min="minDate"
                    :invalid="invalid"
                />
            </FormField>
        </div>

        <AssignmentFields
            v-model="assignment"
            :options="options"
            :errors="errors"
            :only="['branch_id', 'schedule_id', 'supervisor_employee_id']"
            branch-required
        />
    </FormSheet>
</template>
