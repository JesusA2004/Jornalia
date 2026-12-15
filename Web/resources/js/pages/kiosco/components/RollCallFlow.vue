<script setup lang="ts">
import { Search, ShieldAlert } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Checkbox } from '@/components/ui/checkbox';
import {
    buildRollCallPunch,
    usePunchSender,
} from '../composables/usePunchSender';
import { KioskApiError, rollCallRoster } from '../lib/kioskApi';
import type {
    KioskCredentials,
    KioskPunchReceipt,
    KioskRollCallRoster,
    PunchType,
} from '../types';
import CredentialsStep from './CredentialsStep.vue';
import PunchPicker from './PunchPicker.vue';

/**
 * Lista del gerente: el gerente se identifica, elige al colaborador PRESENTE,
 * acepta el aviso de responsabilidad (cada vez) y registra el marcaje.
 */
const emit = defineEmits<{ done: [receipt: KioskPunchReceipt] }>();

const manager = ref<KioskCredentials | null>(null);
const roster = ref<KioskRollCallRoster | null>(null);
const selectedId = ref<number | null>(null);
const accepted = ref(false);
const query = ref('');
const busy = ref(false);
const error = ref<string | null>(null);
const codeStep = ref<InstanceType<typeof CredentialsStep> | null>(null);
const { sending, error: sendError, submit } = usePunchSender();

const selected = computed(
    () =>
        roster.value?.employees.find((e) => e.id === selectedId.value) ?? null,
);
const filtered = computed(() => {
    const q = query.value.trim().toLowerCase();
    const list = roster.value?.employees ?? [];

    return q
        ? list.filter(
              (e) =>
                  e.name.toLowerCase().includes(q) ||
                  e.employee_number.toLowerCase().includes(q),
          )
        : list;
});

async function onManager(c: KioskCredentials): Promise<void> {
    busy.value = true;
    error.value = null;
    try {
        roster.value = await rollCallRoster(c);
        manager.value = c;
    } catch (e) {
        error.value =
            e instanceof KioskApiError
                ? e.message
                : 'No se pudo abrir la lista.';
        codeStep.value?.reset();
    } finally {
        busy.value = false;
    }
}

function choose(id: number): void {
    selectedId.value = id;
    accepted.value = false;
}

async function onPick(type: PunchType): Promise<void> {
    if (!manager.value || !roster.value || !selected.value || !accepted.value) {
        return;
    }
    const receipt = await submit(
        buildRollCallPunch(
            manager.value,
            selected.value.id,
            type,
            roster.value.notice.sha256,
        ),
    );
    if (receipt) {
        emit('done', receipt);
    }
}
</script>

<template>
    <CredentialsStep
        v-if="!roster"
        ref="codeStep"
        title="Lista del gerente"
        :busy="busy"
        :error="error"
        @done="onManager"
    />

    <div v-else-if="!selected" class="grid gap-4">
        <p class="text-center text-sm text-white/60">
            {{ roster.manager_name }} · ¿Quién está presente?
        </p>
        <label
            class="flex items-center gap-3 rounded-2xl bg-white/10 px-4 py-3 text-white"
        >
            <Search class="size-5 text-white/50" aria-hidden="true" />
            <input
                v-model="query"
                v-focus
                class="w-full bg-transparent text-lg outline-none placeholder:text-white/40"
                placeholder="Buscar nombre o número"
                aria-label="Buscar colaborador"
            />
        </label>
        <ul class="grid max-h-[55vh] gap-2 overflow-y-auto pr-1">
            <li v-for="e in filtered" :key="e.id">
                <button
                    type="button"
                    class="flex w-full items-center justify-between gap-3 rounded-2xl bg-white/5 px-5 py-4 text-left text-white active:bg-brand active:text-brand-foreground"
                    @click="choose(e.id)"
                >
                    <span class="min-w-0">
                        <span class="block truncate text-lg font-semibold">{{
                            e.name
                        }}</span>
                        <span class="text-sm opacity-60">{{
                            e.employee_number
                        }}</span>
                    </span>
                    <span
                        class="shrink-0 rounded-full bg-brand/15 px-3 py-1 text-sm text-brand"
                        >{{ e.next_label }}</span
                    >
                </button>
            </li>
            <li v-if="!filtered.length" class="py-8 text-center text-white/50">
                Sin colaboradores
            </li>
        </ul>
    </div>

    <div v-else class="grid gap-5">
        <div class="text-center">
            <p class="text-sm text-white/60">Registrar a</p>
            <p class="text-3xl font-semibold text-white">{{ selected.name }}</p>
        </div>
        <label
            class="flex cursor-pointer gap-4 rounded-2xl border border-amber-400/60 bg-amber-400/10 p-5 text-amber-50"
        >
            <ShieldAlert
                class="size-8 shrink-0 text-amber-300"
                aria-hidden="true"
            />
            <span class="grid gap-3">
                <span class="text-base leading-snug">{{
                    roster.notice.text
                }}</span>
                <span class="flex items-center gap-3 font-semibold">
                    <Checkbox
                        v-model="accepted"
                        class="size-6 border-amber-300"
                        aria-label="Acepto el aviso"
                    />
                    Acepto. La persona está presente.
                </span>
            </span>
        </label>
        <PunchPicker
            :allowed="selected.allowed"
            :expected="selected.next_type"
            :disabled="!accepted || sending"
            @pick="onPick"
        />
        <p v-if="sendError" class="text-center text-lg text-red-300">
            {{ sendError }}
        </p>
        <button
            type="button"
            class="mx-auto text-sm text-white/60 underline"
            @click="selectedId = null"
        >
            Elegir a otra persona
        </button>
    </div>
</template>
