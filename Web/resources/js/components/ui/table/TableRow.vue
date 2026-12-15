<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"

const props = defineProps<{
  class?: HTMLAttributes["class"]
}>()
</script>

<template>
  <tr
    data-slot="table-row"
    :class="cn('hover:bg-surface-2/70 hover:shadow-[inset_2px_0_0_var(--brand)] data-[state=selected]:bg-brand-soft/60 data-[state=selected]:shadow-[inset_2px_0_0_var(--brand)] border-b transition-[background-color,box-shadow] duration-150', props.class)"
  >
    <slot />
  </tr>
</template>
