<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    BookOpenCheck,
    Building2,
    Calculator,
    CalendarDays,
    ChevronDown,
    FileSignature,
    GitBranch,
    LocateFixed,
    MapPinned,
    Palmtree,
    ServerCog,
    TriangleAlert,
} from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';
import { computed } from 'vue';
import ApprovalFlowController from '@/actions/App/Http/Controllers/Web/Admin/ApprovalFlowController';
import AttendancePolicyController from '@/actions/App/Http/Controllers/Web/Admin/AttendancePolicyController';
import CompanySettingsController from '@/actions/App/Http/Controllers/Web/Admin/CompanySettingsController';
import HolidayController from '@/actions/App/Http/Controllers/Web/Admin/HolidayController';
import IncidenceTypeController from '@/actions/App/Http/Controllers/Web/Admin/IncidenceTypeController';
import LegalVersionController from '@/actions/App/Http/Controllers/Web/Admin/LegalVersionController';
import PayrollSettingsController from '@/actions/App/Http/Controllers/Web/Admin/PayrollSettingsController';
import PlatformSettingsController from '@/actions/App/Http/Controllers/Web/Admin/PlatformSettingsController';
import PolicyDocumentController from '@/actions/App/Http/Controllers/Web/Admin/PolicyDocumentController';
import VacationPolicyController from '@/actions/App/Http/Controllers/Web/Admin/VacationPolicyController';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { usePermissions } from '@/composables/usePermissions';
import { cn } from '@/lib/utils';

/**
 * Pestañas de Configuración (ficha 07): Empresa · Asistencia y políticas ·
 * Autorizaciones · Incidencias · Días festivos · Normativa. El resto de las
 * secciones queda en «Más».
 */
type Tab = {
    label: string;
    href: string;
    icon: LucideIcon;
    permission: string;
};

const page = usePage();
const { can } = usePermissions();

const primary = computed<Tab[]>(() =>
    [
        {
            label: 'Empresa',
            href: CompanySettingsController.edit.url(),
            icon: Building2,
            permission: 'settings.view',
        },
        {
            label: 'Asistencia y políticas',
            href: AttendancePolicyController.index.url(),
            icon: MapPinned,
            permission: 'settings.view',
        },
        {
            label: 'Autorizaciones',
            href: ApprovalFlowController.index.url(),
            icon: GitBranch,
            permission: 'settings.view',
        },
        {
            label: 'Incidencias',
            href: IncidenceTypeController.index.url(),
            icon: TriangleAlert,
            permission: 'settings.view',
        },
        {
            label: 'Días festivos',
            href: HolidayController.index.url(),
            icon: CalendarDays,
            permission: 'settings.view',
        },
        {
            label: 'Normativa',
            href: LegalVersionController.index.url(),
            icon: BookOpenCheck,
            permission: 'settings.legal',
        },
    ].filter((tab) => can(tab.permission)),
);

const more = computed<Tab[]>(() =>
    [
        {
            label: 'Vacaciones',
            href: VacationPolicyController.index.url(),
            icon: Palmtree,
            permission: 'settings.view',
        },
        {
            label: 'Nómina',
            href: PayrollSettingsController.edit.url(),
            icon: Calculator,
            permission: 'settings.view',
        },
        {
            label: 'Documentos',
            href: PolicyDocumentController.index.url(),
            icon: FileSignature,
            permission: 'settings.view',
        },
        {
            label: 'Ubicación',
            href: PlatformSettingsController.location.url(),
            icon: LocateFixed,
            permission: 'settings.view',
        },
        {
            label: 'Sistema',
            href: PlatformSettingsController.system.url(),
            icon: ServerCog,
            permission: 'settings.view',
        },
    ].filter((tab) => can(tab.permission)),
);

const path = computed(() => page.url.split('?')[0]);

function isActive(href: string): boolean {
    const url = new URL(href, 'http://x').pathname;

    return url === '/configuracion'
        ? path.value === url
        : path.value.startsWith(url);
}

const activeMore = computed(
    () => more.value.find((tab) => isActive(tab.href)) ?? null,
);

const tabClass = (active: boolean) =>
    cn(
        'inline-flex h-10 shrink-0 items-center gap-2 rounded-lg px-4 text-[0.9375rem] text-muted-foreground transition-standard hover:text-foreground',
        active && 'bg-card font-semibold text-foreground shadow-elev-1',
    );
</script>

<template>
    <nav
        aria-label="Secciones de configuración"
        class="mb-6 flex w-fit max-w-full [scrollbar-width:none] items-center gap-1 overflow-x-auto rounded-xl bg-surface-2 p-1"
    >
        <Link
            v-for="tab in primary"
            :key="tab.href"
            :href="tab.href"
            preserve-scroll
            :aria-current="isActive(tab.href) ? 'page' : undefined"
            :class="tabClass(isActive(tab.href))"
        >
            <component
                :is="tab.icon"
                v-if="isActive(tab.href)"
                class="size-4"
                aria-hidden="true"
            />
            {{ tab.label }}
        </Link>

        <DropdownMenu v-if="more.length > 0">
            <DropdownMenuTrigger
                :class="tabClass(activeMore !== null)"
                :aria-current="activeMore ? 'page' : undefined"
            >
                <component
                    :is="activeMore.icon"
                    v-if="activeMore"
                    class="size-4"
                    aria-hidden="true"
                />
                {{ activeMore?.label ?? 'Más' }}
                <ChevronDown class="size-3.5 opacity-60" aria-hidden="true" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" class="min-w-44">
                <DropdownMenuItem v-for="tab in more" :key="tab.href" as-child>
                    <Link :href="tab.href" class="flex items-center gap-2">
                        <component
                            :is="tab.icon"
                            class="size-4"
                            aria-hidden="true"
                        />
                        {{ tab.label }}
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    </nav>
</template>
