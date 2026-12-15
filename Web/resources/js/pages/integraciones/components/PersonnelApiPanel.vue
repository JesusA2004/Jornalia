<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { CheckCircle2, PlugZap, Save, Settings2, XCircle } from '@lucide/vue';
import { computed, ref } from 'vue';
import IntegrationController from '@/actions/App/Http/Controllers/Web/Admin/IntegrationController';
import FormField from '@/components/app/FormField.vue';
import SectionCard from '@/components/app/SectionCard.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import type { PersonnelApiStatus } from '../types';

const props = defineProps<{ api: PersonnelApiStatus; canManage: boolean }>();

const form = useForm({
    base_url: props.api.base_url ?? '',
    token: '',
    is_active: props.api.origin === 'organization' ? props.api.is_active : true,
});
const replacingToken = ref(!props.api.has_token);
const testing = ref(false);

const accepted = computed(() => new Set(props.api.accepted_fields));

const dateFmt = new Intl.DateTimeFormat('es-MX', {
    dateStyle: 'medium',
    timeStyle: 'short',
});

function save(): void {
    form.submit(IntegrationController.saveApi(), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('token');
            replacingToken.value = false;
        },
    });
}

function testConnection(): void {
    router.post(
        IntegrationController.testApi.url(),
        {},
        {
            preserveScroll: true,
            onStart: () => (testing.value = true),
            onFinish: () => (testing.value = false),
        },
    );
}
</script>

<template>
    <SectionCard title="API de personal" :icon="Settings2" divided>
        <template #actions>
            <StatusBadge
                v-if="api.configured"
                :label="
                    api.origin === 'environment'
                        ? 'Configurada (servidor)'
                        : 'Activa'
                "
                tone="success"
            />
            <StatusBadge
                v-else
                :label="
                    api.origin === 'organization' && !api.is_active
                        ? 'Desactivada'
                        : 'Sin configurar'
                "
                tone="warning"
            />
        </template>

        <form class="grid gap-5" novalidate @submit.prevent="save">
            <FormField
                label="URL base"
                description="Completa, con https y sin «/» final."
                :error="form.errors.base_url"
                required
                v-slot="{ id }"
            >
                <Input
                    :id="id"
                    v-model="form.base_url"
                    type="url"
                    inputmode="url"
                    autocomplete="off"
                    maxlength="500"
                    :disabled="!canManage"
                />
            </FormField>

            <FormField
                label="Token"
                :error="form.errors.token"
                :required="!api.has_token"
                v-slot="{ id }"
            >
                <div
                    v-if="api.has_token && !replacingToken"
                    class="flex items-center gap-3"
                >
                    <StatusBadge label="Configurado ✓" tone="success" />
                    <Button
                        v-if="canManage"
                        type="button"
                        variant="ghost"
                        size="sm"
                        @click="replacingToken = true"
                    >
                        Reemplazar
                    </Button>
                </div>
                <Input
                    v-else
                    :id="id"
                    v-model="form.token"
                    type="password"
                    autocomplete="new-password"
                    placeholder="Bearer token"
                    maxlength="2000"
                    :disabled="!canManage"
                />
            </FormField>

            <Label class="flex items-center gap-3 text-sm">
                <Switch v-model="form.is_active" :disabled="!canManage" />
                Activa
            </Label>

            <div v-if="canManage" class="flex flex-wrap gap-2">
                <Button type="submit" :disabled="form.processing">
                    <Spinner v-if="form.processing" />
                    <Save v-else aria-hidden="true" />
                    Guardar
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="testing || !api.configured || form.isDirty"
                    @click="testConnection"
                >
                    <Spinner v-if="testing" />
                    <PlugZap v-else aria-hidden="true" />
                    Probar conexión
                </Button>
            </div>
        </form>

        <div
            v-if="api.last_test"
            class="mt-5 grid gap-3 rounded-xl bg-surface-2 p-4 text-sm"
        >
            <p class="flex items-center gap-2 font-medium">
                <CheckCircle2
                    v-if="api.last_test.ok"
                    class="size-4 text-success"
                    aria-hidden="true"
                />
                <XCircle
                    v-else
                    class="size-4 text-destructive"
                    aria-hidden="true"
                />
                {{ api.last_test.message }}
            </p>
            <p class="text-xs text-muted-foreground">
                {{ dateFmt.format(new Date(api.last_test.at)) }}
            </p>
            <div
                v-if="api.last_test.fields.length"
                class="flex flex-wrap gap-1.5"
            >
                <Badge
                    v-for="f in api.last_test.fields"
                    :key="f"
                    :variant="accepted.has(f) ? 'default' : 'outline'"
                    class="font-mono"
                >
                    {{ f }}
                </Badge>
            </div>
        </div>
    </SectionCard>
</template>
