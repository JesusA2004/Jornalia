<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    Check,
    FileDown,
    FileSignature,
    History,
    Plus,
    Search,
    TriangleAlert,
    UserMinus,
    UserPlus,
    Users,
    UserX,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import EmployeeController from '@/actions/App/Http/Controllers/Web/Admin/EmployeeController';
import EmployeeImportController from '@/actions/App/Http/Controllers/Web/Admin/EmployeeImportController';
import DataTable from '@/components/app/DataTable.vue';
import EmptyState from '@/components/app/EmptyState.vue';
import FilterBar from '@/components/app/FilterBar.vue';
import KpiTile from '@/components/app/KpiTile.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import SearchInput from '@/components/app/SearchInput.vue';
import SelectField from '@/components/app/SelectField.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useFilters } from '@/composables/useFilters';
import { formatNumber } from '@/lib/format';
import { toPaginationMeta } from '@/lib/pagination';
import type { DataTableColumn, HelpStep, SortState } from '@/types';
import BulkEditSheet from './components/BulkEditSheet.vue';
import { EMPLOYEE_STATUS } from './lib';
import type { EmployeeIndexProps, EmployeeListRow, EmployeeTab } from './types';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Personal' },
            { title: 'Colaboradores', href: '/colaboradores' },
        ],
    },
});

const props = defineProps<EmployeeIndexProps>();

const { filters, activeCount, reset, processing } = useFilters(
    {
        tab: props.filters.tab as string,
        search: props.filters.search ?? '',
        branch_id: props.filters.branch_id
            ? String(props.filters.branch_id)
            : null,
        department_id: props.filters.department_id
            ? String(props.filters.department_id)
            : null,
        group_id: props.filters.group_id
            ? String(props.filters.group_id)
            : null,
        registration: props.filters.registration ?? null,
    },
    {
        only: ['employees', 'filters', 'stats', 'tabs'],
        defaults: { search: '', tab: 'active' },
    },
);

const sort = computed<SortState | null>(() =>
    props.filters.sort
        ? {
              key: props.filters.sort,
              direction: props.filters.direction ?? 'asc',
          }
        : null,
);

const TABS: Array<{ value: EmployeeTab; label: string }> = [
    { value: 'all', label: 'Todos' },
    { value: 'active', label: 'Activos' },
    { value: 'inactive', label: 'Inactivos' },
];

const columns: DataTableColumn<EmployeeListRow>[] = [
    { key: 'employee_number', label: 'Núm.', sortable: true, class: 'w-20' },
    { key: 'name', label: 'Colaborador', sortable: true, mobile: 'title' },
    { key: 'branch', label: 'Sucursal', hideBelow: 'md' },
    { key: 'department', label: 'Departamento', hideBelow: 'lg' },
    { key: 'position', label: 'Puesto', hideBelow: 'lg' },
    { key: 'group', label: 'Grupo', hideBelow: 'xl' },
    { key: 'schedule', label: 'Horario', hideBelow: 'xl' },
    { key: 'app', label: 'App', hideBelow: 'md', class: 'w-28' },
    { key: 'agreement', label: 'Convenio', hideBelow: 'md', class: 'w-28' },
    { key: 'status', label: 'Estado', sortable: true, class: 'w-36' },
];

const registrationOptions = [
    { value: 'complete', label: 'Completo' },
    { value: 'incomplete', label: 'Incompleto' },
    { value: 'no_app', label: 'Sin app' },
    { value: 'no_agreement', label: 'Sin convenio' },
];

const pagination = computed(() => toPaginationMeta(props.employees));
const isFiltered = computed(() => activeCount.value > 0);

// «Edición en grupo»: activa la selección de filas y abre la hoja de cambios.
const bulkMode = ref(false);
const bulkOpen = ref(false);
const selected = ref<Array<string | number>>([]);

watch(bulkMode, (on) => {
    if (!on) {
        selected.value = [];
    }
});

function onBulkDone(): void {
    selected.value = [];
    bulkMode.value = false;
}

const help: HelpStep[] = [
    {
        title: 'Alta en tres pasos',
        text: 'Datos personales, relación laboral y asignación: sucursal, departamento, subdepartamento, área, puesto, grupo y horario.',
        icon: UserPlus,
    },
    {
        title: 'Edición en grupo',
        text: 'Selecciona varios colaboradores y cambia horario, sucursal, departamento o grupo con una vigencia. Queda en bitácora.',
        icon: Users,
    },
    {
        title: 'Cargar desde API',
        text: 'Carga inicial y altas y bajas desde la API de personal o un archivo. Primero revisa la vista previa y los errores; después confirma.',
        icon: History,
    },
    {
        title: 'Bajas',
        text: 'La baja cierra la relación laboral y revoca el acceso a la app ese mismo día. El historial se conserva.',
        icon: UserMinus,
    },
    {
        title: 'Alta de registro',
        text: 'Pasa a «Activo» cuando tiene la app vinculada y el convenio de registro firmado.',
        icon: FileSignature,
    },
];
/** Constancias del convenio (PDF, una por página) de la sucursal filtrada. */
const agreementsUrl = computed(() => {
    const branch = filters.branch_id
        ? `?branch_id=${encodeURIComponent(String(filters.branch_id))}`
        : '';

    return `/colaboradores/convenios/constancias${branch}`;
});
</script>

<template>
    <PageHeader
        title="Colaboradores"
        description="Expediente de asistencia: sucursal, departamento, puesto, grupo y horario."
        :icon="Users"
        :help="help"
        help-title="Colaboradores"
    >
        <template #actions>
            <Button
                v-if="can.bulk_update"
                variant="outline"
                :aria-pressed="bulkMode"
                :class="bulkMode && 'border-brand/50 bg-brand-soft'"
                @click="bulkMode = !bulkMode"
            >
                <Users aria-hidden="true" />
                Edición en grupo
            </Button>
            <Button variant="outline" as-child>
                <a :href="agreementsUrl" download>
                    <FileDown aria-hidden="true" />
                    Convenios PDF
                </a>
            </Button>
            <Button v-if="can.import" variant="outline" as-child>
                <Link :href="EmployeeImportController.create.url()">
                    <History aria-hidden="true" />
                    Cargar desde API
                </Link>
            </Button>
            <Button v-if="can.create" as-child>
                <Link :href="EmployeeController.create.url()">
                    <Plus aria-hidden="true" />
                    Nuevo colaborador
                </Link>
            </Button>
        </template>
    </PageHeader>

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <KpiTile
            label="Activos"
            :value="stats.active"
            :icon="Users"
            tone="success"
        />
        <KpiTile
            label="Altas del mes"
            :value="stats.hired_this_month"
            :icon="Plus"
            tone="success"
        />
        <KpiTile
            label="Alta de registro incompleta"
            :value="stats.registration_incomplete"
            :icon="TriangleAlert"
            tone="danger"
            hint="Sin app vinculada o sin convenio firmado"
        />
        <KpiTile
            label="Inactivos (bajas)"
            :value="stats.inactive"
            :icon="UserX"
            tone="neutral"
            hint="Acceso revocado el día de la baja"
        />
    </div>

    <p
        v-if="bulkMode && selected.length === 0"
        class="flex items-center gap-2 rounded-lg border border-brand/25 bg-brand-soft px-3 py-2 text-sm text-brand-soft-foreground"
    >
        <Users class="size-4 shrink-0" aria-hidden="true" />
        Selecciona los colaboradores que vas a editar.
    </p>

    <div>
        <DataTable
            v-model:selected="selected"
            :rows="employees.data"
            :columns="columns"
            :pagination="pagination"
            :sort="sort"
            :selectable="bulkMode"
            :loading="processing"
            :only="['employees', 'filters', 'stats', 'tabs']"
            :row-href="
                bulkMode
                    ? undefined
                    : (row) => EmployeeController.show.url(row.id)
            "
            caption="Listado de colaboradores"
            :empty-icon="isFiltered ? Search : Users"
            :empty-title="
                isFiltered ? 'Sin coincidencias' : 'Aún no hay colaboradores'
            "
            :empty-description="
                isFiltered
                    ? 'Ajusta o limpia los filtros.'
                    : 'Da de alta al primero o cárgalos desde la API.'
            "
        >
            <template #toolbar>
                <FilterBar :active-count="activeCount" @reset="reset">
                    <template #search>
                        <div class="flex flex-wrap items-center gap-2">
                            <Tabs
                                :model-value="filters.tab"
                                @update:model-value="
                                    (v) => (filters.tab = String(v))
                                "
                            >
                                <TabsList aria-label="Estado del colaborador">
                                    <TabsTrigger
                                        v-for="t in TABS"
                                        :key="t.value"
                                        :value="t.value"
                                    >
                                        {{ t.label }}
                                        <span class="numeric">{{
                                            formatNumber(tabs[t.value] ?? 0)
                                        }}</span>
                                    </TabsTrigger>
                                </TabsList>
                            </Tabs>
                            <SearchInput
                                v-model="filters.search"
                                placeholder="Nombre, número o correo"
                                :loading="processing"
                                class="w-64"
                            />
                        </div>
                    </template>
                    <SelectField
                        v-model="filters.branch_id"
                        :options="options.branches"
                        placeholder="Sucursal"
                        size="sm"
                        clearable
                    />
                    <SelectField
                        v-model="filters.department_id"
                        :options="options.departments"
                        placeholder="Departamento"
                        size="sm"
                        clearable
                    />
                    <SelectField
                        v-model="filters.group_id"
                        :options="options.groups"
                        placeholder="Grupo"
                        size="sm"
                        clearable
                    />
                    <SelectField
                        v-model="filters.registration"
                        :options="registrationOptions"
                        placeholder="Registro electrónico"
                        size="sm"
                        clearable
                    />
                </FilterBar>
            </template>

            <template #bulk-actions="{ selected: ids }">
                <Button size="sm" @click="bulkOpen = true">
                    <Users aria-hidden="true" />
                    Cambiar horario, sucursal, departamento o grupo
                    <span class="sr-only">({{ ids.length }})</span>
                </Button>
            </template>

            <template #cell-employee_number="{ row }">
                <span class="numeric text-sm">{{ row.employee_number }}</span>
            </template>
            <template #cell-name="{ row }">
                <span class="font-semibold text-foreground">{{
                    row.full_name
                }}</span>
            </template>
            <template #cell-branch="{ row }">{{ row.branch ?? '—' }}</template>
            <template #cell-department="{ row }">{{
                row.department ?? '—'
            }}</template>
            <template #cell-position="{ row }">{{
                row.position ?? '—'
            }}</template>
            <template #cell-group="{ row }">{{ row.group ?? '—' }}</template>
            <template #cell-schedule="{ row }">{{
                row.schedule ?? '—'
            }}</template>
            <template #cell-app="{ row }">
                <template v-if="row.registration">
                    <span
                        v-if="row.registration.app"
                        class="inline-flex size-7 items-center justify-center rounded-full bg-success-soft text-success-soft-foreground"
                        title="App vinculada"
                    >
                        <Check class="size-3.5" aria-hidden="true" />
                        <span class="sr-only">Vinculada</span>
                    </span>
                    <StatusBadge
                        v-else
                        label="Pendiente"
                        tone="danger"
                        :dot="false"
                        size="sm"
                    />
                </template>
            </template>
            <template #cell-agreement="{ row }">
                <template v-if="row.registration">
                    <span
                        v-if="row.registration.agreement"
                        class="inline-flex size-7 items-center justify-center rounded-full bg-success-soft text-success-soft-foreground"
                        title="Convenio firmado"
                    >
                        <Check class="size-3.5" aria-hidden="true" />
                        <span class="sr-only">Firmado</span>
                    </span>
                    <StatusBadge
                        v-else
                        label="Pendiente"
                        tone="danger"
                        :dot="false"
                        size="sm"
                    />
                </template>
            </template>
            <template #cell-status="{ row }">
                <StatusBadge
                    :status="row.display_status"
                    :label="EMPLOYEE_STATUS[row.display_status]?.label"
                    :tone="EMPLOYEE_STATUS[row.display_status]?.tone"
                    :dot="false"
                    size="sm"
                />
            </template>

            <template v-if="!isFiltered && (can.create || can.import)" #empty>
                <EmptyState
                    :icon="Users"
                    tone="brand"
                    title="Aún no hay colaboradores"
                    description="Da de alta al primero o cárgalos desde la API."
                >
                    <template #actions>
                        <Button v-if="can.import" variant="outline" as-child>
                            <Link :href="EmployeeImportController.create.url()">
                                <History aria-hidden="true" />
                                Cargar desde API
                            </Link>
                        </Button>
                        <Button v-if="can.create" as-child>
                            <Link :href="EmployeeController.create.url()">
                                <Plus aria-hidden="true" />
                                Nuevo colaborador
                            </Link>
                        </Button>
                    </template>
                </EmptyState>
            </template>
        </DataTable>
        <p class="px-1 pt-3 text-sm text-muted-foreground">
            Al abrir un colaborador: datos personales · relación laboral ·
            asignación (sucursal, departamento, subdepartamento, área, puesto,
            grupo, horario) · dispositivo · convenio de registro.
        </p>
    </div>

    <BulkEditSheet
        v-if="bulk"
        v-model:open="bulkOpen"
        :employee-ids="selected"
        :options="bulk"
        @done="onBulkDone"
    />
</template>
