<script setup lang="ts">
import DateRangePicker from '@/components/app/DateRangePicker.vue';
import SelectField from '@/components/app/SelectField.vue';
import type {
    ReportCommonFilters,
    ReportFilterOptions,
} from '@/types/operacion';
import EmployeeMultiSelect from './EmployeeMultiSelect.vue';

/**
 * Filtros comunes a todos los reportes (ficha 05): desde–hasta, sucursal,
 * departamento, puesto, grupo, colaboradores y estado del colaborador.
 */
defineProps<{
    options: ReportFilterOptions;
    /** El periodo es obligatorio en la vista de un reporte. */
    requirePeriod?: boolean;
}>();

const filters = defineModel<ReportCommonFilters>({ required: true });
</script>

<template>
    <div class="flex flex-wrap items-center gap-2.5">
        <DateRangePicker
            v-model:start="filters.from"
            v-model:end="filters.to"
            placeholder="Desde – hasta"
            :clearable="!requirePeriod"
            class="w-auto"
        />
        <SelectField
            v-model="filters.branch_id"
            :options="options.branches"
            placeholder="Sucursal"
            prefix="Sucursal:"
            clearable
            compact
            class="w-auto"
        />
        <SelectField
            v-model="filters.department_id"
            :options="options.departments"
            placeholder="Departamento"
            prefix="Depto.:"
            clearable
            compact
            class="w-auto"
        />
        <SelectField
            v-model="filters.position_id"
            :options="options.positions"
            placeholder="Puesto"
            prefix="Puesto:"
            clearable
            compact
            class="w-auto"
        />
        <SelectField
            v-model="filters.group"
            :options="options.groups"
            :disabled="options.groups.length === 0"
            placeholder="Grupo"
            prefix="Grupo:"
            clearable
            compact
            class="w-auto"
        />
        <EmployeeMultiSelect
            v-model="filters.employee_ids"
            :options="options.employees"
            :total="options.employee_total"
        />
        <SelectField
            v-model="filters.employee_status"
            :options="options.employee_statuses"
            placeholder="Estado"
            prefix="Estado:"
            clearable
            compact
            class="w-auto"
        />
    </div>
</template>
