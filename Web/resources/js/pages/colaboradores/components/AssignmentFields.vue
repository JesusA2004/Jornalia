<script setup lang="ts">
import ComboboxField from '@/components/app/ComboboxField.vue';
import FormField from '@/components/app/FormField.vue';
import type {
    AssignmentField,
    AssignmentModel,
    EmployeeFormOptions,
} from '../types';

/**
 * Campos de asignación (sucursal, departamento, puesto, horario, jefe).
 * Se usa en alta, reingreso y movimientos. `only` limita los campos visibles.
 * «Departamento» es un solo campo: lista departamentos y subdepartamentos
 * con su ruta; el servidor separa el subdepartamento y deduce el centro de
 * trabajo de la sucursal.
 */

const props = withDefaults(
    defineProps<{
        options: EmployeeFormOptions;
        errors?: Partial<Record<string, string>>;
        only?: AssignmentField[];
        branchRequired?: boolean;
    }>(),
    { errors: () => ({}), only: undefined, branchRequired: false },
);

const model = defineModel<AssignmentModel>({ required: true });

const show = (field: AssignmentField) =>
    !props.only || props.only.includes(field);

function setDepartment(value: string | string[] | null): void {
    model.value.department_id = Array.isArray(value)
        ? (value[0] ?? null)
        : value;
    model.value.subdepartment_id = null;
}
</script>

<template>
    <div class="grid gap-5 sm:grid-cols-2">
        <FormField
            v-if="show('branch_id')"
            label="Sucursal"
            :error="errors.branch_id"
            :required="branchRequired"
            v-slot="{ id, invalid }"
        >
            <ComboboxField
                :id="id"
                v-model="model.branch_id"
                :options="options.branches"
                placeholder="Selecciona la sucursal"
                search-placeholder="Buscar sucursal…"
                empty-text="No hay sucursales activas."
                :invalid="invalid"
                :clearable="!branchRequired"
            />
        </FormField>

        <FormField
            v-if="show('department_id')"
            label="Departamento"
            :error="errors.department_id ?? errors.subdepartment_id"
            v-slot="{ id, invalid }"
        >
            <ComboboxField
                :id="id"
                :model-value="model.department_id"
                :options="options.departments"
                placeholder="Sin departamento"
                :invalid="invalid"
                clearable
                @update:model-value="setDepartment"
            />
        </FormField>

        <FormField
            v-if="show('position_id')"
            label="Puesto"
            :error="errors.position_id"
            v-slot="{ id, invalid }"
        >
            <ComboboxField
                :id="id"
                v-model="model.position_id"
                :options="options.positions"
                placeholder="Sin puesto"
                :invalid="invalid"
                clearable
            />
        </FormField>

        <FormField
            v-if="show('schedule_id')"
            label="Horario"
            :error="errors.schedule_id"
            v-slot="{ id, invalid }"
        >
            <ComboboxField
                :id="id"
                v-model="model.schedule_id"
                :options="options.schedules"
                placeholder="Sin horario"
                :invalid="invalid"
                clearable
            />
        </FormField>

        <FormField
            v-if="show('supervisor_employee_id')"
            label="Jefe inmediato"
            :error="errors.supervisor_employee_id"
            v-slot="{ id, invalid }"
        >
            <ComboboxField
                :id="id"
                v-model="model.supervisor_employee_id"
                :options="options.supervisors"
                placeholder="Sin jefe"
                search-placeholder="Buscar colaborador…"
                :invalid="invalid"
                clearable
            />
        </FormField>
    </div>
</template>
