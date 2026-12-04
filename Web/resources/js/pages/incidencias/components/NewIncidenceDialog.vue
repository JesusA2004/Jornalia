<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Lock, TriangleAlert } from '@lucide/vue';
import { computed, watch } from 'vue';
import IncidenceController from '@/actions/App/Http/Controllers/Web/Operacion/IncidenceController';
import SelectField from '@/components/app/SelectField.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import type {
    IncidenceFormData,
    IncidenceGroup,
    IncidencePrefill,
    IncidenceTypeOption,
} from '@/types/operacion';
import EmployeePicker from './EmployeePicker.vue';
import EvidenceDrop from './EvidenceDrop.vue';
import IncidenceCalendar from './IncidenceCalendar.vue';
import TimeInput from './TimeInput.vue';

/**
 * «Nueva incidencia» (fichas 01 y 02 de RH). Lo que se captura sólo cambia el
 * resultado del día; ningún marcaje se agrega ni se edita. La omisión de
 * checada abre una rectificación que firma el colaborador.
 */
const props = defineProps<{
    types: IncidenceTypeOption[];
    data: IncidenceFormData | null | undefined;
    prefill: IncidencePrefill | null;
}>();

const open = defineModel<boolean>('open', { default: false });

const GROUP_LABELS: Record<IncidenceGroup, string> = {
    disability: 'Incapacidad',
    permission: 'Permiso',
    justified_absence: 'Falta justificada',
    sanction: 'Falta por sanción',
    omission: 'Omisión de checada',
};

/** Luto y paternidad comparten tarjeta («Luto · Paternidad»). */
const SHARED_CARD = ['LUTO', 'PATERNIDAD'];

const form = useForm({
    employee_id: null as string | null,
    group: 'disability' as IncidenceGroup,
    incidence_type_id: null as string | null,
    starts_on: null as string | null,
    ends_on: null as string | null,
    folio: '',
    authorized_arrival: null as string | null,
    authorized_departure: null as string | null,
    proposed_time: null as string | null,
    authorizer_user_id: null as string | null,
    reason: '',
    evidence: [] as File[],
    st7: [] as File[],
});

const groups = computed(() =>
    (props.data?.groups ?? []).filter((g) =>
        props.types.some((t) => t.group === g.value),
    ),
);

const groupTypes = computed(() =>
    props.types.filter((t) => t.group === form.group),
);

type Card = { key: string; label: string; typeIds: string[] };

const cards = computed<Card[]>(() => {
    const list: Card[] = [];
    const shared = groupTypes.value.filter((t) => SHARED_CARD.includes(t.code));

    for (const t of groupTypes.value) {
        if (SHARED_CARD.includes(t.code)) {
            if (t === shared[0]) {
                list.push({
                    key: 'shared',
                    label: shared.map((s) => s.card_label).join(' · '),
                    typeIds: shared.map((s) => s.value),
                });
            }

            continue;
        }

        list.push({ key: t.value, label: t.card_label, typeIds: [t.value] });
    }

    return list;
});

const selectedCard = computed(
    () =>
        cards.value.find((c) =>
            c.typeIds.includes(form.incidence_type_id ?? ''),
        ) ?? null,
);

const cardModel = computed<string | undefined>({
    get: () => selectedCard.value?.key,
    set: (key) => {
        const card = cards.value.find((c) => c.key === key);

        if (card && !card.typeIds.includes(form.incidence_type_id ?? '')) {
            form.incidence_type_id = card.typeIds[0] ?? null;
        }
    },
});

const type = computed(
    () => props.types.find((t) => t.value === form.incidence_type_id) ?? null,
);

const isOmission = computed(() => form.group === 'omission');
const needsArrival = computed(() =>
    ['arrival', 'both'].includes(type.value?.time_window ?? ''),
);
const needsDeparture = computed(() =>
    ['departure', 'both'].includes(type.value?.time_window ?? ''),
);
const needsSt7 = computed(() => type.value?.code === 'INCAPACIDAD_RT');

/* Al cambiar de grupo se elige el primer tipo disponible. */
watch(
    () => form.group,
    () => {
        if (!groupTypes.value.some((t) => t.value === form.incidence_type_id)) {
            form.incidence_type_id = groupTypes.value[0]?.value ?? null;
        }

        if (isOmission.value) {
            form.ends_on = form.starts_on;
        }

        form.clearErrors();
    },
);

const title = computed(() => `Nueva incidencia · ${GROUP_LABELS[form.group]}`);

const typeLabel = computed(
    () =>
        ({
            disability: 'Tipo de incapacidad',
            permission: 'Tipo de permiso',
            justified_absence: 'Tipo de falta',
            sanction: 'Tipo de sanción',
            omission: 'Marcaje omitido',
        })[form.group],
);

const calendarLabel = computed(
    () =>
        ({
            disability: 'Días que abarca (selecciona en el calendario)',
            permission: 'Fecha del permiso',
            justified_absence: 'Días de la falta',
            sanction: 'Días de suspensión',
            omission: 'Día de la omisión',
        })[form.group],
);

const evidenceLabel = computed(
    () =>
        ({
            disability: 'Subir incapacidad (PDF o foto)',
            permission: 'Subir justificante',
            justified_absence: 'Subir justificante',
            sanction: 'Subir acta administrativa',
            omission: 'Subir justificante',
        })[form.group],
);

const evidenceHint = computed(() => {
    if (form.group === 'disability' || !type.value?.evidence_description) {
        return null;
    }

    return `Para «${type.value.card_label}»: ${lowerFirst(type.value.evidence_description)}`;
});

function lowerFirst(text: string): string {
    return text.charAt(0).toLowerCase() + text.slice(1);
}

/* «01/12/2026 – 03/12/2026 · 3 días» */
const civil = (value: string) =>
    `${value.slice(8, 10)}/${value.slice(5, 7)}/${value.slice(0, 4)}`;

const days = computed(() => {
    if (!form.starts_on) {
        return 0;
    }

    const from = Date.parse(`${form.starts_on}T00:00:00Z`);
    const to = Date.parse(`${form.ends_on ?? form.starts_on}T00:00:00Z`);

    return Math.round((to - from) / 86_400_000) + 1;
});

const rangeSummary = computed(() => {
    if (!form.starts_on) {
        return null;
    }

    const end = form.ends_on ?? form.starts_on;
    const span =
        end === form.starts_on
            ? civil(form.starts_on)
            : `${civil(form.starts_on)} – ${civil(end)}`;

    return `${span} · ${days.value} ${days.value === 1 ? 'día' : 'días'}`;
});

const overLimit = computed(
    () => type.value?.max_days != null && days.value > type.value.max_days,
);

const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function firstError(prefix: string): string | undefined {
    return (
        errors.value[prefix] ??
        Object.entries(errors.value).find(([k]) =>
            k.startsWith(`${prefix}.`),
        )?.[1]
    );
}

const notice = computed<{ icon: 'alert' | 'lock'; html: string }>(() => {
    switch (form.group) {
        case 'disability':
            return {
                icon: 'alert',
                html: 'Los días de incapacidad no cuentan como falta ni generan retardo. La incapacidad de riesgo de trabajo requiere además el formato ST-7.',
            };
        case 'permission':
            if (type.value?.time_window === 'departure') {
                return {
                    icon: 'lock',
                    html: 'El permiso <strong>justifica</strong> la salida anticipada en el cálculo; el marcaje original de salida no se modifica.',
                };
            }

            if (type.value?.time_window) {
                return {
                    icon: 'lock',
                    html: 'El permiso <strong>justifica</strong> el retardo en el cálculo; el marcaje original de entrada no se modifica.',
                };
            }

            return {
                icon: 'lock',
                html: 'El permiso <strong>justifica</strong> el día en el cálculo; ningún marcaje se modifica.',
            };
        case 'justified_absence':
            return {
                icon: 'lock',
                html: 'La falta <strong>justificada</strong> no cuenta como falta injustificada; ningún marcaje se modifica.',
            };
        case 'sanction':
            return {
                icon: 'alert',
                html: `La suspensión requiere el acta administrativa y no puede exceder ${props.data?.sanction_max_days ?? 8} días (art. 423, fr. X, LFT).`,
            };
        default:
            return {
                icon: 'lock',
                html: 'Se abre una <strong>rectificación</strong> que el colaborador debe firmar; nada se aplica sin su firma.',
            };
    }
});

/* Prellenado (`?nueva=1&employee=…&date=…&kind=…`). */
function start(prefill: IncidencePrefill | null): void {
    form.reset();
    form.clearErrors();
    form.employee_id = prefill?.employee_id ?? null;
    form.group = prefill?.group ?? groups.value[0]?.value ?? 'disability';
    form.incidence_type_id =
        prefill?.type_id ??
        props.types.find((t) => t.group === form.group)?.value ??
        null;
    form.starts_on = prefill?.date ?? null;
    form.ends_on = prefill?.date ?? null;
}

watch(open, (value, previous) => {
    if (value && !previous) {
        start(props.prefill?.open ? props.prefill : null);
    }
});

function submit(): void {
    form.transform((d) => ({
        employee_id: d.employee_id,
        incidence_type_id: d.incidence_type_id,
        starts_on: d.starts_on,
        ends_on: isOmission.value ? d.starts_on : (d.ends_on ?? d.starts_on),
        folio: type.value?.requires_folio ? d.folio.trim() : null,
        authorized_arrival: needsArrival.value ? d.authorized_arrival : null,
        authorized_departure: needsDeparture.value
            ? d.authorized_departure
            : null,
        proposed_time: isOmission.value ? d.proposed_time : null,
        authorizer_user_id: d.authorizer_user_id,
        reason: d.reason.trim() || null,
        evidence: d.evidence,
        st7: needsSt7.value ? d.st7 : [],
    })).post(IncidenceController.store.url(), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
            form.reset();
        },
    });
}

const labelClass = 'mb-2 block text-sm font-semibold text-foreground/75';
const errorClass = 'mt-1.5 text-xs text-danger-soft-foreground';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[calc(100dvh-2rem)] gap-0 overflow-y-auto rounded-2xl p-6 sm:max-w-[min(84rem,calc(100%-3rem))] sm:p-9"
        >
            <DialogTitle
                class="pr-10 font-display text-[1.625rem] leading-tight font-bold text-brand-ink"
            >
                {{ title }}
            </DialogTitle>
            <DialogDescription class="sr-only">
                Registro de incidencia con justificante y persona que autoriza.
            </DialogDescription>

            <form class="mt-6 grid gap-6" novalidate @submit.prevent="submit">
                <div>
                    <label for="incidence-employee" :class="labelClass"
                        >Colaborador *</label
                    >
                    <EmployeePicker
                        id="incidence-employee"
                        v-model="form.employee_id"
                        :employees="data?.employees ?? []"
                        :loading="!data"
                        :invalid="Boolean(form.errors.employee_id)"
                    />
                    <p v-if="form.errors.employee_id" :class="errorClass">
                        {{ form.errors.employee_id }}
                    </p>
                </div>

                <fieldset>
                    <legend :class="labelClass">¿Qué vas a registrar? *</legend>
                    <div
                        class="flex flex-wrap gap-2.5"
                        role="radiogroup"
                        aria-label="¿Qué vas a registrar?"
                    >
                        <button
                            v-for="g in groups"
                            :key="g.value"
                            type="button"
                            role="radio"
                            :aria-checked="form.group === g.value"
                            :class="
                                cn(
                                    'h-11 rounded-full border px-5 text-[0.9375rem] transition-standard',
                                    form.group === g.value
                                        ? 'border-brand-deep bg-brand-deep font-semibold text-brand-deep-foreground'
                                        : 'border-border bg-card text-foreground hover:bg-surface-2',
                                )
                            "
                            @click="form.group = g.value"
                        >
                            {{ g.label }}
                        </button>
                    </div>
                </fieldset>

                <div class="grid gap-8 lg:grid-cols-3">
                    <!-- Tipo + folio -->
                    <div class="grid content-start gap-6">
                        <fieldset>
                            <legend :class="labelClass">
                                {{ typeLabel }} *
                            </legend>
                            <RadioGroup
                                v-model="cardModel"
                                class="grid gap-3"
                                :aria-label="typeLabel"
                            >
                                <label
                                    v-for="card in cards"
                                    :key="card.key"
                                    :class="
                                        cn(
                                            'flex h-11 cursor-pointer items-center gap-3 rounded-lg border bg-card px-4 text-[0.9375rem] transition-standard hover:border-border-strong',
                                            selectedCard?.key === card.key &&
                                                'border-brand bg-brand-soft font-semibold hover:border-brand',
                                        )
                                    "
                                >
                                    <RadioGroupItem
                                        :value="card.key"
                                        class="size-[1.125rem]"
                                    />
                                    {{ card.label }}
                                </label>
                            </RadioGroup>
                            <div
                                v-if="
                                    selectedCard &&
                                    selectedCard.typeIds.length > 1
                                "
                                class="mt-3 flex gap-2"
                            >
                                <button
                                    v-for="id in selectedCard.typeIds"
                                    :key="id"
                                    type="button"
                                    :aria-pressed="
                                        form.incidence_type_id === id
                                    "
                                    :class="
                                        cn(
                                            'h-9 rounded-full border px-4 text-sm transition-standard',
                                            form.incidence_type_id === id
                                                ? 'border-brand bg-brand-soft font-semibold text-brand-soft-foreground'
                                                : 'bg-card hover:bg-surface-2',
                                        )
                                    "
                                    @click="form.incidence_type_id = id"
                                >
                                    {{
                                        types.find((t) => t.value === id)
                                            ?.card_label
                                    }}
                                </button>
                            </div>
                            <p
                                v-if="form.errors.incidence_type_id"
                                :class="errorClass"
                            >
                                {{ form.errors.incidence_type_id }}
                            </p>
                        </fieldset>

                        <div v-if="type?.requires_folio">
                            <label for="incidence-folio" :class="labelClass"
                                >Folio de la incapacidad (IMSS) *</label
                            >
                            <Input
                                id="incidence-folio"
                                v-model="form.folio"
                                maxlength="40"
                                autocomplete="off"
                                placeholder="LT 123456"
                                class="h-11 px-4 text-[0.9375rem]"
                                :aria-invalid="
                                    Boolean(form.errors.folio) || undefined
                                "
                            />
                            <p v-if="form.errors.folio" :class="errorClass">
                                {{ form.errors.folio }}
                            </p>
                        </div>
                    </div>

                    <!-- Calendario + horas -->
                    <div class="grid content-start gap-6">
                        <div>
                            <p :class="labelClass">{{ calendarLabel }} *</p>
                            <IncidenceCalendar
                                v-model:start="form.starts_on"
                                v-model:end="form.ends_on"
                                :single="isOmission"
                                :invalid="
                                    Boolean(
                                        form.errors.starts_on ||
                                        form.errors.ends_on,
                                    )
                                "
                            />
                            <p
                                v-if="rangeSummary"
                                :class="
                                    cn(
                                        'mt-2.5 numeric text-[0.9375rem] font-semibold',
                                        overLimit
                                            ? 'text-danger-soft-foreground'
                                            : 'text-brand-strong',
                                    )
                                "
                            >
                                {{ rangeSummary }}
                            </p>
                            <p
                                v-if="type?.max_days && !isOmission"
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                Máximo {{ type.max_days }} días.
                            </p>
                            <p
                                v-if="
                                    form.errors.starts_on || form.errors.ends_on
                                "
                                :class="errorClass"
                            >
                                {{
                                    form.errors.starts_on ?? form.errors.ends_on
                                }}
                            </p>
                        </div>

                        <div v-if="needsArrival">
                            <label for="incidence-arrival" :class="labelClass"
                                >Hora autorizada de llegada</label
                            >
                            <TimeInput
                                id="incidence-arrival"
                                v-model="form.authorized_arrival"
                                :invalid="
                                    Boolean(form.errors.authorized_arrival)
                                "
                            />
                            <p
                                v-if="form.errors.authorized_arrival"
                                :class="errorClass"
                            >
                                {{ form.errors.authorized_arrival }}
                            </p>
                        </div>
                        <div v-if="needsDeparture">
                            <label for="incidence-departure" :class="labelClass"
                                >Hora autorizada de salida</label
                            >
                            <TimeInput
                                id="incidence-departure"
                                v-model="form.authorized_departure"
                                placeholder="16:00"
                                :invalid="
                                    Boolean(form.errors.authorized_departure)
                                "
                            />
                            <p
                                v-if="form.errors.authorized_departure"
                                :class="errorClass"
                            >
                                {{ form.errors.authorized_departure }}
                            </p>
                        </div>
                        <div v-if="isOmission">
                            <label for="incidence-proposed" :class="labelClass"
                                >{{
                                    type?.omission_punch_type === 'clock_out'
                                        ? 'Hora real de salida'
                                        : 'Hora real de entrada'
                                }}
                                *</label
                            >
                            <TimeInput
                                id="incidence-proposed"
                                v-model="form.proposed_time"
                                placeholder="09:00"
                                :invalid="Boolean(form.errors.proposed_time)"
                            />
                            <p
                                v-if="form.errors.proposed_time"
                                :class="errorClass"
                            >
                                {{ form.errors.proposed_time }}
                            </p>
                        </div>
                    </div>

                    <!-- Archivo + persona que autoriza -->
                    <div class="grid content-start gap-6">
                        <div>
                            <p :class="cn(labelClass, evidenceHint && 'mb-1')">
                                {{ evidenceLabel }} *
                            </p>
                            <p
                                v-if="evidenceHint"
                                class="mb-2.5 text-sm leading-snug text-muted-foreground"
                            >
                                {{ evidenceHint }}
                            </p>
                            <EvidenceDrop
                                v-model="form.evidence"
                                :invalid="Boolean(firstError('evidence'))"
                            />
                            <p
                                v-if="firstError('evidence')"
                                :class="errorClass"
                            >
                                {{ firstError('evidence') }}
                            </p>
                        </div>

                        <div v-if="needsSt7">
                            <p :class="labelClass">Formato ST-7 *</p>
                            <EvidenceDrop
                                v-model="form.st7"
                                label="Arrastra o selecciona el ST-7"
                                :invalid="Boolean(firstError('st7'))"
                            />
                            <p v-if="firstError('st7')" :class="errorClass">
                                {{ firstError('st7') }}
                            </p>
                        </div>

                        <div>
                            <label
                                for="incidence-authorizer"
                                :class="labelClass"
                                >Persona que autoriza *</label
                            >
                            <SelectField
                                id="incidence-authorizer"
                                v-model="form.authorizer_user_id"
                                :options="data?.authorizers ?? []"
                                placeholder="Selecciona"
                                :invalid="
                                    Boolean(form.errors.authorizer_user_id)
                                "
                                class="h-11 w-full"
                            />
                            <p
                                v-if="form.errors.authorizer_user_id"
                                :class="errorClass"
                            >
                                {{ form.errors.authorizer_user_id }}
                            </p>
                        </div>
                    </div>
                </div>

                <div>
                    <label for="incidence-reason" :class="labelClass"
                        >Comentarios</label
                    >
                    <Input
                        id="incidence-reason"
                        v-model="form.reason"
                        maxlength="2000"
                        placeholder="Opcional…"
                        class="h-11 px-4 text-[0.9375rem]"
                    />
                    <p v-if="form.errors.reason" :class="errorClass">
                        {{ form.errors.reason }}
                    </p>
                </div>

                <p
                    class="flex items-start gap-3 rounded-xl border border-gold/40 bg-gold-soft px-5 py-4 text-sm text-gold-soft-foreground"
                >
                    <TriangleAlert
                        v-if="notice.icon === 'alert'"
                        class="mt-px size-[1.125rem] shrink-0"
                        aria-hidden="true"
                    />
                    <Lock
                        v-else
                        class="mt-px size-[1.125rem] shrink-0"
                        aria-hidden="true"
                    />
                    <!-- eslint-disable-next-line vue/no-v-html -- texto fijo del componente -->
                    <span v-html="notice.html" />
                </p>

                <div class="flex flex-wrap justify-end gap-3">
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        class="h-12 px-5 text-base"
                        @click="open = false"
                    >
                        Cancelar
                    </Button>
                    <Button
                        type="submit"
                        size="lg"
                        class="h-12 px-5 text-base"
                        :disabled="form.processing || !data || !type"
                    >
                        <Spinner v-if="form.processing" />
                        Guardar y enviar a autorización
                    </Button>
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
