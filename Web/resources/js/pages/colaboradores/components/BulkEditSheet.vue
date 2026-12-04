<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Users } from '@lucide/vue';
import { computed, reactive, watch } from 'vue';
import EmployeeBulkController from '@/actions/App/Http/Controllers/Web/Admin/EmployeeBulkController';
import ComboboxField from '@/components/app/ComboboxField.vue';
import DatePicker from '@/components/app/DatePicker.vue';
import FormField from '@/components/app/FormField.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';
import type { SelectOption } from '@/types';
import { todayIso } from '../lib';
import FormSheet from './FormSheet.vue';

/**
 * «Edición en grupo»: horario, sucursal, departamento o grupo de varios
 * colaboradores en una acción. Cada cambio crea una vigencia nueva (las
 * pasadas no se modifican) y queda en bitácora.
 */

type BulkField =
    | 'schedule_id'
    | 'branch_id'
    | 'department_id'
    | 'employee_group_id';

const props = defineProps<{
    employeeIds: Array<string | number>;
    options: {
        branches: SelectOption[];
        departments: SelectOption[];
        groups: SelectOption[];
        schedules: SelectOption[];
    };
}>();

const open = defineModel<boolean>('open', { default: false });
const emit = defineEmits<{ done: [] }>();

const FIELDS: Array<{
    key: BulkField;
    label: string;
    placeholder: string;
    options: () => SelectOption[];
}> = [
    {
        key: 'schedule_id',
        label: 'Horario',
        placeholder: 'Sin horario',
        options: () => props.options.schedules,
    },
    {
        key: 'branch_id',
        label: 'Sucursal',
        placeholder: 'Elige la sucursal',
        options: () => props.options.branches,
    },
    {
        key: 'department_id',
        label: 'Departamento',
        placeholder: 'Sin departamento',
        options: () => props.options.departments,
    },
    {
        key: 'employee_group_id',
        label: 'Grupo',
        placeholder: 'Sin grupo',
        options: () => props.options.groups,
    },
];

const form = useForm({
    effective_from: todayIso() as string | null,
    reason: '',
    fields: [] as BulkField[],
});

const values = reactive<Record<BulkField, string | null>>({
    schedule_id: null,
    branch_id: null,
    department_id: null,
    employee_group_id: null,
});

const errors = computed(() => form.errors as Record<string, string>);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    form.reset();
    form.clearErrors();
    values.schedule_id = null;
    values.branch_id = null;
    values.department_id = null;
    values.employee_group_id = null;
});

function toggle(field: BulkField, checked: boolean | 'indeterminate'): void {
    form.fields =
        checked === true
            ? [...form.fields.filter((f) => f !== field), field]
            : form.fields.filter((f) => f !== field);
}

const disabled = computed(
    () =>
        props.employeeIds.length === 0 ||
        form.fields.length === 0 ||
        !form.effective_from ||
        form.reason.trim().length < 3 ||
        (form.fields.includes('branch_id') && !values.branch_id),
);

function submit(): void {
    form.transform((data) => ({
        ...data,
        ...values,
        employee_ids: props.employeeIds.map(Number),
    })).submit(EmployeeBulkController.update(), {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
            emit('done');
        },
    });
}
</script>

<template>
    <FormSheet
        v-model:open="open"
        title="Edición en grupo"
        :description="`${employeeIds.length} ${employeeIds.length === 1 ? 'colaborador' : 'colaboradores'} · nueva vigencia con bitácora`"
        :icon="Users"
        submit-label="Aplicar cambios"
        :processing="form.processing"
        :disabled="disabled"
        @submit="submit"
    >
        <p
            v-if="errors.employee_ids"
            class="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger-soft-foreground"
        >
            {{ errors.employee_ids }}
        </p>

        <FormField label="¿Qué cambia?" :error="errors.fields" required>
            <div class="grid grid-cols-2 gap-2">
                <Label
                    v-for="field in FIELDS"
                    :key="field.key"
                    :class="
                        cn(
                            'flex cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2.5 text-sm font-medium transition-standard hover:bg-accent',
                            form.fields.includes(field.key) &&
                                'border-brand/40 bg-brand-soft',
                        )
                    "
                >
                    <Checkbox
                        :model-value="form.fields.includes(field.key)"
                        @update:model-value="(v) => toggle(field.key, v)"
                    />
                    {{ field.label }}
                </Label>
            </div>
        </FormField>

        <div
            v-if="form.fields.length"
            class="grid gap-4 rounded-xl border bg-surface-2 p-4"
        >
            <template v-for="field in FIELDS" :key="field.key">
                <FormField
                    v-if="form.fields.includes(field.key)"
                    :label="field.label"
                    :error="errors[field.key]"
                    :required="field.key === 'branch_id'"
                    v-slot="{ id, invalid }"
                >
                    <ComboboxField
                        :id="id"
                        v-model="values[field.key]"
                        :options="field.options()"
                        :placeholder="field.placeholder"
                        :invalid="invalid"
                        :clearable="field.key !== 'branch_id'"
                    />
                </FormField>
            </template>
        </div>

        <FormField
            label="Vigente a partir de"
            :error="errors.effective_from"
            required
            v-slot="{ id, invalid }"
        >
            <DatePicker
                :id="id"
                v-model="form.effective_from"
                :min="todayIso()"
                :invalid="invalid"
            />
        </FormField>

        <FormField
            label="Motivo"
            :error="errors.reason"
            required
            v-slot="{ id, invalid }"
        >
            <Textarea
                :id="id"
                v-model="form.reason"
                rows="3"
                placeholder="Cambio de turno, reorganización…"
                :aria-invalid="invalid || undefined"
            />
        </FormField>
    </FormSheet>
</template>
