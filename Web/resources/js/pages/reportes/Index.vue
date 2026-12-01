<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    ArrowRight,
    CalendarCheck2,
    ClipboardList,
    Clock3,
    FileBarChart2,
    Wallet,
} from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';
import ReportController from '@/actions/App/Http/Controllers/Web/Operacion/ReportController';
import PageHeader from '@/components/app/PageHeader.vue';
import type { ReportIndexProps } from '@/types/operacion';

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
    asistencia: CalendarCheck2,
    ausencias: ClipboardList,
    tiempo: Clock3,
    nomina: Wallet,
};

const help = [
    {
        title: 'Elige un reporte',
        text: 'Abre la vista previa con datos reales de tu alcance.',
        icon: FileBarChart2,
    },
    {
        title: 'Filtra y exporta',
        text: 'Periodo, sucursal o colaborador. Excel, PDF o CSV con folio; la descarga inicia sola al terminar.',
    },
];
</script>

<template>
    <PageHeader
        title="Reportes"
        description="Vista previa y exportación."
        :icon="FileBarChart2"
        :help="help"
    />

    <div class="grid gap-3 sm:grid-cols-2">
        <Link
            v-for="item in catalog"
            :key="item.key"
            :href="ReportController.show(item.key).url"
            class="group flex min-w-0 items-center gap-4 rounded-xl border bg-card p-5 shadow-elev-1 transition-standard hover:border-border-strong hover:shadow-elev-2 focus-visible:ring-[3px] focus-visible:ring-ring/40 focus-visible:outline-none"
        >
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary-soft text-primary-soft-foreground"
            >
                <component
                    :is="ICON[item.category] ?? FileBarChart2"
                    class="size-5"
                    aria-hidden="true"
                />
            </span>
            <span class="min-w-0 flex-1">
                <span class="block font-semibold">{{ item.title }}</span>
                <span class="block truncate text-sm text-muted-foreground">
                    {{ item.description }}
                </span>
            </span>
            <ArrowRight
                class="size-4 shrink-0 text-muted-foreground transition-transform group-hover:translate-x-0.5"
                aria-hidden="true"
            />
        </Link>
    </div>
</template>
