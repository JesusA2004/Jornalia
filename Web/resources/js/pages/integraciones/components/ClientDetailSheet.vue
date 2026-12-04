<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Send, Webhook } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import IntegrationClientController from '@/actions/App/Http/Controllers/Web/Admin/IntegrationClientController';
import DateTimeDisplay from '@/components/app/DateTimeDisplay.vue';
import FormField from '@/components/app/FormField.vue';
import KeyValueGrid from '@/components/app/KeyValueGrid.vue';
import Sparkline from '@/components/app/Sparkline.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import type { KeyValueItem, Tone } from '@/types';
import type { ApiClientRow, ScopeGroup, WebhookEventOption } from '../types';

/**
 * Detalle de un sistema conectado: permisos, uso de 14 días, webhook y últimas entregas.
 */
const props = defineProps<{
    client: ApiClientRow | null;
    scopes: ScopeGroup[];
    events: WebhookEventOption[];
    canManage: boolean;
}>();

const open = defineModel<boolean>('open', { default: false });

const scopeLabel = computed(() => {
    const map = new Map<string, string>();
    props.scopes.forEach((g) =>
        g.scopes.forEach((s) => map.set(s.value, s.label)),
    );

    return map;
});

const eventLabel = (event: string): string =>
    props.events.find((e) => e.value === event)?.label ??
    (event === 'test.ping' ? 'Prueba' : event);

const details = computed<KeyValueItem[]>(() => {
    const c = props.client;

    if (!c) {
        return [];
    }

    return [
        {
            key: 'token',
            label: 'Token',
            value: `${c.token_prefix}_••••`,
            mono: true,
        },
        {
            key: 'responsible',
            label: 'Responsable',
            value: c.responsible?.name ?? '—',
        },
        {
            key: 'ips',
            label: 'IP permitidas',
            value: c.allowed_ips.length
                ? c.allowed_ips.join(', ')
                : 'Cualquiera',
        },
        {
            key: 'limit',
            label: 'Límite',
            value: `${c.effective_rate_limit} por minuto`,
        },
        {
            key: 'expires',
            label: 'Vigencia',
            value: c.expires_at ?? 'Sin vencimiento',
        },
        { key: 'created_by', label: 'Alta', value: c.created_by ?? '—' },
    ];
});

const usageValues = computed(() =>
    (props.client?.usage ?? []).map((u) => u.requests),
);

/* ---------------------------------------------------------- Webhook -- */
const form = useForm({
    enabled: false,
    url: '',
    events: [] as string[],
    regenerate_secret: false,
});

watch(
    () => [open.value, props.client?.id],
    () => {
        const w = props.client?.webhook;
        form.clearErrors();
        form.enabled = w?.enabled ?? false;
        form.url = w?.url ?? '';
        form.events = [...(w?.events ?? [])];
        form.regenerate_secret = false;
    },
    { immediate: true },
);

/** El dominio reporta `webhook_url` / `webhook_events`; el formulario, `url` / `events`. */
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

const availableEvents = computed(() =>
    props.events.filter((e) => props.client?.scopes.includes(e.scope)),
);

function toggleEvent(event: string, checked: boolean | 'indeterminate'): void {
    const set = new Set(form.events);

    if (checked === true) {
        set.add(event);
    } else {
        set.delete(event);
    }

    form.events = [...set];
}

function saveWebhook(regenerate = false): void {
    if (!props.client) {
        return;
    }

    form.regenerate_secret = regenerate;
    form.submit(IntegrationClientController.webhook(props.client.id), {
        preserveScroll: true,
    });
}

const testing = ref(false);

function sendTest(): void {
    if (!props.client) {
        return;
    }

    testing.value = true;
    router.visit(IntegrationClientController.test(props.client.id), {
        preserveScroll: true,
        onFinish: () => (testing.value = false),
    });
}

const DELIVERY: Record<string, { label: string; tone: Tone }> = {
    delivered: { label: 'Entregado', tone: 'success' },
    pending: { label: 'Reintentando', tone: 'warning' },
    failed: { label: 'Fallido', tone: 'danger' },
};
</script>

<template>
    <Sheet v-model:open="open">
        <SheetContent class="w-full gap-0 overflow-y-auto p-0 sm:max-w-xl">
            <template v-if="client">
                <SheetHeader class="border-b px-6 py-5">
                    <SheetTitle class="font-display text-lg">{{
                        client.name
                    }}</SheetTitle>
                    <SheetDescription>{{
                        client.description ?? 'Sistema conectado'
                    }}</SheetDescription>
                </SheetHeader>

                <div class="grid gap-6 px-6 py-6">
                    <KeyValueGrid :items="details" :columns="2" />

                    <section class="grid gap-2">
                        <h3 class="text-sm font-semibold">Permisos</h3>
                        <ul class="flex flex-wrap gap-1.5">
                            <li
                                v-for="scope in client.scopes"
                                :key="scope"
                                class="rounded-md border bg-surface-1 px-2 py-1 text-xs"
                                :title="scopeLabel.get(scope)"
                            >
                                <code class="font-mono">{{ scope }}</code>
                            </li>
                        </ul>
                    </section>

                    <section class="grid gap-2">
                        <div class="flex items-baseline justify-between">
                            <h3 class="text-sm font-semibold">Uso · 14 días</h3>
                            <span class="numeric text-xs text-muted-foreground"
                                >{{ client.request_count }} peticiones en
                                total</span
                            >
                        </div>
                        <Sparkline
                            v-if="usageValues.length > 1"
                            :values="usageValues"
                            class="h-10"
                        />
                        <p v-else class="text-xs text-muted-foreground">
                            Último uso:
                            <DateTimeDisplay
                                :value="client.last_used_at"
                                format="relative"
                                fallback="nunca"
                            />
                        </p>
                    </section>

                    <section class="grid gap-4 rounded-xl border p-4">
                        <div class="flex items-center justify-between gap-3">
                            <div class="flex items-center gap-2">
                                <Webhook
                                    class="size-4 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <h3 class="text-sm font-semibold">Webhook</h3>
                            </div>
                            <Switch
                                v-model="form.enabled"
                                :disabled="!canManage"
                                aria-label="Activar webhook"
                            />
                        </div>

                        <FormField
                            label="URL (https)"
                            for="webhook-url"
                            :error="errors.url ?? errors.webhook_url"
                        >
                            <Input
                                id="webhook-url"
                                v-model="form.url"
                                type="url"
                                placeholder="https://sistema.mrlana.mx/webhooks/mrclock"
                                :disabled="!canManage"
                                class="font-mono text-sm"
                            />
                        </FormField>

                        <div class="grid gap-2">
                            <p class="text-sm font-medium">Eventos</p>
                            <p
                                v-if="availableEvents.length === 0"
                                class="text-xs text-muted-foreground"
                            >
                                Los eventos requieren permisos de lectura.
                            </p>
                            <label
                                v-for="event in availableEvents"
                                :key="event.value"
                                class="flex cursor-pointer items-center gap-3 text-sm"
                            >
                                <Checkbox
                                    :model-value="
                                        form.events.includes(event.value)
                                    "
                                    :disabled="!canManage"
                                    @update:model-value="
                                        (v) => toggleEvent(event.value, v)
                                    "
                                />
                                <span class="flex-1">{{ event.label }}</span>
                                <code
                                    class="font-mono text-[0.7rem] text-muted-foreground"
                                    >{{ event.value }}</code
                                >
                            </label>
                            <p
                                v-if="errors.webhook_events ?? errors.events"
                                class="text-sm text-destructive"
                            >
                                {{ errors.webhook_events ?? errors.events }}
                            </p>
                        </div>

                        <div
                            v-if="canManage"
                            class="flex flex-wrap items-center justify-end gap-2"
                        >
                            <Button
                                v-if="client?.webhook.has_secret"
                                variant="ghost"
                                size="sm"
                                :disabled="form.processing"
                                @click="saveWebhook(true)"
                                >Nuevo secreto</Button
                            >
                            <Button
                                variant="outline"
                                size="sm"
                                :disabled="
                                    testing ||
                                    !client?.webhook.url ||
                                    client?.status !== 'active'
                                "
                                @click="sendTest"
                            >
                                <Spinner v-if="testing" />
                                <Send v-else aria-hidden="true" />
                                Enviar prueba
                            </Button>
                            <Button
                                size="sm"
                                :disabled="form.processing"
                                @click="saveWebhook(false)"
                            >
                                <Spinner v-if="form.processing" />
                                Guardar webhook
                            </Button>
                        </div>
                    </section>

                    <section class="grid gap-2">
                        <h3 class="text-sm font-semibold">Últimas entregas</h3>
                        <p
                            v-if="(client?.deliveries.length ?? 0) === 0"
                            class="text-xs text-muted-foreground"
                        >
                            Sin entregas.
                        </p>
                        <ul v-else class="divide-y rounded-xl border">
                            <li
                                v-for="d in client?.deliveries ?? []"
                                :key="d.id"
                                class="flex items-center gap-3 px-3 py-2 text-sm"
                            >
                                <div class="min-w-0 flex-1">
                                    <p class="truncate">
                                        {{ eventLabel(d.event) }}
                                    </p>
                                    <p
                                        class="truncate text-xs text-muted-foreground"
                                    >
                                        <DateTimeDisplay
                                            :value="d.created_at"
                                            format="relative"
                                        />
                                        · {{ d.attempts }}
                                        {{
                                            d.attempts === 1
                                                ? 'intento'
                                                : 'intentos'
                                        }}
                                        <template v-if="d.response_status">
                                            · HTTP {{ d.response_status }}
                                        </template>
                                        <template
                                            v-if="
                                                d.error &&
                                                d.status !== 'delivered'
                                            "
                                        >
                                            · {{ d.error }}
                                        </template>
                                    </p>
                                </div>
                                <StatusBadge
                                    size="sm"
                                    :label="
                                        DELIVERY[d.status]?.label ?? d.status
                                    "
                                    :tone="
                                        DELIVERY[d.status]?.tone ?? 'neutral'
                                    "
                                />
                            </li>
                        </ul>
                    </section>

                    <p
                        v-if="client?.status === 'revoked'"
                        class="rounded-lg bg-danger-soft px-3 py-2 text-xs text-danger-soft-foreground"
                    >
                        Revocado por {{ client?.revoked_by ?? '—' }}:
                        {{ client?.revoke_reason }}
                    </p>
                </div>
            </template>
        </SheetContent>
    </Sheet>
</template>
