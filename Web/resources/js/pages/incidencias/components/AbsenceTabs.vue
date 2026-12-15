<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ClipboardList, Palmtree } from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';
import { computed } from 'vue';
import { usePermissions } from '@/composables/usePermissions';
import { cn } from '@/lib/utils';

/**
 * Pestañas del módulo Incidencias: incidencias (permisos, incapacidades) y
 * vacaciones. Cada pestaña se muestra según su permiso.
 */
const page = usePage();
const { can } = usePermissions();

type Tab = {
    label: string;
    href: string;
    icon: LucideIcon;
    permission: string;
};

const tabs = computed<Tab[]>(() =>
    [
        {
            label: 'Incidencias',
            href: '/incidencias',
            icon: ClipboardList,
            permission: 'incidences.view',
        },
        {
            label: 'Vacaciones',
            href: '/vacaciones',
            icon: Palmtree,
            permission: 'vacations.view',
        },
    ].filter((tab) => can(tab.permission)),
);

const path = computed(() => page.url.split('?')[0]);

function isActive(href: string): boolean {
    return path.value === href || path.value.startsWith(`${href}/`);
}
</script>

<template>
    <nav
        v-if="tabs.length > 1"
        aria-label="Secciones de incidencias"
        class="mb-6 flex [scrollbar-width:none] gap-1 overflow-x-auto rounded-2xl border bg-surface-2 p-1"
    >
        <Link
            v-for="tab in tabs"
            :key="tab.href"
            :href="tab.href"
            preserve-scroll
            :aria-current="isActive(tab.href) ? 'page' : undefined"
            :class="
                cn(
                    'inline-flex shrink-0 items-center gap-2 rounded-xl px-3.5 py-2 text-sm font-medium text-muted-foreground transition-standard hover:bg-card/60 hover:text-foreground dark:hover:bg-surface-3/60',
                    isActive(tab.href) &&
                        'bg-card text-foreground shadow-elev-1 ring-1 ring-border dark:bg-surface-3 [&_svg]:text-brand-ink dark:[&_svg]:text-brand-strong',
                )
            "
        >
            <component :is="tab.icon" class="icon-sm" aria-hidden="true" />
            {{ tab.label }}
        </Link>
    </nav>
</template>
