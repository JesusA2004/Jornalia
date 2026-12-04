<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import {
    Archive,
    BadgeCheck,
    Building,
    CalendarDays,
    Check,
    ChevronLeft,
    ChevronRight,
    Gavel,
    History,
    Landmark,
    MapPin,
    Plus,
    RotateCcw,
    Settings,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import HolidayController from '@/actions/App/Http/Controllers/Web/Admin/HolidayController';
import ConfirmDialog from '@/components/app/ConfirmDialog.vue';
import DatePicker from '@/components/app/DatePicker.vue';
import FormField from '@/components/app/FormField.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import SelectField from '@/components/app/SelectField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { cn } from '@/lib/utils';
import SettingsNav from './components/SettingsNav.vue';
import ToggleRow from './components/ToggleRow.vue';
import type { HolidayCan, HolidayRow, Option } from './types';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Administración' },
            { title: 'Configuración', href: '/configuracion' },
            { title: 'Días festivos' },
        ],
    },
});

const props = defineProps<{
    year: number;
    years: number[];
    holidays: HolidayRow[];
    work_centers: Option[];
    can: HolidayCan;
}>();

/* ── Año ── */
function goToYear(year: number): void {
    router.get(
        HolidayController.index.url({ query: { year: String(year) } }),
        {},
        { preserveScroll: true },
    );
}

const loading = ref(false);

function loadOfficial(): void {
    router.post(
        HolidayController.loadOfficial.url(),
        { year: props.year },
        {
            preserveScroll: true,
            onStart: () => (loading.value = true),
            onFinish: () => (loading.value = false),
        },
    );
}

/* ── «Aplicar a»: festivos que aplican a una sucursal (centro de trabajo) ── */
const appliesTo = ref<string | null>('all');
const appliesOptions = computed<Option[]>(() => [
    { value: 'all', label: 'Todas las sucursales' },
    ...props.work_centers,
]);

const rows = computed(() =>
    props.holidays.filter(
        (h) =>
            !appliesTo.value ||
            appliesTo.value === 'all' ||
            h.work_center_id === null ||
            String(h.work_center_id) === appliesTo.value,
    ),
);

/* ── Presentación ── */
const MONTHS = [
    'ene',
    'feb',
    'mar',
    'abr',
    'may',
    'jun',
    'jul',
    'ago',
    'sep',
    'oct',
    'nov',
    'dic',
];
const WEEKDAYS = [
    'Domingo',
    'Lunes',
    'Martes',
    'Miércoles',
    'Jueves',
    'Viernes',
    'Sábado',
];

function shortDate(date: string): string {
    return `${date.slice(8, 10)} ${MONTHS[Number(date.slice(5, 7)) - 1]}`;
}

function weekday(date: string): string {
    const [y, m, d] = date.split('-').map(Number);

    return WEEKDAYS[new Date(Date.UTC(y, m - 1, d)).getUTCDay()];
}

/** «Día de la Constitución (en conmemoración del 5 de febrero)» → «Día de la Constitución». */
function shortName(name: string): string {
    return name.replace(/\s*\(.*\)\s*$/, '');
}

/** «LFT art. 74 fr. I» → «Art. 74, fr. I». */
function basis(h: HolidayRow): string {
    if (!h.legal_basis) {
        return 'Política interna';
    }

    const text = h.legal_basis
        .replace(/^LFT\s+/i, '')
        .replace(/\s*\(.*\)\s*$/, '')
        .replace(/(art\.\s*\d+)\s+(fr\.)/i, '$1, $2');

    return text.charAt(0).toUpperCase() + text.slice(1);
}

function typeChip(h: HolidayRow): { label: string; class: string } {
    if (h.kind === 'official') {
        return {
            label: 'Obligatorio LFT',
            class: 'bg-info-soft text-info-soft-foreground',
        };
    }

    if (h.kind === 'local') {
        return {
            label: 'Local',
            class: 'bg-neutral-soft text-neutral-soft-foreground',
        };
    }

    return {
        label: 'Otorgado por la empresa',
        class: 'bg-gold-soft text-gold-soft-foreground',
    };
}

function stateChip(h: HolidayRow): { label: string; class: string } {
    if (h.deleted) {
        return {
            label: 'Inactivo',
            class: 'bg-neutral-soft text-muted-foreground',
        };
    }

    if (h.pending_confirmation) {
        return {
            label: 'Por confirmar',
            class: 'bg-neutral-soft text-neutral-soft-foreground',
        };
    }

    return {
        label: 'Activo',
        class: 'bg-success-soft text-success-soft-foreground',
    };
}

/* ── Permisos por fila ── */
/** Los días obligatorios (art. 74) los administra RH con permiso de normativa. */
function canManage(h: HolidayRow): boolean {
    return (
        h.editable &&
        (h.kind === 'official' ? props.can.manage_mandatory : props.can.manage)
    );
}

/** Precargado o ajustado del art. 74: se edita, nunca se desactiva. */
function isFixedOfficial(h: HolidayRow): boolean {
    return h.origin === 'preloaded' || h.origin === 'adjusted';
}

/* ── Agregar / editar ── */
type HolidayKind = HolidayRow['kind'];

type HolidayForm = {
    date: string | null;
    name: string;
    kind: HolidayKind;
    work_center_id: string | null;
    is_mandatory_rest: boolean;
    pending_confirmation: boolean;
    legal_basis: string;
    notes: string;
    change_reason: string;
};

const blank = (): HolidayForm => ({
    date: null,
    name: '',
    kind: props.can.manage ? 'company' : 'official',
    work_center_id:
        appliesTo.value && appliesTo.value !== 'all' ? appliesTo.value : null,
    is_mandatory_rest: true,
    pending_confirmation: false,
    legal_basis: '',
    notes: '',
    change_reason: '',
});

const open = ref(false);
const editing = ref<HolidayRow | null>(null);
const form = useForm<HolidayForm>(blank());

const adjusting = computed(
    () => editing.value !== null && isFixedOfficial(editing.value),
);

const kindOptions = computed<HolidayKind[]>(() => {
    if (editing.value) {
        return editing.value.kind === 'official'
            ? ['official']
            : ['company', 'local'];
    }

    return [
        ...(props.can.manage_mandatory ? (['official'] as HolidayKind[]) : []),
        ...(props.can.manage ? (['company', 'local'] as HolidayKind[]) : []),
    ];
});

const KIND_LABEL: Record<HolidayKind, string> = {
    official: 'Obligatorio LFT',
    company: 'Empresa',
    local: 'Local',
};

const kindModel = computed<string>({
    get: () => form.kind,
    set: (v) => {
        if (v === 'official' || v === 'company' || v === 'local') {
            form.kind = v;

            if (v === 'official' && !form.legal_basis) {
                form.legal_basis = 'LFT art. 74 fr. IX';
            }
        }
    },
});

function create(): void {
    editing.value = null;
    form.defaults(blank());
    form.reset();
    form.clearErrors();
    open.value = true;
}

function edit(h: HolidayRow): void {
    if (!canManage(h)) {
        return;
    }

    editing.value = h;
    form.defaults({
        date: h.date,
        name: h.name,
        kind: h.kind,
        work_center_id: h.work_center_id ? String(h.work_center_id) : null,
        is_mandatory_rest: h.is_mandatory_rest,
        pending_confirmation: h.pending_confirmation,
        legal_basis: h.legal_basis ?? '',
        notes: h.notes ?? '',
        change_reason: '',
    });
    form.reset();
    form.clearErrors();
    open.value = true;
}

function submit(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };
    const payload = form.transform((data) =>
        adjusting.value
            ? {
                  date: data.date,
                  name: data.name,
                  notes: data.notes || null,
                  change_reason: data.change_reason,
              }
            : {
                  ...data,
                  work_center_id:
                      data.kind === 'company' ? null : data.work_center_id,
                  pending_confirmation:
                      data.kind === 'official' && data.pending_confirmation,
                  legal_basis: data.legal_basis || null,
                  notes: data.notes || null,
                  change_reason: data.change_reason || null,
              },
    );

    if (editing.value) {
        payload.put(HolidayController.update.url(editing.value.id), options);
    } else {
        payload.post(HolidayController.store.url(), options);
    }
}

function confirmHoliday(h: HolidayRow): void {
    router.post(
        HolidayController.confirm.url(h.id),
        {},
        { preserveScroll: true, onSuccess: () => (open.value = false) },
    );
}

function restore(h: HolidayRow): void {
    router.post(
        HolidayController.restore.url(h.id),
        {},
        { preserveScroll: true, onSuccess: () => (open.value = false) },
    );
}

/* ── Desactivar (baja lógica con motivo) ── */
const target = ref<HolidayRow | null>(null);
const confirmOpen = ref(false);
const deactivateForm = useForm({ reason: '' });

function askDeactivate(h: HolidayRow): void {
    target.value = h;
    deactivateForm.reset();
    deactivateForm.clearErrors();
    confirmOpen.value = true;
}

function deactivate(): void {
    if (target.value) {
        deactivateForm.post(HolidayController.deactivate.url(target.value.id), {
            preserveScroll: true,
            onSuccess: () => {
                confirmOpen.value = false;
                open.value = false;
            },
        });
    }
}

const help = [
    {
        title: 'Oficiales',
        text: '«Cargar días oficiales LFT» agrega los del art. 74 del año. No se borran; RH puede anotarlos o moverlos si la ley lo ordena.',
        icon: Landmark,
    },
    {
        title: 'Por confirmar',
        text: 'La jornada electoral se carga por confirmar y no se aplica hasta que RH la confirma.',
        icon: Gavel,
    },
    {
        title: 'De la empresa',
        text: 'Días que otorga la empresa; con «Aplicar a» se ven los de cada sucursal.',
        icon: Building,
    },
    {
        title: 'Locales',
        text: 'Aplican sólo a la sucursal elegida (fiestas estatales o municipales).',
        icon: MapPin,
    },
];
</script>

<template>
    <PageHeader
        title="Configuración"
        description="Datos de la empresa y reglas del registro de asistencia."
        :icon="Settings"
        :help="help"
        help-title="Días festivos"
    />

    <SettingsNav />

    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_30rem]">
        <section
            class="overflow-hidden rounded-2xl border bg-card shadow-elev-1"
            aria-label="Días festivos del año"
        >
            <div class="flex flex-wrap items-center gap-3 px-5 py-4">
                <div class="flex items-center gap-3">
                    <Button
                        variant="outline"
                        size="icon"
                        class="size-12 rounded-xl"
                        aria-label="Año anterior"
                        @click="goToYear(year - 1)"
                    >
                        <ChevronLeft class="size-4" />
                    </Button>
                    <span
                        class="min-w-16 text-center font-display numeric text-2xl font-bold"
                        >{{ year }}</span
                    >
                    <Button
                        variant="outline"
                        size="icon"
                        class="size-12 rounded-xl"
                        aria-label="Año siguiente"
                        @click="goToYear(year + 1)"
                    >
                        <ChevronRight class="size-4" />
                    </Button>
                </div>
                <div class="ml-auto flex flex-wrap items-center gap-3">
                    <Button
                        v-if="can.manage_mandatory"
                        variant="outline"
                        size="lg"
                        class="h-12 px-5 text-base font-semibold"
                        :disabled="loading"
                        @click="loadOfficial"
                    >
                        <Spinner v-if="loading" />
                        <History v-else class="size-5" />
                        Cargar días oficiales LFT
                    </Button>
                    <Button
                        v-if="can.manage || can.manage_mandatory"
                        size="lg"
                        class="h-12 px-5 text-base font-semibold"
                        @click="create"
                    >
                        <Plus class="size-5" />
                        Agregar día
                    </Button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[46rem] text-[0.9375rem]">
                    <thead>
                        <tr
                            class="border-y bg-surface-2/60 text-left text-xs font-semibold tracking-[0.12em] text-muted-foreground uppercase"
                        >
                            <th scope="col" class="px-5 py-3.5 font-semibold">
                                Fecha
                            </th>
                            <th scope="col" class="px-3 py-3.5 font-semibold">
                                Día
                            </th>
                            <th scope="col" class="px-3 py-3.5 font-semibold">
                                Motivo
                            </th>
                            <th scope="col" class="px-3 py-3.5 font-semibold">
                                Tipo
                            </th>
                            <th scope="col" class="px-3 py-3.5 font-semibold">
                                Fundamento
                            </th>
                            <th scope="col" class="px-5 py-3.5 font-semibold">
                                Estado
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="h in rows"
                            :key="h.id"
                            :class="
                                cn(
                                    'border-b last:border-b-0',
                                    canManage(h) &&
                                        'cursor-pointer transition-colors hover:bg-surface-2/50',
                                    h.deleted && 'opacity-60',
                                )
                            "
                            :tabindex="canManage(h) ? 0 : undefined"
                            @click="edit(h)"
                            @keydown.enter="edit(h)"
                        >
                            <td
                                class="px-5 py-4 numeric font-semibold whitespace-nowrap"
                            >
                                {{ shortDate(h.date) }}
                            </td>
                            <td class="px-3 py-4 whitespace-nowrap">
                                {{ weekday(h.date) }}
                            </td>
                            <td class="px-3 py-4">
                                <span :title="h.name">{{
                                    shortName(h.name)
                                }}</span>
                                <span
                                    v-if="h.work_center"
                                    class="block text-xs text-muted-foreground"
                                    >Sólo {{ h.work_center }}</span
                                >
                                <span
                                    v-if="
                                        h.original && h.original.date !== h.date
                                    "
                                    class="block text-xs text-muted-foreground"
                                    >Movido del
                                    {{ shortDate(h.original.date) }}</span
                                >
                            </td>
                            <td class="px-3 py-4">
                                <span
                                    :class="
                                        cn(
                                            'inline-flex rounded-md px-2.5 py-1 text-[0.8125rem] font-semibold whitespace-nowrap',
                                            typeChip(h).class,
                                        )
                                    "
                                    >{{ typeChip(h).label }}</span
                                >
                            </td>
                            <td
                                class="px-3 py-4 text-sm whitespace-nowrap text-muted-foreground"
                            >
                                {{ basis(h) }}
                            </td>
                            <td class="px-5 py-4">
                                <span
                                    :class="
                                        cn(
                                            'inline-flex rounded-md px-2.5 py-1 text-[0.8125rem] font-semibold whitespace-nowrap',
                                            stateChip(h).class,
                                        )
                                    "
                                    >{{ stateChip(h).label }}</span
                                >
                            </td>
                        </tr>
                        <tr v-if="rows.length === 0">
                            <td
                                colspan="6"
                                class="px-5 py-14 text-center text-muted-foreground"
                            >
                                <CalendarDays
                                    class="mx-auto mb-2 size-6 opacity-60"
                                    aria-hidden="true"
                                />
                                Sin días cargados para {{ year }}.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <aside class="grid gap-5">
            <section
                class="rounded-2xl border bg-card px-6 py-5 shadow-elev-1"
                aria-labelledby="holidays-rules"
            >
                <h2
                    id="holidays-rules"
                    class="mb-3 text-[1.0625rem] font-semibold"
                >
                    Cómo se aplican en la asistencia
                </h2>
                <ul class="grid gap-2 text-[0.9375rem] leading-relaxed">
                    <li class="flex gap-2">
                        <Check
                            class="mt-1 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span
                            >El día festivo <strong>no genera falta</strong> ni
                            retardo</span
                        >
                    </li>
                    <li class="flex gap-2">
                        <Check
                            class="mt-1 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span
                            >Se muestra en Asistencias, Calendario y lista
                            semanal</span
                        >
                    </li>
                    <li class="flex gap-2">
                        <Check
                            class="mt-1 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span
                            >Si se trabaja, se marca
                            <strong>«Festivo laborado»</strong> para pago doble
                            adicional al salario (art. 75 LFT)</span
                        >
                    </li>
                    <li class="flex gap-2">
                        <Check
                            class="mt-1 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>Aplica por sucursal (festivos locales)</span>
                    </li>
                    <li class="flex gap-2">
                        <Check
                            class="mt-1 size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>Cambios con bitácora</span>
                    </li>
                </ul>
            </section>

            <section
                class="rounded-2xl border bg-card px-6 py-5 shadow-elev-1"
                aria-labelledby="holidays-applies"
            >
                <h2
                    id="holidays-applies"
                    class="mb-3 text-[1.0625rem] font-semibold"
                >
                    Aplicar a
                </h2>
                <SelectField
                    v-model="appliesTo"
                    :options="appliesOptions"
                    placeholder="Todas las sucursales"
                    class="h-12 w-full"
                    aria-describedby="holidays-applies-note"
                />
                <p
                    id="holidays-applies-note"
                    class="mt-3 text-sm text-muted-foreground"
                >
                    Se debe cargar el año completo antes del 1 de enero.
                </p>
            </section>
        </aside>
    </div>

    <Sheet v-model:open="open">
        <SheetContent class="flex w-full flex-col gap-0 sm:max-w-md">
            <SheetHeader class="border-b">
                <SheetTitle>{{
                    adjusting
                        ? 'Ajustar día oficial'
                        : editing
                          ? 'Editar día'
                          : 'Agregar día'
                }}</SheetTitle>
                <SheetDescription>{{
                    adjusting
                        ? 'Sigue siendo descanso obligatorio.'
                        : 'No genera falta ni retardo.'
                }}</SheetDescription>
            </SheetHeader>
            <form
                id="holiday-form"
                class="grid flex-1 content-start gap-5 overflow-y-auto p-5"
                @submit.prevent="submit"
            >
                <FormField
                    v-if="!adjusting && kindOptions.length > 1"
                    label="Tipo"
                    required
                >
                    <ToggleGroup
                        v-model="kindModel"
                        type="single"
                        variant="outline"
                        class="w-full"
                    >
                        <ToggleGroupItem
                            v-for="k in kindOptions"
                            :key="k"
                            :value="k"
                            class="flex-1"
                        >
                            {{ KIND_LABEL[k] }}
                        </ToggleGroupItem>
                    </ToggleGroup>
                </FormField>
                <FormField
                    v-if="!adjusting && form.kind !== 'company'"
                    label="Sucursal"
                    :error="form.errors.work_center_id"
                    :required="form.kind === 'local'"
                    :hint="form.kind === 'official' ? 'Opcional' : undefined"
                    v-slot="{ id }"
                >
                    <SelectField
                        :id="id"
                        v-model="form.work_center_id"
                        :options="work_centers"
                        placeholder="Selecciona la sucursal"
                        :invalid="!!form.errors.work_center_id"
                    />
                </FormField>
                <FormField
                    label="Fecha"
                    :error="form.errors.date"
                    required
                    v-slot="{ id }"
                >
                    <DatePicker
                        :id="id"
                        v-model="form.date"
                        dropdowns
                        :invalid="!!form.errors.date"
                    />
                </FormField>
                <FormField
                    label="Motivo"
                    :error="form.errors.name"
                    required
                    v-slot="{ id }"
                >
                    <Input
                        :id="id"
                        v-model="form.name"
                        :placeholder="
                            form.kind === 'official'
                                ? 'Jornada electoral'
                                : 'Jueves Santo'
                        "
                    />
                </FormField>
                <FormField
                    v-if="!adjusting"
                    label="Fundamento"
                    :error="form.errors.legal_basis"
                    :required="form.kind === 'official'"
                    :hint="
                        form.kind === 'official'
                            ? undefined
                            : 'Vacío = Política interna'
                    "
                    v-slot="{ id }"
                >
                    <Input
                        :id="id"
                        v-model="form.legal_basis"
                        :placeholder="
                            form.kind === 'official'
                                ? 'LFT art. 74 fr. IX'
                                : 'Política interna'
                        "
                    />
                </FormField>
                <FormField
                    label="Anotación"
                    :error="form.errors.notes"
                    hint="Opcional"
                    v-slot="{ id }"
                >
                    <Input
                        :id="id"
                        v-model="form.notes"
                        placeholder="Visible en Calendario"
                    />
                </FormField>
                <FormField
                    v-if="adjusting || form.kind === 'official'"
                    label="Motivo del cambio"
                    :error="form.errors.change_reason"
                    required
                    v-slot="{ id }"
                >
                    <Input
                        :id="id"
                        v-model="form.change_reason"
                        placeholder="Decreto publicado en el DOF"
                    />
                </FormField>
                <ToggleRow
                    v-if="!adjusting && !editing && form.kind === 'official'"
                    v-model="form.pending_confirmation"
                    label="Por confirmar"
                    description="No se aplica hasta confirmarlo."
                />
                <ToggleRow
                    v-if="!adjusting && form.kind !== 'official'"
                    v-model="form.is_mandatory_rest"
                    label="Descanso obligatorio"
                    description="Trabajarlo genera pago adicional."
                />
            </form>
            <SheetFooter class="flex-row flex-wrap gap-2 border-t">
                <template v-if="editing">
                    <Button
                        v-if="
                            editing.pending_confirmation &&
                            !editing.deleted &&
                            can.manage_mandatory
                        "
                        type="button"
                        variant="outline"
                        @click="confirmHoliday(editing)"
                    >
                        <BadgeCheck class="size-4" />
                        Confirmar
                    </Button>
                    <Button
                        v-if="editing.deleted"
                        type="button"
                        variant="outline"
                        @click="restore(editing)"
                    >
                        <RotateCcw class="size-4" />
                        Reactivar
                    </Button>
                    <Button
                        v-else-if="editing.can_deactivate"
                        type="button"
                        variant="outline"
                        @click="askDeactivate(editing)"
                    >
                        <Archive class="size-4" />
                        Desactivar
                    </Button>
                </template>
                <Button
                    v-if="!editing?.deleted"
                    type="submit"
                    form="holiday-form"
                    class="ml-auto"
                    :disabled="form.processing"
                >
                    <Spinner v-if="form.processing" />
                    <Check v-else class="size-4" />
                    {{ editing ? 'Guardar cambios' : 'Agregar' }}
                </Button>
            </SheetFooter>
        </SheetContent>
    </Sheet>

    <ConfirmDialog
        v-model:open="confirmOpen"
        tone="danger"
        :title="`¿Desactivar «${target?.name ?? ''}»?`"
        description="Dejará de considerarse festivo; podrás reactivarlo."
        confirm-label="Desactivar"
        :loading="deactivateForm.processing"
        :close-on-confirm="false"
        @confirm="deactivate"
    >
        <FormField
            label="Motivo"
            :error="deactivateForm.errors.reason"
            :required="target?.kind === 'official'"
            :hint="target?.kind === 'official' ? undefined : 'Opcional'"
            v-slot="{ id }"
        >
            <Input :id="id" v-model="deactivateForm.reason" />
        </FormField>
    </ConfirmDialog>
</template>
