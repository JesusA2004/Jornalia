<script setup lang="ts">
import type { TabsListProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { cn } from "@/lib/utils"
import { TabsIndicator, TabsList } from "reka-ui"

const props = defineProps<TabsListProps & { class?: HTMLAttributes["class"] }>()

const delegatedProps = reactiveOmit(props, "class")
</script>

<template>
  <TabsList
    data-slot="tabs-list"
    v-bind="delegatedProps"
    :class="cn(
      'relative isolate bg-surface-2 text-muted-foreground inline-flex h-9 w-fit items-center justify-center rounded-lg p-0.75 ring-1 ring-inset ring-border',
      props.class,
    )"
  >
    <slot />
    <!-- Pastilla que se desliza hasta la pestaña activa, con filo cian. -->
    <TabsIndicator
      data-slot="tabs-indicator"
      class="pointer-events-none absolute top-1/2 left-0 -z-10 h-(--reka-tabs-indicator-thickness) w-(--reka-tabs-indicator-size) translate-x-(--reka-tabs-indicator-position) -translate-y-1/2 rounded-md bg-card shadow-elev-1 ring-1 ring-border transition-[translate,width] duration-300 ease-(--ease-emphasized) after:absolute after:inset-x-2.5 after:-bottom-px after:h-0.5 after:rounded-full after:bg-brand dark:bg-surface-3"
    />
  </TabsList>
</template>
