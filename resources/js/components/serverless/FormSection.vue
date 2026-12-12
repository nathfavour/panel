<script setup lang="ts">
import DashTray from '@/components/dash/DashTray.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';

/**
 * One part of the serverless form: a tray on the app's Settings tab, a
 * titled block in the new app dialog.
 */
const {
    title,
    icon,
    tray = false,
} = defineProps<{
    title: string;
    icon: FilledIconName;
    tray?: boolean;
}>();

defineSlots<{ default?: () => unknown; meta?: () => unknown }>();
</script>

<template>
    <DashTray
        v-if="tray"
        :icon="icon"
        :title="title"
        panel-class="gap-4 px-[18px] py-4"
    >
        <template v-if="$slots.meta" #meta>
            <slot name="meta" />
        </template>
        <slot />
    </DashTray>
    <section v-else class="flex flex-col gap-3.5">
        <h3
            class="flex items-center gap-2 text-[11px]/[14px] font-medium tracking-[0.08em] text-fg-muted uppercase"
        >
            {{ title }}
            <span v-if="$slots.meta" class="ml-auto normal-case">
                <slot name="meta" />
            </span>
        </h3>
        <slot />
    </section>
</template>
