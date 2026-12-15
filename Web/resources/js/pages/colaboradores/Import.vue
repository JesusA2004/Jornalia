<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3';
import {
    CalendarDays,
    CheckCircle2,
    CloudDownload,
    Download,
    Eye,
    FileSpreadsheet,
    FileUp,
    FlaskConical,
    History,
    RefreshCw,
    TriangleAlert,
    UserMinus,
    UserPlus,
    Users,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import EmployeeController from '@/actions/App/Http/Controllers/Web/Admin/EmployeeController';
import EmployeeImportController from '@/actions/App/Http/Controllers/Web/Admin/EmployeeImportController';
import DataTable from '@/components/app/DataTable.vue';
import DateTimeDisplay from '@/components/app/DateTimeDisplay.vue';
import EmptyState from '@/components/app/EmptyState.vue';
import FileDropzone from '@/components/app/FileDropzone.vue';
import KpiTile from '@/components/app/KpiTile.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import SectionCard from '@/components/app/SectionCard.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';
import type { DataTableColumn, HelpStep } from '@/types';
import { CONFLICT_LABELS, RUN_STATUS } from './lib';
import type {
    EmployeeImportProps,
    ImportConflict,
    VacationDetail,
} from './types';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Personal' },
            { title: 'Colaboradores', href: '/colaboradores' },
            { title: 'Cargar desde API' },
        ],
    },
});

const props = defineProps<EmployeeImportProps>();

const form = useForm({
    file: null as File | null,
    dry_run: true,
});
const files = ref<File[]>([]);
const loading = ref<'preview' | 'apply' | null>(null);

const errors = computed(() => form.errors as Record<string, string>);

function upload(): void {
    form.file = files.value[0] ?? null;

    if (!form.file) {
        return;
    }

    form.transform((data) => ({
        ...data,
        dry_run: data.dry_run ? 1 : 0,
    })).submit(EmployeeImportController.store(), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            files.value = [];
            form.file = null;
        },
    });
}

/** Vista previa (no guarda nada) y confirmación de la carga desde la API. */
function load(step: 'preview' | 'apply'): void {
    router.post(
        step === 'preview'
            ? EmployeeImportController.peoplePreview.url()
            : EmployeeImportController.peopleApply.url(),
        {},
        {
            preserveScroll: true,
            onStart: () => (loading.value = step),
            onFinish: () => (loading.value = null),
        },
    );
}

const isLoad = computed(() => props.run?.source === 'people_load');

function openRun(id: number): void {
    router.get(
        EmployeeImportController.create.url({ query: { run: id } }),
        {},
        { preserveScroll: true, preserveState: true, only: ['run'] },
    );
}

const conflictColumns = computed<DataTableColumn<ImportConflict>[]>(() => [
    isLoad.value
        ? { key: 'entity', label: 'Registro', class: 'w-32' }
        : { key: 'line', label: 'Línea', class: 'w-20', numeric: true },
    { key: 'employee_number', label: 'Número', class: 'w-32', mobile: 'title' },
    { key: 'name', label: 'Nombre', hideBelow: 'md' },
    { key: 'type', label: 'Tipo', class: 'w-44' },
    { key: 'message', label: 'Detalle', mobile: 'full' },
]);

const vacationRows = computed<VacationDetail[]>(
    () => props.run?.stats.vacation_details ?? [],
);

const vacationColumns: DataTableColumn<VacationDetail>[] = [
    { key: 'employee_number', label: 'Número', class: 'w-32', mobile: 'title' },
    { key: 'name', label: 'Nombre' },
    { key: 'seniority_starts_on', label: 'Antigüedad desde', class: 'w-40' },
    { key: 'vacation_days_used', label: 'Días ya disfrutados', class: 'w-40' },
];

const runStatus = (status: string) =>
    RUN_STATUS[status] ?? { label: status, tone: 'neutral' as const };

const sourceLabel = (source: string) =>
    ({ csv: 'Archivo', people_api: 'API', people_load: 'API' })[source] ??
    source;

const help: HelpStep[] = [
    {
        title: 'Vista previa',
        text: 'Lee la API de personal sin guardar: altas, actualizaciones, bajas y errores por registro.',
        icon: Eye,
    },
    {
        title: 'Confirmar',
        text: 'Aplica la carga. Las bajas revocan el acceso a la app ese mismo día; nada se borra.',
        icon: CheckCircle2,
    },
    {
        title: 'Catálogos',
        text: 'Sucursal, departamento, subdepartamento, área, puesto y grupo se toman de la API.',
        icon: CloudDownload,
    },
    {
        title: 'Vacaciones',
        text: 'Se calculan solas por antigüedad (LFT). Si la fuente trae fecha_antiguedad o vacaciones_disfrutadas, la vista previa las muestra y se registran como saldo inicial sin duplicar.',
        icon: CalendarDays,
    },
    {
        title: 'Archivo',
        text: 'Alternativa con Excel o CSV. Simula primero; los duplicados nunca se sobrescriben.',
        icon: FileSpreadsheet,
    },
];
</script>

<template>
    <PageHeader
        title="Cargar desde API"
        description="Carga inicial y altas y bajas, con vista previa antes de confirmar."
        :icon="History"
        :back-href="EmployeeController.index.url()"
        back-label="Colaboradores"
        :help="help"
        help-title="Cargar desde API"
    />

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
        <SectionCard
            title="API de personal"
            description="Plantilla activa, altas y bajas."
            :icon="CloudDownload"
            divided
        >
            <div v-if="people.available" class="grid gap-4 sm:grid-cols-2">
                <div class="flex flex-col gap-3 rounded-xl border p-4">
                    <p class="flex items-center gap-2 text-sm font-semibold">
                        <span
                            class="flex size-6 items-center justify-center rounded-full bg-brand-soft text-xs text-brand-soft-foreground"
                            >1</span
                        >
                        Vista previa
                    </p>
                    <p class="text-sm text-muted-foreground">
                        Lee la API sin guardar cambios.
                    </p>
                    <Button
                        variant="outline"
                        class="mt-auto"
                        :disabled="loading !== null"
                        @click="load('preview')"
                    >
                        <Spinner v-if="loading === 'preview'" />
                        <Eye v-else aria-hidden="true" />
                        Generar vista previa
                    </Button>
                </div>
                <div class="flex flex-col gap-3 rounded-xl border p-4">
                    <p class="flex items-center gap-2 text-sm font-semibold">
                        <span
                            class="flex size-6 items-center justify-center rounded-full bg-brand-soft text-xs text-brand-soft-foreground"
                            >2</span
                        >
                        Confirmar carga
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{
                            people.can_confirm
                                ? 'Revisa los errores de la vista previa.'
                                : 'Disponible después de la vista previa.'
                        }}
                    </p>
                    <Button
                        class="mt-auto"
                        :disabled="!people.can_confirm || loading !== null"
                        @click="load('apply')"
                    >
                        <Spinner v-if="loading === 'apply'" />
                        <CheckCircle2 v-else aria-hidden="true" />
                        Confirmar carga
                    </Button>
                </div>
            </div>
            <EmptyState
                v-else
                size="sm"
                :icon="CloudDownload"
                title="API sin configurar"
                description="Configúrala en Integraciones. Mientras tanto, usa un archivo."
            />
        </SectionCard>

        <div class="grid h-fit gap-6">
            <SectionCard
                title="Importar colaboradores (Excel o CSV)"
                :icon="FileSpreadsheet"
                divided
            >
                <form class="grid gap-4" novalidate @submit.prevent="upload">
                    <FileDropzone
                        v-model="files"
                        accept=".xlsx,.csv,text/csv,text/plain,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        :multiple="false"
                        :max-files="1"
                        :max-size-mb="5"
                        :invalid="Boolean(errors.file)"
                        title="Arrastra tu Excel o CSV aquí"
                        description="Excel (.xlsx) o CSV · máx. 5 MB"
                    />
                    <p
                        v-if="errors.file"
                        class="text-sm text-danger-soft-foreground"
                    >
                        {{ errors.file }}
                    </p>
                    <Label
                        for="dry-run"
                        class="flex items-center gap-3 text-sm"
                    >
                        <Switch id="dry-run" v-model="form.dry_run" />
                        Sólo simular
                    </Label>
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="form.processing || files.length === 0"
                    >
                        <Spinner v-if="form.processing" />
                        <FlaskConical
                            v-else-if="form.dry_run"
                            aria-hidden="true"
                        />
                        <FileUp v-else aria-hidden="true" />
                        {{ form.dry_run ? 'Simular' : 'Cargar archivo' }}
                    </Button>
                    <Button variant="ghost" size="sm" as-child>
                        <a
                            :href="EmployeeImportController.template.url()"
                            download
                        >
                            <Download aria-hidden="true" />
                            Descargar plantilla Excel
                        </a>
                    </Button>
                </form>
            </SectionCard>

            <SectionCard
                title="Columnas de la plantilla"
                padding="sm"
                variant="muted"
            >
                <div class="flex flex-wrap gap-1.5">
                    <Badge
                        v-for="c in columns"
                        :key="c.key"
                        :variant="c.required ? 'default' : 'outline'"
                        class="font-mono"
                    >
                        {{ c.header }}
                    </Badge>
                </div>
                <p class="mt-3 text-xs text-muted-foreground">
                    Las resaltadas son obligatorias. Sucursal, puesto y horario
                    deben existir antes (se buscan por su clave).
                </p>
            </SectionCard>
        </div>
    </div>

    <template v-if="run">
        <SectionCard divided>
            <template #header>
                <div class="flex flex-wrap items-center gap-3">
                    <span
                        class="flex size-10 items-center justify-center rounded-xl bg-brand-soft text-brand-soft-foreground"
                    >
                        <CheckCircle2 class="size-5" aria-hidden="true" />
                    </span>
                    <div>
                        <p class="font-display text-lg font-semibold">
                            Resultado · {{ sourceLabel(run.source) }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            <DateTimeDisplay :value="run.started_at" />
                            <template v-if="run.started_by">
                                · {{ run.started_by }}</template
                            >
                        </p>
                    </div>
                    <StatusBadge
                        class="ml-auto"
                        :status="run.status"
                        :label="runStatus(run.status).label"
                        :tone="runStatus(run.status).tone"
                    />
                </div>
            </template>
            <div v-if="isLoad" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <KpiTile
                    :label="
                        run.status === 'simulated'
                            ? 'Altas por aplicar'
                            : 'Altas'
                    "
                    :value="run.stats.created ?? 0"
                    :icon="UserPlus"
                    tone="success"
                />
                <KpiTile
                    label="Actualizados"
                    :value="run.stats.updated ?? 0"
                    :hint="`Catálogos: ${(run.stats.catalogs_created ?? 0) + (run.stats.catalogs_updated ?? 0)}`"
                    :icon="RefreshCw"
                    tone="info"
                />
                <KpiTile
                    :label="
                        run.status === 'simulated'
                            ? 'Bajas por aplicar'
                            : 'Bajas'
                    "
                    :value="run.stats.terminated ?? 0"
                    :icon="UserMinus"
                    tone="neutral"
                />
                <KpiTile
                    label="Errores"
                    :value="run.stats.conflicts ?? 0"
                    :icon="TriangleAlert"
                    :tone="
                        (run.stats.conflicts ?? 0) > 0 ? 'danger' : 'neutral'
                    "
                />
            </div>
            <div v-else class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <KpiTile
                    label="Registros"
                    :value="run.stats.total ?? 0"
                    :icon="Users"
                    tone="neutral"
                />
                <KpiTile
                    :label="
                        run.status === 'simulated' ? 'Se crearían' : 'Creados'
                    "
                    :value="run.stats.created ?? 0"
                    tone="success"
                />
                <KpiTile
                    :label="
                        run.status === 'simulated'
                            ? 'Se actualizarían'
                            : 'Actualizados'
                    "
                    :value="run.stats.updated ?? 0"
                    tone="info"
                />
                <KpiTile
                    label="Conflictos"
                    :value="run.stats.conflicts ?? 0"
                    :icon="TriangleAlert"
                    :tone="
                        (run.stats.conflicts ?? 0) > 0 ? 'warning' : 'neutral'
                    "
                />
            </div>
        </SectionCard>

        <DataTable
            v-if="vacationRows.length"
            :rows="vacationRows"
            :columns="vacationColumns"
            :row-key="(row) => `${row.employee_number}-${row.service_year}`"
            :server="false"
            caption="Antigüedad y vacaciones recibidas"
        >
            <template #cell-seniority_starts_on="{ row }">
                <span class="numeric">{{
                    row.seniority_starts_on ?? '—'
                }}</span>
            </template>
            <template #cell-vacation_days_used="{ row }">
                <span class="numeric">{{ row.vacation_days_used ?? '—' }}</span>
            </template>
        </DataTable>

        <DataTable
            v-if="run.conflicts.length"
            :rows="run.conflicts"
            :columns="conflictColumns"
            :row-key="
                (row) =>
                    `${row.entity}-${row.external_id}-${row.line}-${row.employee_number}-${row.type}-${row.message}`
            "
            :server="false"
            caption="Errores por registro"
        >
            <template #cell-entity="{ row }">
                <span class="text-sm capitalize">{{ row.entity ?? '—' }}</span>
            </template>
            <template #cell-employee_number="{ row }">
                <span class="font-mono text-xs">{{
                    row.employee_number ?? '—'
                }}</span>
            </template>
            <template #cell-type="{ row }">
                <StatusBadge
                    :label="CONFLICT_LABELS[row.type] ?? row.type"
                    :tone="
                        row.type === 'invalid' || row.type === 'source_error'
                            ? 'danger'
                            : 'warning'
                    "
                    size="sm"
                />
            </template>
        </DataTable>
        <EmptyState
            v-else-if="run.status !== 'failed'"
            :icon="CheckCircle2"
            tone="success"
            bordered
            class="rounded-2xl"
            title="Sin conflictos"
        >
            <template v-if="run.status === 'simulated'" #actions>
                <p class="text-sm text-muted-foreground">
                    {{
                        isLoad
                            ? 'Revisa los números y confirma la carga.'
                            : 'Desactiva «Sólo simular» y vuelve a cargar el archivo.'
                    }}
                </p>
            </template>
        </EmptyState>
    </template>

    <SectionCard
        title="Ejecuciones recientes"
        :icon="RefreshCw"
        divided
        padding="none"
    >
        <ul v-if="runs.length" class="divide-y">
            <li v-for="r in runs" :key="r.id">
                <button
                    type="button"
                    :class="
                        cn(
                            'flex w-full items-center gap-4 px-5 py-3 text-left text-sm transition-standard hover:bg-accent',
                            run?.id === r.id && 'bg-brand-soft/60',
                        )
                    "
                    @click="openRun(r.id)"
                >
                    <Badge variant="outline">{{ sourceLabel(r.source) }}</Badge>
                    <span class="min-w-0 flex-1">
                        <DateTimeDisplay
                            :value="r.started_at"
                            :tooltip="false"
                        />
                        <span v-if="r.started_by" class="text-muted-foreground">
                            · {{ r.started_by }}</span
                        >
                    </span>
                    <span
                        class="hidden numeric text-xs text-muted-foreground sm:inline"
                    >
                        +{{ r.stats.created ?? 0 }} · ~{{
                            r.stats.updated ?? 0
                        }}
                        · !{{ r.stats.conflicts ?? 0 }}
                    </span>
                    <StatusBadge
                        :status="r.status"
                        :label="runStatus(r.status).label"
                        :tone="runStatus(r.status).tone"
                        size="sm"
                    />
                </button>
            </li>
        </ul>
        <EmptyState v-else size="sm" :icon="FileUp" title="Aún no hay cargas" />
    </SectionCard>

    <div class="flex justify-end">
        <Button variant="ghost" as-child>
            <Link :href="EmployeeController.index.url()"
                >Ver colaboradores</Link
            >
        </Button>
    </div>
</template>
