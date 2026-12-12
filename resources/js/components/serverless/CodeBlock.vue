<script setup lang="ts">
import { Check, Copy } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import { toast } from '@/lib/toast';
import { copyText } from './serverless';

/** A block of text to copy as it is, like the IAM policy. */
const {
    code,
    label,
    maxHeight = 220,
} = defineProps<{
    code: string;
    label: string;
    maxHeight?: number;
}>();

const copied = ref(false);

function copy(): void {
    copyText(
        code,
        (value) => (copied.value = value !== null),
        () => toast.error(trans('Couldn’t copy; select it and copy by hand.')),
    );
}
</script>

<template>
    <div
        class="relative overflow-hidden rounded-[8px] border-[0.5px] border-edge-tray-panel bg-surface-well"
    >
        <button
            type="button"
            class="absolute top-1.5 right-1.5 flex h-6 cursor-pointer items-center gap-1 rounded-[6px] border-[0.5px] border-edge-control bg-surface-raised px-2 text-[12px]/4 font-medium text-fg-secondary shadow-tile hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            :aria-label="$t('Copy :what', { what: label })"
            @click="copy"
        >
            <component
                :is="copied ? Check : Copy"
                class="size-3"
                :stroke-width="2"
            />
            {{ copied ? $t('Copied') : $t('Copy') }}
        </button>
        <pre
            class="overflow-auto px-3.5 py-3 font-ui-mono text-[11.5px]/[18px] whitespace-pre text-fg-secondary"
            :style="{ maxHeight: `${maxHeight}px` }"
            :aria-label="label"
            >{{ code }}</pre>
    </div>
</template>
