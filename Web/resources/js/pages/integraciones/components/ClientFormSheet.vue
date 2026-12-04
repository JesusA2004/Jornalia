<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { PlugZap, ShieldAlert } from '@lucide/vue';
import { computed, watch } from 'vue';
import IntegrationClientController from '@/actions/App/Http/Controllers/Web/Admin/IntegrationClientController';
import ComboboxField from '@/components/app/ComboboxField.vue';
import DatePicker from '@/components/app/DatePicker.vue';
import FormField from '@/components/app/FormField.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { Textarea } from '@/components/ui/textarea';
import type { SelectOption } from '@/types';
import type { ApiClientRow, ScopeGroup } from '../types';

/**
 * Alta o edición de un sistema conectado: datos, responsable y permisos por recurso.
 */
const props = defineProps<{
    client: ApiClientRow | null;
    scopes: ScopeGroup[];
    responsibleOptions: SelectOption[];
    defaultRateLimit: number;
}>();

const open = defineModel<boolean>('open', { default: false });

const form = useForm({
    name: '',
    description: '',
    responsible_user_id: null as string | null,
    scopes: [] as string[],
    allowed_ips: '',
    rate_limit_per_minute: '' as string | number,
    expires_at: null as string | null,
});

const editing = computed(() => props.client !== null);

watch(open, (value) => {
    if (!value) {
        return;
    }

    form.clearErrors();
    const c = props.client;
    form.name = c?.name ?? '';
    form.description = c?.description ?? '';
    form.responsible_user_id = c?.responsible ? String(c.responsible.id) : null;
    form.scopes = [...(c?.scopes ?? [])];
    form.allowed_ips = (c?.allowed_ips ?? []).join('\n');
    form.rate_limit_per_minute = c?.rate_limit_per_minute ?? '';
    form.expires_at = c?.expires_at ?? null;
});

function toggle(scope: string, checked: boolean | 'indeterminate'): void {
    const set = new Set(form.scopes);

    if (checked === true) {
        set.add(scope);
    } else {
        set.delete(scope);
    }

    form.scopes = [...set];
}

const hasSensitive = computed(() =>
    form.scopes.some(
        (s) => s === 'employees:sensitive' || s.endsWith(':write'),
    ),
);

function submit(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };

    form.transform((data) => ({
        ...data,
        rate_limit_per_minute:
            data.rate_limit_per_minute === ''
                ? null
                : data.rate_limit_per_minute,
    }));

    if (props.client) {
        form.submit(
            IntegrationClientController.update(props.client.id),
            options,
        );
    } else {
        form.submit(IntegrationClientController.store(), options);
    }
}
</script>

<template>
    <Sheet v-model:open="open">
        <SheetContent class="w-full gap-0 p-0 sm:max-w-xl">
            <form
                class="flex h-full min-h-0 flex-col"
                novalidate
                @submit.prevent="submit"
            >
                <SheetHeader class="border-b px-6 py-5">
                    <div class="flex items-center gap-3 pr-6">
                        <span
                            class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-soft text-brand-soft-foreground"
                        >
                            <PlugZap class="size-5" aria-hidden="true" />
                        </span>
                        <div class="min-w-0">
                            <SheetTitle class="font-display text-lg">
                                {{
                                    editing
                                        ? `Editar «${client?.name}»`
                                        : 'Conectar sistema'
                                }}
                            </SheetTitle>
                            <SheetDescription>
                                {{
                                    editing
                                        ? 'El token no cambia.'
                                        : 'El token se mostrará una sola vez.'
                                }}
                            </SheetDescription>
                        </div>
                    </div>
                </SheetHeader>

                <div class="min-h-0 flex-1 overflow-y-auto px-6 py-6">
                    <div class="grid gap-5">
                        <FormField
                            label="Nombre del sistema"
                            :error="form.errors.name"
                            required
                            v-slot="{ id }"
                        >
                            <Input
                                :id="id"
                                v-model="form.name"
                                placeholder="Nómina corporativa"
                                maxlength="120"
                            />
                        </FormField>

                        <FormField
                            label="Descripción"
                            hint="Opcional"
                            :error="form.errors.description"
                            v-slot="{ id }"
                        >
                            <Input
                                :id="id"
                                v-model="form.description"
                                maxlength="255"
                            />
                        </FormField>

                        <FormField
                            label="Responsable"
                            description="El token sólo puede lo que esta persona puede."
                            :error="form.errors.responsible_user_id"
                            required
                            v-slot="{ id }"
                        >
                            <ComboboxField
                                :id="id"
                                v-model="form.responsible_user_id"
                                :options="responsibleOptions"
                                placeholder="Selecciona un usuario"
                            />
                        </FormField>

                        <fieldset class="grid gap-3">
                            <legend class="mb-1 text-sm font-medium">
                                Permisos
                                <span class="text-destructive">*</span>
                            </legend>
                            <div
                                v-for="group in scopes"
                                :key="group.group"
                                class="rounded-lg border bg-surface-1 px-4 py-3"
                            >
                                <p
                                    class="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                                >
                                    {{ group.label }}
                                </p>
                                <div class="grid gap-2">
                                    <label
                                        v-for="scope in group.scopes"
                                        :key="scope.value"
                                        class="flex cursor-pointer items-start gap-3 text-sm"
                                    >
                                        <Checkbox
                                            class="mt-0.5"
                                            :model-value="
                                                form.scopes.includes(
                                                    scope.value,
                                                )
                                            "
                                            @update:model-value="
                                                (v) => toggle(scope.value, v)
                                            "
                                        />
                                        <span class="min-w-0 flex-1">
                                            {{ scope.label }}
                                            <code
                                                class="ml-1 font-mono text-[0.7rem] text-muted-foreground"
                                                >{{ scope.value }}</code
                                            >
                                        </span>
                                    </label>
                                </div>
                            </div>
                            <p
                                v-if="form.errors.scopes"
                                class="text-sm text-destructive"
                            >
                                {{ form.errors.scopes }}
                            </p>
                            <p
                                v-if="hasSensitive"
                                class="flex items-start gap-2 rounded-lg bg-warning-soft px-3 py-2 text-xs text-warning-soft-foreground"
                            >
                                <ShieldAlert
                                    class="mt-0.5 size-4 shrink-0"
                                    aria-hidden="true"
                                />
                                Escrituras y datos sensibles quedan en la
                                bitácora.
                            </p>
                        </fieldset>

                        <FormField
                            label="IP permitidas"
                            hint="Opcional"
                            description="Una por línea; admite rangos CIDR."
                            :error="form.errors.allowed_ips"
                            v-slot="{ id }"
                        >
                            <Textarea
                                :id="id"
                                v-model="form.allowed_ips"
                                rows="3"
                                class="font-mono text-sm"
                                placeholder="10.0.0.0/8"
                            />
                        </FormField>

                        <div class="grid gap-5 sm:grid-cols-2">
                            <FormField
                                label="Límite por minuto"
                                :hint="`Base ${defaultRateLimit}`"
                                :error="form.errors.rate_limit_per_minute"
                                v-slot="{ id }"
                            >
                                <Input
                                    :id="id"
                                    v-model="form.rate_limit_per_minute"
                                    type="number"
                                    min="1"
                                    max="600"
                                    inputmode="numeric"
                                    :placeholder="String(defaultRateLimit)"
                                />
                            </FormField>
                            <FormField
                                label="Vigencia"
                                hint="Opcional"
                                :error="form.errors.expires_at"
                                v-slot="{ id }"
                            >
                                <DatePicker
                                    :id="id"
                                    v-model="form.expires_at"
                                    placeholder="Sin vencimiento"
                                    clearable
                                    dropdowns
                                />
                            </FormField>
                        </div>
                    </div>
                </div>

                <SheetFooter
                    class="flex-row justify-end gap-2 border-t bg-surface-2 px-6 py-4"
                >
                    <Button type="button" variant="ghost" @click="open = false"
                        >Cancelar</Button
                    >
                    <Button
                        type="submit"
                        :disabled="
                            form.processing ||
                            form.name.trim().length < 3 ||
                            form.scopes.length === 0 ||
                            !form.responsible_user_id
                        "
                    >
                        <Spinner v-if="form.processing" />
                        {{ editing ? 'Guardar' : 'Conectar y generar token' }}
                    </Button>
                </SheetFooter>
            </form>
        </SheetContent>
    </Sheet>
</template>
