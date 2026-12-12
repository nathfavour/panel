<script setup lang="ts">
import DashButton from '@/components/dash/DashButton.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import ServerlessForm from './ServerlessForm.vue';
import type { Choices } from './serverless';

const open = defineModel<boolean>('open', { default: false });

defineProps<{
    workspaceSlug: string;
    choices: Choices;
}>();
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal flex max-h-[min(92dvh,880px)] flex-col gap-0 overflow-hidden p-0 font-ui text-foreground sm:max-w-[640px]"
        >
            <div
                class="flex flex-col gap-1 border-b-[0.5px] border-edge-tabs px-5 pt-5 pb-4"
            >
                <DialogTitle
                    class="text-[15px]/6 font-medium tracking-[-0.01em] text-fg-primary"
                >
                    {{ $t('New serverless app') }}
                </DialogTitle>
                <DialogDescription class="text-[13px]/5 text-fg-tertiary">
                    {{
                        $t(
                            'A Next.js app or a static site from a repository. One of your machines builds it, then it goes to Cloudflare or AWS.',
                        )
                    }}
                </DialogDescription>
            </div>

            <ServerlessForm
                class="min-h-0 flex-1"
                :workspace-slug="workspaceSlug"
                :choices="choices"
                @saved="open = false"
            >
                <template #footer="{ processing }">
                    <div
                        class="flex shrink-0 items-center gap-2 border-t-[0.5px] border-edge-tabs px-5 py-3"
                    >
                        <span class="grow" />
                        <DashButton
                            :label="$t('Cancel')"
                            @click="open = false"
                        />
                        <DashButton
                            type="submit"
                            variant="primary"
                            :label="$t('Create and deploy')"
                            :loading="processing"
                        />
                    </div>
                </template>
            </ServerlessForm>
        </DialogContent>
    </Dialog>
</template>
