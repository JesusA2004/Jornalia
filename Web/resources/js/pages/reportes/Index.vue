<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    ArrowRight,
    CalendarDays,
    ChartColumnBig,
    ClipboardList,
    FileText,
    Fingerprint,
    Pencil,
    Scale,
    Timer,
} from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';
import { reactive, watch } from 'vue';
import ReportController from '@/actions/App/Http/Controllers/Web/Operacion/ReportController';
import PageHeader from '@/components/app/PageHeader.vue';
import { cleanQuery } from '@/lib/pagination';
import type { ReportCommonFilters, ReportIndexProps } from '@/types/operacion';
import CommonFilters from './components/CommonFilters.vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Análisis' },
            { title: 'Reportes', href: '/reportes' },
        ],
    },
});

defineProps<ReportIndexProps>();

const ICON: Record<string, LucideIcon> = {
    registro_asistencia: ClipboardList,
    asistencia_detallada: CalendarDays,
    entradas_salidas: Fingerprint,
    lista_semanal: Pencil,
    incidencias: FileText,
    horas_extra: Timer,
    noi_incidencias: FileText,
    inspeccion_laboral: Scale,
};

// Los filtros comunes se conservan durante la sesión y viajan a cada reporte.
const STORAGE_KEY = 'reportes.filtros';
const EMPTY: ReportCommonFilters = {
    from: null,
    to: null,
    branch_id: null,
    department_id: null,
    position_id: null,
    group: null,
    employee_ids: [],
    employee_status: null,
};

function restore(): ReportCommonFilters {
    try {
        const saved = sessionStorage.getItem(STORAGE_KEY);

        return saved ? { ...EMPTY, ...JSON.parse(saved) } : { ...EMPTY };
    } catch {
        return { ...EMPTY };
    }
}

const filters = reactive<ReportCommonFilters>(restore());

watch(
    filters,
    (value) => {
        try {
            sessionStorage.setItem(STORAGE_KEY, JSON.stringify(value));
        } catch {
            // Almacenamiento no disponible: los filtros sólo viven en la página.
        }
    },
    { deep: true },
);

const hrefFor = (key: string) =>
    ReportController.show(key, { query: cleanQuery({ ...filters }) }).url;

const help = [
    {
        title: 'Filtros comunes',
        text: 'Lo que elijas abajo se aplica al reporte que abras.',
        icon: ChartColumnBig,
    },
    {
        title: 'Exporta',
        text: 'Excel, PDF o CSV con encabezado institucional, folio y huella.',
    },
    {
        title: 'Lista semanal',
        text: 'PDF por lote, una hoja por colaborador. Registra las listas firmadas para controlar las pendientes.',
        icon: Pencil,
    },
];
</script>

<template>
    <PageHeader
        title="Reportes"
        description="Vista previa y exportación en Excel, PDF y CSV."
        :icon="ChartColumnBig"
        :help="help"
    />

    <div class="grid gap-4 lg:grid-cols-2">
        <Link
            v-for="item in catalog"
            :key="item.key"
            :href="hrefFor(item.key)"
            class="group flex min-w-0 items-center gap-4 rounded-xl border bg-card px-5 py-6 shadow-elev-1 transition-standard hover:border-border-strong hover:shadow-elev-2 focus-visible:ring-[3px] focus-visible:ring-ring/40 focus-visible:outline-none"
        >
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-full bg-primary-soft text-primary-soft-foreground"
            >
                <component
                    :is="ICON[item.key] ?? FileText"
                    class="size-5"
                    aria-hidden="true"
                />
            </span>
            <span class="min-w-0 flex-1">
                <span class="block text-base font-semibold">{{
                    item.title
                }}</span>
                <span class="mt-0.5 block text-sm text-muted-foreground">
                    {{ item.description }}
                </span>
            </span>
            <ArrowRight
                class="size-4 shrink-0 text-muted-foreground transition-transform group-hover:translate-x-0.5"
                aria-hidden="true"
            />
        </Link>
    </div>

    <section
        class="mt-4 rounded-xl border bg-card px-5 py-5 shadow-elev-1"
        aria-labelledby="filtros-comunes"
    >
        <h2 id="filtros-comunes" class="mb-3 text-sm font-semibold">
            Filtros comunes a todos los reportes
        </h2>
        <CommonFilters v-model="filters" :options="options" />
    </section>
</template>
