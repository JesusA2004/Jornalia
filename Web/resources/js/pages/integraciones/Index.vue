<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    AlertTriangle,
    BookOpen,
    CloudOff,
    FlaskConical,
    History,
    KeyRound,
    FileJson,
    Link2,
    PlugZap,
    RefreshCw,
    ShieldCheck,
    UserMinus,
    Webhook,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import IntegrationController from '@/actions/App/Http/Controllers/Web/Admin/IntegrationController';
import EmptyState from '@/components/app/EmptyState.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import SectionCard from '@/components/app/SectionCard.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { HelpStep, Tone } from '@/types';
import ApiDocsPanel from './components/ApiDocsPanel.vue';
import ClientsPanel from './components/ClientsPanel.vue';
import PersonnelApiPanel from './components/PersonnelApiPanel.vue';
import type { ApiClientsProps, PersonnelApiStatus } from './types';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Administración' },
            { title: 'Integraciones', href: '/integraciones' },
        ],
    },
});

type Issue = {
    entity?: string;
    external_id?: string | null;
    type: string;
    message: string;
    line?: number | null;
    name?: string | null;
};

type Run = {
    id: number;
    source: string;
    kind: string;
    status: string;
    stats: Record<string, number | boolean>;
    issues: Issue[];
    issues_count: number;
    started_by: string | null;
    started_at: string;
    finished_at: string | null;
};

const props = defineProps<{
    people: { configured: boolean; last_success_at: string | null };
    personnel_api: PersonnelApiStatus;
    people_incidences: {
        configured: boolean;
        last_success_at: string | null;
        last_run_status: string | null;
    };
    runs: Run[];
    can: { sync: boolean };
    /** Sistemas conectados (API de integración); null sin `api_clients.view`. */
    api_clients: ApiClientsProps | null;
}>();

type Tab = 'people' | 'clients' | 'docs';
const initialTab = (): Tab => {
    const requested = new URLSearchParams(window.location.search).get('tab');

    if (
        props.api_clients &&
        (props.api_clients.token || props.api_clients.webhook_secret)
    ) {
        return 'clients';
    }

    return requested === 'clients' || requested === 'docs'
        ? requested
        : 'people';
};
const tab = ref<Tab>(initialTab());

const busy = ref(false);
const expanded = ref<number | null>(null);

const SOURCES: Record<string, string> = {
    people_structure: 'Estructura y bajas',
    people_incidences: 'Incidencias y vacaciones',
    people_api: 'Colaboradores (API)',
    people_load: 'Carga de colaboradores (API)',
    csv: 'Colaboradores (archivo)',
};

const STATUS: Record<string, { label: string; tone: Tone }> = {
    completed: { label: 'Completa', tone: 'success' },
    partial: { label: 'Con errores', tone: 'warning' },
    failed: { label: 'Fallida', tone: 'danger' },
    simulated: { label: 'Simulación', tone: 'info' },
};

const dateFmt = new Intl.DateTimeFormat('es-MX', {
    dateStyle: 'medium',
    timeStyle: 'short',
});
const fmt = (iso: string | null): string =>
    iso ? dateFmt.format(new Date(iso)) : '—';

const lastSuccess = computed(() => fmt(props.people.last_success_at));

function sync(dryRun: boolean): void {
    busy.value = true;
    router.post(
        IntegrationController.sync.url(),
        { dry_run: dryRun },
        {
            preserveScroll: true,
            onFinish: () => {
                busy.value = false;
            },
        },
    );
}

function summary(run: Run): string {
    const s = run.stats;
    const n = (k: string): number => Number(s[k] ?? 0);

    return [
        n('created') ? `${n('created')} nuevos` : null,
        n('updated') ? `${n('updated')} actualizados` : null,
        n('terminated') ? `${n('terminated')} bajas` : null,
        n('cancelled') ? `${n('cancelled')} canceladas` : null,
        n('conflicts') ? `${n('conflicts')} conflictos` : null,
        n('errors') && !n('conflicts') ? `${n('errors')} con error` : null,
    ]
        .filter(Boolean)
        .join(' · ');
}

const help: HelpStep[] = [
    {
        title: 'API de personal',
        text: 'Escribe la URL base y el token de tu sistema de personal. El token se guarda cifrado y no vuelve a mostrarse.',
        icon: Link2,
    },
    {
        title: 'Contrato',
        text: 'GET con «Authorization: Bearer», paginado con ?page=N. Responde { data: [...], next_page_url }. Recursos: /employees, /branches, /departments, /positions, /terminations?since=, /incidences?status=approved&since= y, opcionales, /areas y /groups.',
        icon: FileJson,
    },
    {
        title: 'Campos de /employees',
        text: 'external_id, employee_number, first_name, last_name, second_last_name, email, phone, birth_date, curp, rfc, nss, starts_on, branch_code, department_code, subdepartment_code, area_code, group_code, position_code, schedule_code, contract_type, work_modality. Opcionales para vacaciones: seniority_starts_on y vacation_days_used.',
        icon: FileJson,
    },
    {
        title: 'Vacaciones',
        text: 'Se calculan solas por antigüedad (LFT art. 76). Si la API manda vacation_days_used, se registra como saldo inicial del año de servicio, sin duplicar.',
        icon: RefreshCw,
    },
    {
        title: 'Sin duplicados',
        text: 'Cada registro se vincula por su external_id; repetir la sincronización no duplica nada.',
        icon: RefreshCw,
    },
    {
        title: 'Bajas',
        text: 'Una baja recibida desactiva el acceso a la app el mismo día.',
        icon: UserMinus,
    },
    {
        title: 'Datos incompletos',
        text: 'No se crean: aparecen en el detalle para corregirlos en el origen.',
        icon: AlertTriangle,
    },
    {
        title: 'Simular',
        text: 'Muestra qué cambiaría sin guardar nada.',
        icon: FlaskConical,
    },
    {
        title: 'Sistemas conectados',
        text: 'Cada sistema externo recibe su propio token con permisos por recurso. El token sólo puede lo que puede su responsable.',
        icon: PlugZap,
    },
    {
        title: 'Token de un solo uso visible',
        text: 'Se muestra una vez al crearlo, rotarlo o reactivarlo. Si se pierde, rótalo.',
        icon: KeyRound,
    },
    {
        title: 'Sin tocar marcajes',
        text: 'La API no crea ni modifica marcajes; las incidencias entran pendientes de autorización. Escrituras y datos sensibles quedan en la bitácora.',
        icon: ShieldCheck,
    },
    {
        title: 'Webhooks',
        text: 'Avisos firmados con HMAC-SHA256 al registrar marcajes, aprobar incidencias o cambiar colaboradores.',
        icon: Webhook,
    },
];
</script>

<template>
    <PageHeader
        title="Integraciones"
        description="API de personal y sistemas conectados."
        :icon="Link2"
        :help="help"
        help-title="Integraciones"
    >
        <template
            v-if="tab === 'people' && can.sync && people.configured"
            #actions
        >
            <Button variant="outline" :disabled="busy" @click="sync(true)">
                <FlaskConical />
                Simular
            </Button>
            <Button :disabled="busy" @click="sync(false)">
                <RefreshCw :class="busy ? 'animate-spin' : ''" />
                Sincronizar ahora
            </Button>
        </template>
    </PageHeader>

    <Tabs v-model="tab" class="gap-5">
        <TabsList
            v-if="api_clients"
            class="w-full justify-start overflow-x-auto"
        >
            <TabsTrigger value="people"
                ><Link2 aria-hidden="true" />API de personal</TabsTrigger
            >
            <TabsTrigger value="clients"
                ><PlugZap aria-hidden="true" />Sistemas conectados</TabsTrigger
            >
            <TabsTrigger value="docs"
                ><BookOpen aria-hidden="true" />Documentación</TabsTrigger
            >
        </TabsList>

        <TabsContent value="people" class="grid gap-5">
            <PersonnelApiPanel :api="personnel_api" :can-manage="can.sync" />

            <SectionCard title="Sincronización" :icon="Link2">
                <div
                    class="flex flex-wrap items-center gap-x-8 gap-y-3 text-sm"
                >
                    <div class="flex items-center gap-2">
                        <span class="text-muted-foreground">Conexión</span>
                        <StatusBadge
                            v-if="people.configured"
                            label="Configurada"
                            tone="success"
                        />
                        <StatusBadge
                            v-else
                            label="Sin configurar"
                            tone="warning"
                        />
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="text-muted-foreground"
                            >Última sincronización</span
                        >
                        <span class="numeric font-medium">{{
                            lastSuccess
                        }}</span>
                    </div>
                </div>
            </SectionCard>

            <SectionCard title="Historial" :icon="History" padding="none">
                <EmptyState
                    v-if="runs.length === 0"
                    :icon="people.configured ? History : CloudOff"
                    title="Sin sincronizaciones"
                    :description="
                        people.configured
                            ? 'Ejecuta la primera sincronización.'
                            : 'Configura la URL y el token de la API.'
                    "
                    class="py-12"
                />
                <ul v-else class="divide-y divide-border">
                    <li v-for="run in runs" :key="run.id" class="px-5 py-3">
                        <div
                            class="flex flex-wrap items-center justify-between gap-3"
                        >
                            <div class="min-w-0">
                                <p class="font-semibold">
                                    {{ SOURCES[run.source] ?? run.source }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ fmt(run.started_at) }}
                                    <template v-if="run.started_by">
                                        · {{ run.started_by }}</template
                                    >
                                    <template v-if="summary(run)">
                                        · {{ summary(run) }}</template
                                    >
                                </p>
                            </div>
                            <div class="flex items-center gap-2">
                                <StatusBadge
                                    size="sm"
                                    :label="
                                        STATUS[run.status]?.label ?? run.status
                                    "
                                    :tone="
                                        STATUS[run.status]?.tone ?? 'neutral'
                                    "
                                />
                                <Button
                                    v-if="run.issues_count > 0"
                                    variant="ghost"
                                    size="sm"
                                    @click="
                                        expanded =
                                            expanded === run.id ? null : run.id
                                    "
                                >
                                    <AlertTriangle />
                                    {{ run.issues_count }}
                                </Button>
                            </div>
                        </div>
                        <ul
                            v-if="expanded === run.id"
                            class="mt-3 space-y-1 rounded-lg bg-surface-2 p-3 text-xs"
                        >
                            <li
                                v-for="(issue, i) in run.issues"
                                :key="i"
                                class="flex gap-2"
                            >
                                <span class="font-mono text-muted-foreground">{{
                                    issue.external_id ??
                                    issue.line ??
                                    issue.entity ??
                                    '—'
                                }}</span>
                                <span>{{ issue.message }}</span>
                            </li>
                        </ul>
                    </li>
                </ul>
            </SectionCard>
        </TabsContent>

        <TabsContent v-if="api_clients" value="clients" class="grid gap-5">
            <ClientsPanel :data="api_clients" />
        </TabsContent>

        <TabsContent v-if="api_clients" value="docs">
            <ApiDocsPanel
                :base-url="api_clients.base_url"
                :scopes="api_clients.scopes"
            />
        </TabsContent>
    </Tabs>
</template>
