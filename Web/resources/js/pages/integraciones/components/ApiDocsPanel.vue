<script setup lang="ts">
import { BookOpen, Copy, Lock, Webhook } from '@lucide/vue';
import { computed } from 'vue';
import { toast } from 'vue-sonner';
import SectionCard from '@/components/app/SectionCard.vue';
import { Button } from '@/components/ui/button';
import type { ScopeGroup } from '../types';

/**
 * Referencia breve de la API de integración. El detalle completo está en
 * docs/api/INTEGRACIONES.md.
 */
const props = defineProps<{ baseUrl: string; scopes: ScopeGroup[] }>();

type Endpoint = { method: 'GET' | 'POST' | 'PUT'; path: string; scope: string };

const endpoints: Endpoint[] = [
    { method: 'GET', path: '/me', scope: '—' },
    { method: 'GET', path: '/colaboradores', scope: 'employees:read' },
    { method: 'GET', path: '/colaboradores/{numero}', scope: 'employees:read' },
    { method: 'POST', path: '/colaboradores', scope: 'employees:write' },
    {
        method: 'PUT',
        path: '/colaboradores/{numero}',
        scope: 'employees:write',
    },
    {
        method: 'GET',
        path: '/catalogos/{sucursales|departamentos|areas|grupos|puestos|horarios}',
        scope: 'catalogs:read',
    },
    { method: 'GET', path: '/jornadas', scope: 'attendance:read' },
    { method: 'GET', path: '/jornadas/resumen', scope: 'attendance:read' },
    { method: 'GET', path: '/marcajes', scope: 'punches:read' },
    { method: 'GET', path: '/tipos-incidencia', scope: 'incidences:read' },
    { method: 'GET', path: '/incidencias', scope: 'incidences:read' },
    { method: 'POST', path: '/incidencias', scope: 'incidences:write' },
    { method: 'GET', path: '/festivos?anio=2027', scope: 'holidays:read' },
    { method: 'GET', path: '/vacaciones/saldos', scope: 'vacations:read' },
    { method: 'GET', path: '/vacaciones/solicitudes', scope: 'vacations:read' },
    { method: 'GET', path: '/nomina/noi', scope: 'payroll:read' },
];

const curl = computed(
    () =>
        `curl -H "Authorization: Bearer $MRCLOCK_TOKEN" \\\n  "${props.baseUrl}/jornadas?desde=2026-11-23&hasta=2026-11-29&per_page=100"`,
);

const METHOD_CLASS: Record<Endpoint['method'], string> = {
    GET: 'bg-info-soft text-info-soft-foreground',
    POST: 'bg-brand-soft text-brand-soft-foreground',
    PUT: 'bg-warning-soft text-warning-soft-foreground',
};

async function copy(text: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        toast.success('Copiado.');
    } catch {
        toast.error('No se pudo copiar.');
    }
}
</script>

<template>
    <div class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_22rem]">
        <SectionCard
            title="Endpoints"
            :description="baseUrl"
            :icon="BookOpen"
            padding="none"
            divided
        >
            <ul class="divide-y text-sm">
                <li
                    v-for="e in endpoints"
                    :key="e.method + e.path"
                    class="flex flex-wrap items-center gap-3 px-5 py-2.5"
                >
                    <span
                        :class="[
                            'w-12 rounded-md py-0.5 text-center font-mono text-[0.7rem] font-semibold',
                            METHOD_CLASS[e.method],
                        ]"
                        >{{ e.method }}</span
                    >
                    <code class="min-w-0 flex-1 truncate font-mono text-xs">{{
                        e.path
                    }}</code>
                    <code
                        class="font-mono text-[0.7rem] text-muted-foreground"
                        >{{ e.scope }}</code
                    >
                </li>
            </ul>
            <template #footer>
                <p class="px-5 py-3 text-xs text-muted-foreground">
                    No existe ningún endpoint para crear o modificar marcajes.
                    Las incidencias entran pendientes de autorización.
                </p>
            </template>
        </SectionCard>

        <div class="grid content-start gap-5">
            <SectionCard title="Autenticación" :icon="Lock">
                <div class="grid gap-3 text-sm">
                    <p>
                        Cabecera
                        <code class="font-mono text-xs"
                            >Authorization: Bearer mrc_…</code
                        >
                    </p>
                    <div class="relative">
                        <pre
                            class="overflow-x-auto rounded-lg bg-surface-2 p-3 font-mono text-[0.7rem] leading-relaxed"
                            >{{ curl }}</pre>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            class="absolute top-1 right-1"
                            aria-label="Copiar ejemplo"
                            @click="copy(curl)"
                        >
                            <Copy aria-hidden="true" />
                        </Button>
                    </div>
                    <ul class="grid gap-1 text-xs text-muted-foreground">
                        <li>
                            Paginación por cursor: <code>meta.next_cursor</code>
                        </li>
                        <li>
                            Filtros: <code>updated_since</code>,
                            <code>desde</code>/<code>hasta</code>
                        </li>
                        <li>
                            Escrituras: cabecera <code>Idempotency-Key</code>
                        </li>
                        <li>Límite: 429 con <code>Retry-After</code></li>
                    </ul>
                </div>
            </SectionCard>

            <SectionCard title="Webhooks" :icon="Webhook">
                <ul class="grid gap-1 text-xs text-muted-foreground">
                    <li>Firma <code>X-MrClock-Signature: t=…,v1=…</code></li>
                    <li>HMAC-SHA256 de <code>{t}.{cuerpo}</code></li>
                    <li>Responde 2xx; si no, se reintenta.</li>
                </ul>
            </SectionCard>

            <SectionCard title="Permisos" padding="sm">
                <dl class="grid gap-2 text-xs">
                    <template v-for="group in scopes" :key="group.group">
                        <div
                            v-for="s in group.scopes"
                            :key="s.value"
                            class="flex items-baseline justify-between gap-3"
                        >
                            <dt>
                                <code class="font-mono">{{ s.value }}</code>
                            </dt>
                            <dd class="text-right text-muted-foreground">
                                {{ s.label }}
                            </dd>
                        </div>
                    </template>
                </dl>
            </SectionCard>
        </div>
    </div>
</template>
