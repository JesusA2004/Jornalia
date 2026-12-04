<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Lock, Plus, UserSearch } from '@lucide/vue';
import { computed, reactive, watch } from 'vue';
import {
    ComboboxField,
    DateRangePicker,
    EmptyState,
    StatusBadge,
} from '@/components/app';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import asistencias from '@/routes/asistencias';
import horarios from '@/routes/horarios';
import incidencias from '@/routes/incidencias';
import type { SelectOption } from '@/types';
import type { AttendanceSheet, AttendanceSheetDay } from '@/types/operacion';

/**
 * Asistencias › Por colaborador (equivale a «Registros» de Time). Sólo
 * presenta: a laborar, asistido, saldo, extra, faltas y retardos vienen
 * calculados del backend. Aquí no se agregan ni se editan marcajes.
 */

const props = defineProps<{
    sheet: AttendanceSheet;
    employees: SelectOption[];
    can: {
        capture_incidence: boolean;
        view_schedule: boolean;
        manage_schedule: boolean;
    };
}>();

type Period = AttendanceSheet['period'];

/** «177 · Lizette A. Aguilar R.» */
const employeeOptions = computed<SelectOption[]>(() =>
    props.employees.map((e) => ({
        ...e,
        label: e.description ? `${e.description} · ${e.label}` : e.label,
        description: undefined,
    })),
);

function go(query: Record<string, string | number | null | undefined>): void {
    router.get(
        asistencias.index.url(),
        Object.fromEntries(
            Object.entries({ tab: 'colaborador', ...query }).filter(
                ([, v]) => v !== null && v !== undefined && v !== '',
            ),
        ),
        { preserveScroll: true, preserveState: true, replace: true },
    );
}

function selectEmployee(value: string | string[] | null): void {
    const id = Array.isArray(value) ? value[0] : value;

    go({
        employee_id: id,
        period: props.sheet.period,
        ...(props.sheet.period === 'range'
            ? { from: props.sheet.from, to: props.sheet.to }
            : { date: props.sheet.from }),
    });
}

function selectPeriod(value: unknown): void {
    if (typeof value !== 'string' || value === props.sheet.period) {
        return;
    }

    go({
        employee_id: props.sheet.employee?.id,
        period: value as Period,
        date: props.sheet.from,
    });
}

// Rango libre: navega cuando el selector tiene inicio y fin.
const range = reactive({
    start: props.sheet.from as string | null,
    end: props.sheet.to as string | null,
});

watch(
    () => [range.start, range.end],
    ([start, end]) => {
        if (
            start &&
            end &&
            (start !== props.sheet.from || end !== props.sheet.to)
        ) {
            go({
                employee_id: props.sheet.employee?.id,
                period: 'range',
                from: start,
                to: end,
            });
        }
    },
);

watch(
    () => [props.sheet.from, props.sheet.to],
    ([from, to]) => {
        range.start = from;
        range.end = to;
    },
);

const WEEKDAY = new Intl.DateTimeFormat('es-MX', { weekday: 'short' });
const DAY_MONTH = new Intl.DateTimeFormat('es-MX', {
    day: 'numeric',
    month: 'short',
});

/** «Lun 23 nov». */
function dayLabel(date: string): string {
    const d = new Date(`${date}T12:00:00`);
    const weekday = WEEKDAY.format(d).replace('.', '');

    return `${weekday.charAt(0).toUpperCase()}${weekday.slice(1)} ${DAY_MONTH.format(d).replace('.', '')}`;
}

/** Minutos → «h:mm» con signo («-3:00»). Sólo formato; el valor viene calculado. */
function hm(minutes: number | null | undefined): string {
    if (minutes === null || minutes === undefined) {
        return '—';
    }

    const abs = Math.abs(minutes);

    return `${minutes < 0 ? '-' : ''}${Math.floor(abs / 60)}:${String(abs % 60).padStart(2, '0')}`;
}

function incidenceHref(day: AttendanceSheetDay): string {
    return incidencias.index.url({
        query: {
            nueva: 1,
            employee: props.sheet.employee?.id,
            date: day.date,
        },
    });
}

const scheduleHref = computed(() =>
    props.sheet.schedule && props.can.manage_schedule
        ? horarios.edit.url(props.sheet.schedule.id)
        : horarios.index.url(),
);

const SUMMARY_TITLE: Record<Period, string> = {
    week: 'Resumen de la semana',
    fortnight: 'Resumen de la quincena',
    month: 'Resumen del mes',
    range: 'Resumen del periodo',
};

const policies = computed(() => {
    const s = props.sheet.schedule;

    if (!s) {
        return null;
    }

    return [
        `Tolerancia ${s.tolerance_minutes} min`,
        s.break_minutes ? `comida ${s.break_minutes} min` : null,
    ]
        .filter(Boolean)
        .join(' · ');
});
</script>

<template>
    <div class="grid items-start gap-5 xl:grid-cols-[24rem_minmax(0,1fr)]">
        <div class="grid gap-5">
            <section
                class="grid gap-4 rounded-2xl border bg-card p-5 shadow-elev-1"
            >
                <div class="grid gap-2">
                    <p id="pc-colaborador" class="text-sm font-semibold">
                        Colaborador
                    </p>
                    <ComboboxField
                        :model-value="
                            sheet.employee ? String(sheet.employee.id) : null
                        "
                        :options="employeeOptions"
                        placeholder="Número o nombre"
                        search-placeholder="Buscar por número o nombre…"
                        aria-describedby="pc-colaborador"
                        @update:model-value="selectEmployee"
                    />
                </div>
                <div class="grid gap-2">
                    <p class="text-sm font-semibold">Periodo</p>
                    <DateRangePicker
                        v-model:start="range.start"
                        v-model:end="range.end"
                        :clearable="false"
                        :presets="false"
                    />
                    <ToggleGroup
                        :model-value="
                            sheet.period === 'range' ? '' : sheet.period
                        "
                        type="single"
                        variant="outline"
                        aria-label="Periodo"
                        class="w-fit"
                        @update:model-value="selectPeriod"
                    >
                        <ToggleGroupItem
                            value="week"
                            class="px-4 data-[state=on]:bg-primary data-[state=on]:text-primary-foreground"
                            >Semana</ToggleGroupItem
                        >
                        <ToggleGroupItem
                            value="fortnight"
                            class="px-4 data-[state=on]:bg-primary data-[state=on]:text-primary-foreground"
                            >Quincena</ToggleGroupItem
                        >
                        <ToggleGroupItem
                            value="month"
                            class="px-4 data-[state=on]:bg-primary data-[state=on]:text-primary-foreground"
                            >Mes</ToggleGroupItem
                        >
                    </ToggleGroup>
                </div>
            </section>

            <section
                v-if="sheet.employee"
                class="grid gap-3 rounded-2xl border bg-card p-5 shadow-elev-1"
            >
                <div>
                    <p class="text-sm font-semibold text-muted-foreground">
                        Horario asignado
                    </p>
                    <template v-if="sheet.schedule">
                        <p class="mt-1 font-semibold">
                            {{ sheet.schedule.name }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{ sheet.schedule.summary }}
                        </p>
                    </template>
                    <p v-else class="mt-1 text-sm">Sin horario asignado</p>
                </div>
                <div v-if="policies">
                    <p class="text-sm font-semibold text-muted-foreground">
                        Políticas
                    </p>
                    <p class="mt-1 text-sm">{{ policies }}</p>
                </div>
                <Button v-if="can.view_schedule" variant="outline" as-child>
                    <Link :href="scheduleHref">Ver en Horarios y turnos</Link>
                </Button>
            </section>

            <section
                v-if="sheet.employee && sheet.totals"
                class="rounded-2xl border bg-card p-5 shadow-elev-1"
            >
                <p class="mb-2 text-sm font-semibold text-muted-foreground">
                    {{ SUMMARY_TITLE[sheet.period] }}
                </p>
                <dl class="divide-y text-sm">
                    <div class="flex items-center justify-between py-2.5">
                        <dt>A laborar</dt>
                        <dd class="numeric font-semibold">
                            {{ hm(sheet.totals.scheduled_minutes) }}
                        </dd>
                    </div>
                    <div class="flex items-center justify-between py-2.5">
                        <dt>Asistido</dt>
                        <dd class="numeric font-semibold">
                            {{ hm(sheet.totals.attended_minutes) }}
                        </dd>
                    </div>
                    <div class="flex items-center justify-between py-2.5">
                        <dt>Saldo</dt>
                        <dd
                            :class="[
                                'numeric font-semibold',
                                sheet.totals.balance_minutes < 0 &&
                                    'text-danger-soft-foreground',
                            ]"
                        >
                            {{ hm(sheet.totals.balance_minutes) }}
                        </dd>
                    </div>
                    <div class="flex items-center justify-between py-2.5">
                        <dt>Tiempo extra</dt>
                        <dd class="numeric font-semibold">
                            {{ hm(sheet.totals.extra_minutes) }}
                        </dd>
                    </div>
                    <div class="flex items-center justify-between py-2.5">
                        <dt>Faltas · Retardos</dt>
                        <dd class="numeric font-semibold">
                            {{ sheet.totals.absences }} ·
                            {{ sheet.totals.lates }}
                        </dd>
                    </div>
                </dl>
            </section>
        </div>

        <section
            class="overflow-hidden rounded-2xl border bg-card shadow-elev-1"
        >
            <EmptyState
                v-if="!sheet.employee"
                :icon="UserSearch"
                tone="brand"
                title="Elige un colaborador"
                description="Busca por número o nombre para ver sus jornadas."
            />
            <Table v-else>
                <caption class="sr-only">
                    Jornadas de
                    {{
                        sheet.employee.name
                    }}
                    del
                    {{
                        sheet.from
                    }}
                    al
                    {{
                        sheet.to
                    }}
                </caption>
                <TableHeader>
                    <TableRow class="bg-surface-2/60">
                        <TableHead class="pl-5">Día</TableHead>
                        <TableHead>Marcajes</TableHead>
                        <TableHead>Resultado</TableHead>
                        <TableHead class="text-right">A laborar</TableHead>
                        <TableHead class="text-right">Asistido</TableHead>
                        <TableHead class="text-right">Saldo</TableHead>
                        <TableHead class="pr-5 text-right">Extra</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <TableRow v-for="day in sheet.days" :key="day.date">
                        <TableCell class="py-3 pl-5">
                            <p class="font-semibold">
                                {{ dayLabel(day.date) }}
                            </p>
                            <p class="text-xs text-muted-foreground">
                                {{ day.day_type_label }}
                            </p>
                        </TableCell>
                        <TableCell class="numeric whitespace-nowrap">
                            {{
                                day.punches.length
                                    ? day.punches.join(' · ')
                                    : '—'
                            }}
                        </TableCell>
                        <TableCell>
                            <div class="flex flex-wrap items-center gap-2">
                                <StatusBadge
                                    v-if="day.result"
                                    :label="day.result.label"
                                    :tone="day.result.tone"
                                    :dot="false"
                                    size="sm"
                                />
                                <span v-else class="text-muted-foreground"
                                    >—</span
                                >
                                <Link
                                    v-if="
                                        day.can_capture_incidence &&
                                        can.capture_incidence
                                    "
                                    :href="incidenceHref(day)"
                                    class="inline-flex items-center gap-0.5 text-sm font-semibold text-brand-strong hover:underline"
                                >
                                    <Plus class="size-3.5" aria-hidden="true" />
                                    Capturar incidencia
                                </Link>
                            </div>
                        </TableCell>
                        <TableCell class="text-right numeric">
                            {{ hm(day.scheduled_minutes) }}
                        </TableCell>
                        <TableCell class="text-right numeric">
                            {{ hm(day.attended_minutes) }}
                        </TableCell>
                        <TableCell
                            :class="[
                                'text-right numeric',
                                (day.balance_minutes ?? 0) < 0 &&
                                    'text-danger-soft-foreground',
                            ]"
                        >
                            {{ hm(day.balance_minutes) }}
                        </TableCell>
                        <TableCell class="pr-5 text-right numeric">
                            {{ hm(day.extra_minutes) }}
                        </TableCell>
                    </TableRow>
                </TableBody>
            </Table>

            <p
                class="m-4 flex items-start gap-2 rounded-lg border border-warning/30 bg-warning-soft px-4 py-3 text-sm text-warning-soft-foreground"
            >
                <Lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                Equivale a «Registros» de Time. Aquí no se agregan marcajes: una
                corrección se solicita en Rectificaciones y requiere firma del
                colaborador.
            </p>
        </section>
    </div>
</template>
