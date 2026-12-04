<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import {
    Ban,
    Copy,
    KeyRound,
    MoreHorizontal,
    Pencil,
    PlugZap,
    Plus,
    RotateCcw,
    ShieldCheck,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import IntegrationClientController from '@/actions/App/Http/Controllers/Web/Admin/IntegrationClientController';
import ConfirmDialog from '@/components/app/ConfirmDialog.vue';
import DataTable from '@/components/app/DataTable.vue';
import DateTimeDisplay from '@/components/app/DateTimeDisplay.vue';
import FormField from '@/components/app/FormField.vue';
import SectionCard from '@/components/app/SectionCard.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import type { DataTableColumn, Tone } from '@/types';
import type { ApiClientRow, ApiClientsProps } from '../types';
import ClientDetailSheet from './ClientDetailSheet.vue';
import ClientFormSheet from './ClientFormSheet.vue';

/**
 * Sistemas conectados a la API de integración: alta, permisos, token de un solo
 * uso visible, rotación, revocación/reactivación con motivo y webhooks.
 */
const props = defineProps<{ data: ApiClientsProps }>();

const STATUS: Record<ApiClientRow['status'], { label: string; tone: Tone }> = {
    active: { label: 'Activo', tone: 'success' },
    expired: { label: 'Vencido', tone: 'warning' },
    revoked: { label: 'Revocado', tone: 'danger' },
};

const columns: DataTableColumn<ApiClientRow>[] = [
    { key: 'name', label: 'Sistema', mobile: 'title' },
    { key: 'token', label: 'Token', hideBelow: 'md' },
    { key: 'scopes', label: 'Permisos', hideBelow: 'lg' },
    { key: 'responsible', label: 'Responsable', hideBelow: 'lg' },
    { key: 'last_used_at', label: 'Último uso', hideBelow: 'sm' },
    { key: 'status', label: 'Estado' },
    { key: 'actions', label: '', align: 'right', class: 'w-12' },
];

const selectedId = ref<number | null>(null);
const selected = computed(
    () => props.data.clients.find((c) => c.id === selectedId.value) ?? null,
);

/* ------------------------------------------------- Alta y edición -- */
const formOpen = ref(false);
const editing = ref<ApiClientRow | null>(null);

function openCreate(): void {
    editing.value = null;
    formOpen.value = true;
}

function openEdit(client: ApiClientRow): void {
    editing.value = client;
    formOpen.value = true;
}

/* ------------------------------------------------------- Detalle -- */
const detailOpen = ref(false);

function openDetail(client: ApiClientRow): void {
    selectedId.value = client.id;
    detailOpen.value = true;
}

/* -------------------------------------- Token y secreto (una vez) -- */
const secretOpen = ref(false);
const secret = computed(() =>
    props.data.token
        ? {
              title: 'Token de acceso',
              name: props.data.token.name,
              value: props.data.token.token,
          }
        : props.data.webhook_secret
          ? {
                title: 'Secreto de firma del webhook',
                name: props.data.webhook_secret.name,
                value: props.data.webhook_secret.secret,
            }
          : null,
);

watch(
    secret,
    (value) => {
        if (value) {
            secretOpen.value = true;
        }
    },
    { immediate: true },
);

async function copySecret(): Promise<void> {
    if (!secret.value) {
        return;
    }

    try {
        await navigator.clipboard.writeText(secret.value.value);
        toast.success('Copiado.');
    } catch {
        toast.error('No se pudo copiar.');
    }
}

/* ---------------------------------------------------------- Rotar -- */
const rotateOpen = ref(false);
const rotating = ref(false);
const target = ref<ApiClientRow | null>(null);

function askRotate(client: ApiClientRow): void {
    target.value = client;
    rotateOpen.value = true;
}

function rotate(): void {
    if (!target.value) {
        return;
    }

    rotating.value = true;
    router.visit(IntegrationClientController.rotate(target.value.id), {
        preserveScroll: true,
        onFinish: () => (rotating.value = false),
    });
}

/* --------------------------------------- Revocar / reactivar -- */
const reasonOpen = ref(false);
const reasonForm = useForm({ reason: '' });
const reactivating = computed(() => target.value?.status === 'revoked');

function askReason(client: ApiClientRow): void {
    target.value = client;
    reasonForm.reset();
    reasonForm.clearErrors();
    reasonOpen.value = true;
}

function submitReason(): void {
    if (!target.value) {
        return;
    }

    const action = reactivating.value
        ? IntegrationClientController.reactivate(target.value.id)
        : IntegrationClientController.revoke(target.value.id);
    reasonForm.submit(action, {
        preserveScroll: true,
        onSuccess: () => (reasonOpen.value = false),
    });
}
</script>

<template>
    <SectionCard
        title="Sistemas conectados"
        description="Token por sistema, con permisos por recurso."
        :icon="PlugZap"
        padding="none"
        divided
    >
        <template v-if="data.can.manage" #actions>
            <Button size="sm" @click="openCreate">
                <Plus aria-hidden="true" />
                Conectar sistema
            </Button>
        </template>

        <DataTable
            :rows="data.clients"
            :columns="columns"
            :server="false"
            :empty-icon="PlugZap"
            empty-title="Sin sistemas conectados"
            empty-description="Da de alta el primer sistema para generar su token."
            caption="Sistemas conectados a la API"
            @row-click="openDetail"
        >
            <template #cell-name="{ row }">
                <div class="min-w-0">
                    <p class="truncate font-semibold">{{ row.name }}</p>
                    <p
                        v-if="row.description"
                        class="truncate text-xs text-muted-foreground"
                    >
                        {{ row.description }}
                    </p>
                </div>
            </template>
            <template #cell-token="{ row }">
                <code class="font-mono text-xs"
                    >{{ row.token_prefix }}_••••</code
                >
            </template>
            <template #cell-scopes="{ row }">
                <span class="text-sm">
                    {{ row.scopes.length }}
                    {{ row.scopes.length === 1 ? 'permiso' : 'permisos' }}
                    <span
                        v-if="row.scopes.some((s) => s.endsWith(':write'))"
                        class="text-xs text-muted-foreground"
                        >· escritura</span
                    >
                </span>
            </template>
            <template #cell-responsible="{ row }">
                {{ row.responsible?.name ?? '—' }}
            </template>
            <template #cell-last_used_at="{ row }">
                <DateTimeDisplay
                    :value="row.last_used_at"
                    format="relative"
                    fallback="Nunca"
                />
            </template>
            <template #cell-status="{ row }">
                <StatusBadge
                    size="sm"
                    :label="STATUS[row.status].label"
                    :tone="STATUS[row.status].tone"
                />
            </template>
            <template #cell-actions="{ row }">
                <DropdownMenu v-if="data.can.manage">
                    <DropdownMenuTrigger as-child>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            :aria-label="`Acciones de ${row.name}`"
                            @click.stop
                        >
                            <MoreHorizontal aria-hidden="true" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" @click.stop>
                        <DropdownMenuItem @select="openEdit(row)">
                            <Pencil aria-hidden="true" />
                            Editar
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="row.status !== 'revoked'"
                            @select="askRotate(row)"
                        >
                            <KeyRound aria-hidden="true" />
                            Rotar token
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            v-if="row.status !== 'revoked'"
                            variant="destructive"
                            @select="askReason(row)"
                        >
                            <Ban aria-hidden="true" />
                            Revocar
                        </DropdownMenuItem>
                        <DropdownMenuItem v-else @select="askReason(row)">
                            <RotateCcw aria-hidden="true" />
                            Reactivar
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </template>
        </DataTable>
    </SectionCard>

    <ClientFormSheet
        v-model:open="formOpen"
        :client="editing"
        :scopes="data.scopes"
        :responsible-options="data.responsible_options"
        :default-rate-limit="data.default_rate_limit"
    />

    <ClientDetailSheet
        v-model:open="detailOpen"
        :client="selected"
        :scopes="data.scopes"
        :events="data.events"
        :can-manage="data.can.manage"
    />

    <Dialog v-model:open="secretOpen">
        <DialogContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2">
                    <ShieldCheck
                        class="size-5 text-success"
                        aria-hidden="true"
                    />
                    {{ secret?.title }}
                </DialogTitle>
                <DialogDescription>
                    {{ secret?.name }} · se muestra una sola vez.
                </DialogDescription>
            </DialogHeader>
            <p
                class="rounded-xl bg-surface-2 px-4 py-3 font-mono text-sm break-all select-all"
            >
                {{ secret?.value }}
            </p>
            <p class="text-xs text-muted-foreground">
                Guárdalo en el gestor de secretos del sistema. Si se pierde,
                rótalo.
            </p>
            <DialogFooter>
                <Button variant="outline" @click="copySecret">
                    <Copy aria-hidden="true" />
                    Copiar
                </Button>
                <Button @click="secretOpen = false">Listo</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <ConfirmDialog
        v-model:open="rotateOpen"
        :title="`Rotar token de «${target?.name}»`"
        description="El token actual deja de funcionar de inmediato."
        confirm-label="Rotar"
        :icon="KeyRound"
        :loading="rotating"
        @confirm="rotate"
    />

    <Dialog v-model:open="reasonOpen">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>
                    {{ reactivating ? 'Reactivar' : 'Revocar' }} «{{
                        target?.name
                    }}»
                </DialogTitle>
                <DialogDescription>
                    {{
                        reactivating
                            ? 'Se emite un token nuevo.'
                            : 'El sistema pierde el acceso de inmediato.'
                    }}
                </DialogDescription>
            </DialogHeader>
            <FormField
                label="Motivo"
                :error="reasonForm.errors.reason"
                required
                v-slot="{ id }"
            >
                <Textarea :id="id" v-model="reasonForm.reason" rows="3" />
            </FormField>
            <DialogFooter>
                <Button variant="outline" @click="reasonOpen = false"
                    >Cancelar</Button
                >
                <Button
                    :variant="reactivating ? 'default' : 'destructive'"
                    :disabled="
                        reasonForm.processing ||
                        reasonForm.reason.trim().length < 5
                    "
                    @click="submitReason"
                >
                    <Spinner v-if="reasonForm.processing" class="size-4" />
                    {{ reactivating ? 'Reactivar' : 'Revocar' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
