<script setup lang="ts">
import { getLocalTimeZone, parseDate, today } from '@internationalized/date';
import type { DateValue } from '@internationalized/date';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import {
    CalendarCell,
    CalendarCellTrigger,
    CalendarGrid,
    CalendarGridBody,
    CalendarGridHead,
    CalendarGridRow,
    CalendarHeadCell,
    CalendarHeading,
    CalendarNext,
    CalendarPrev,
    CalendarRoot,
    RangeCalendarCell,
    RangeCalendarCellTrigger,
    RangeCalendarGrid,
    RangeCalendarGridBody,
    RangeCalendarGridHead,
    RangeCalendarGridRow,
    RangeCalendarHeadCell,
    RangeCalendarHeading,
    RangeCalendarNext,
    RangeCalendarPrev,
    RangeCalendarRoot,
} from 'reka-ui';
import type { DateRange } from 'reka-ui';
import { computed, shallowRef, watch } from 'vue';
import { LOCALE } from '@/lib/format';
import { cn } from '@/lib/utils';

/**
 * Calendario mensual siempre visible para «Días que abarca»: rango con conteo
 * automático o un solo día (`single`, p. ej. omisión de checada). Semana de
 * domingo a sábado, como el calendario de pared.
 */
const props = withDefaults(
    defineProps<{
        single?: boolean;
        invalid?: boolean;
        id?: string;
    }>(),
    { single: false, invalid: false },
);

const start = defineModel<string | null>('start', { default: null });
const end = defineModel<string | null>('end', { default: null });

const WEEKDAYS = ['D', 'L', 'M', 'M', 'J', 'V', 'S'];

function parse(value: string | null): DateValue | undefined {
    if (!value) {
        return undefined;
    }

    try {
        return parseDate(value.slice(0, 10));
    } catch {
        return undefined;
    }
}

const placeholder = shallowRef<DateValue>(
    parse(start.value) ?? today(getLocalTimeZone()),
);

watch(start, (value) => {
    const date = parse(value);

    if (
        date &&
        (date.month !== placeholder.value.month ||
            date.year !== placeholder.value.year)
    ) {
        placeholder.value = date;
    }
});

/*
 * Estado propio del calendario: tras el primer clic el rango queda abierto
 * (sin fin) para que el segundo clic lo cierre; hacia fuera el fin se reporta
 * igual al inicio (un día).
 */
const range = shallowRef<DateRange>({
    start: parse(start.value),
    end: parse(end.value),
});

watch([start, end], ([s, e]) => {
    const current = range.value;
    const sameStart = (current.start?.toString() ?? null) === (s ?? null);
    const sameEnd = current.end
        ? current.end.toString() === e
        : e === null || e === s;

    if (!sameStart || !sameEnd) {
        range.value = { start: parse(s), end: parse(e) };
    }
});

function onRange(value: DateRange): void {
    range.value = value;
    start.value = value.start ? value.start.toString() : null;
    end.value = value.end
        ? value.end.toString()
        : value.start
          ? value.start.toString()
          : null;
}

const day = computed<DateValue | undefined>({
    get: () => parse(start.value),
    set: (value) => {
        start.value = value ? value.toString() : null;
        end.value = start.value;
    },
});

function heading(text: string): string {
    return text.charAt(0).toUpperCase() + text.slice(1);
}

const navClass =
    'inline-flex size-7 items-center justify-center rounded-md text-foreground transition-standard hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring/40 focus-visible:outline-none';
const cellTrigger =
    'inline-flex h-8 w-full items-center justify-center rounded-md text-sm tabular-nums transition-colors outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring/40 data-[outside-view]:invisible data-[today]:font-semibold';
</script>

<template>
    <div
        :id="id"
        :class="
            cn(
                'rounded-xl border bg-card px-4 pt-3 pb-4 shadow-xs',
                invalid && 'border-destructive',
            )
        "
    >
        <RangeCalendarRoot
            v-if="!props.single"
            v-slot="{ grid }"
            :model-value="range"
            @update:model-value="onRange"
            v-model:placeholder="placeholder"
            :locale="LOCALE"
            :week-starts-on="0"
            :fixed-weeks="false"
            weekday-format="narrow"
            class="w-full"
        >
            <div class="flex items-center justify-between">
                <RangeCalendarPrev :class="navClass" aria-label="Mes anterior">
                    <ChevronLeft class="size-4" aria-hidden="true" />
                </RangeCalendarPrev>
                <RangeCalendarHeading
                    v-slot="{ headingValue }"
                    class="text-[0.9375rem] font-semibold"
                    >{{ heading(headingValue) }}</RangeCalendarHeading
                >
                <RangeCalendarNext :class="navClass" aria-label="Mes siguiente">
                    <ChevronRight class="size-4" aria-hidden="true" />
                </RangeCalendarNext>
            </div>
            <RangeCalendarGrid
                v-for="month in grid"
                :key="month.value.toString()"
                class="mt-3 w-full border-collapse"
            >
                <RangeCalendarGridHead>
                    <RangeCalendarGridRow class="grid grid-cols-7 gap-1.5">
                        <RangeCalendarHeadCell
                            v-for="(w, i) in WEEKDAYS"
                            :key="i"
                            class="pb-2 text-xs font-medium text-muted-foreground"
                            >{{ w }}</RangeCalendarHeadCell
                        >
                    </RangeCalendarGridRow>
                </RangeCalendarGridHead>
                <RangeCalendarGridBody class="grid gap-1">
                    <RangeCalendarGridRow
                        v-for="(week, w) in month.rows"
                        :key="w"
                        class="grid grid-cols-7 gap-1.5"
                    >
                        <RangeCalendarCell
                            v-for="date in week"
                            :key="date.toString()"
                            :date="date"
                            class="p-0"
                        >
                            <RangeCalendarCellTrigger
                                :day="date"
                                :month="month.value"
                                :class="
                                    cn(
                                        cellTrigger,
                                        'data-[selected]:bg-brand-soft data-[selected]:text-brand-soft-foreground',
                                        'data-[selection-start]:bg-primary data-[selection-start]:font-semibold data-[selection-start]:text-primary-foreground',
                                        'data-[selection-end]:bg-primary data-[selection-end]:font-semibold data-[selection-end]:text-primary-foreground',
                                        'data-[highlighted]:bg-brand-soft',
                                    )
                                "
                            />
                        </RangeCalendarCell>
                    </RangeCalendarGridRow>
                </RangeCalendarGridBody>
            </RangeCalendarGrid>
        </RangeCalendarRoot>

        <CalendarRoot
            v-else
            v-slot="{ grid }"
            v-model="day"
            v-model:placeholder="placeholder"
            :locale="LOCALE"
            :week-starts-on="0"
            :fixed-weeks="false"
            class="w-full"
        >
            <div class="flex items-center justify-between">
                <CalendarPrev :class="navClass" aria-label="Mes anterior">
                    <ChevronLeft class="size-4" aria-hidden="true" />
                </CalendarPrev>
                <CalendarHeading
                    v-slot="{ headingValue }"
                    class="text-[0.9375rem] font-semibold"
                    >{{ heading(headingValue) }}</CalendarHeading
                >
                <CalendarNext :class="navClass" aria-label="Mes siguiente">
                    <ChevronRight class="size-4" aria-hidden="true" />
                </CalendarNext>
            </div>
            <CalendarGrid
                v-for="month in grid"
                :key="month.value.toString()"
                class="mt-3 w-full border-collapse"
            >
                <CalendarGridHead>
                    <CalendarGridRow class="grid grid-cols-7 gap-1.5">
                        <CalendarHeadCell
                            v-for="(w, i) in WEEKDAYS"
                            :key="i"
                            class="pb-2 text-xs font-medium text-muted-foreground"
                            >{{ w }}</CalendarHeadCell
                        >
                    </CalendarGridRow>
                </CalendarGridHead>
                <CalendarGridBody class="grid gap-1">
                    <CalendarGridRow
                        v-for="(week, w) in month.rows"
                        :key="w"
                        class="grid grid-cols-7 gap-1.5"
                    >
                        <CalendarCell
                            v-for="date in week"
                            :key="date.toString()"
                            :date="date"
                            class="p-0"
                        >
                            <CalendarCellTrigger
                                :day="date"
                                :month="month.value"
                                :class="
                                    cn(
                                        cellTrigger,
                                        'data-[selected]:bg-primary data-[selected]:font-semibold data-[selected]:text-primary-foreground',
                                    )
                                "
                            />
                        </CalendarCell>
                    </CalendarGridRow>
                </CalendarGridBody>
            </CalendarGrid>
        </CalendarRoot>
    </div>
</template>
