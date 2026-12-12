<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { describe, errorMessage } from '@/lib/errors';
import { onWorkspace } from '@/lib/workspaceRoute';
import { toast } from '@/lib/toast';
import serverlessRoutes from '@/routes/workspace/serverless';
import {
    copyText,
    deployBadge,
    firstError,
    isRunning,
    shortSha,
    took,
    triggerText,
    when,
} from './serverless';
import type { DeploymentLog } from './serverless';

const open = defineModel<boolean>('open', { required: true });

const props = defineProps<{
    workspaceSlug: string;
    appId: number;
    /** The deploy to show; its number titles the dialog before it loads. */
    deploymentId: number | null;
    number?: number | null;
    canManage: boolean;
}>();

const emit = defineEmits<{ finished: [deploy: DeploymentLog] }>();

const deploy = ref<DeploymentLog | null>(null);
const error = ref<string | null>(null);
const cancelling = ref(false);
const now = ref(Date.now());
const logBox = useTemplateRef<HTMLElement>('logBox');
const notesBox = useTemplateRef<HTMLElement>('notesBox');
let timer: ReturnType<typeof setTimeout> | undefined;
let clock: ReturnType<typeof setInterval> | undefined;
let asked: number | null = null;
let following = true;

const url = (id: number): string =>
    onWorkspace(
        serverlessRoutes.deployment({
            workspace: props.workspaceSlug,
            app: props.appId,
            deployment: id,
        }),
    ).url;

async function load(id: number): Promise<void> {
    clearTimeout(timer);
    try {
        const response = await fetch(url(id), {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        if (asked !== id) return;
        if (!response.ok) {
            error.value = describe(
                response.status,
                await response.text().catch(() => ''),
            );
            timer = setTimeout(() => load(id), 4000);

            return;
        }
        const before = deploy.value?.id === id ? deploy.value.state : null;
        const next = (await response.json()) as DeploymentLog;
        if (asked !== id) return;
        deploy.value = next;
        error.value = null;
        if (isRunning(deploy.value.state)) {
            timer = setTimeout(() => load(id), 1500);
        } else if (before !== null && isRunning(before)) {
            emit('finished', deploy.value);
        }
    } catch (cause) {
        if (asked !== id) return;
        error.value = errorMessage(cause);
        timer = setTimeout(() => load(id), 4000);
    }
}

watch(
    () => [open.value, props.deploymentId] as const,
    ([isOpen, id]) => {
        clearTimeout(timer);
        clearInterval(clock);
        if (!isOpen || !id) {
            asked = null;

            return;
        }
        if (asked !== id) {
            deploy.value = null;
            error.value = null;
            following = true;
        }
        asked = id;
        clock = setInterval(() => (now.value = Date.now()), 1000);
        void load(id);
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    // A request still in flight then sees it isn't wanted, and starts no new timer.
    asked = null;
    clearTimeout(timer);
    clearInterval(clock);
});

const running = computed(() =>
    deploy.value ? isRunning(deploy.value.state) : false,
);

const heading = computed(() => {
    const number = deploy.value?.number ?? props.number;

    return number
        ? trans('Deploy #:number', { number: String(number) })
        : trans('Deploy');
});

const meta = computed(() => {
    const d = deploy.value;
    if (!d) return '';

    return [
        triggerText(d),
        d.user,
        d.machine ? trans('on :machine', { machine: d.machine }) : null,
        when(d.createdAt),
        took(d, now.value),
    ]
        .filter(Boolean)
        .join(' · ');
});

const commitLine = computed(() => {
    const d = deploy.value;
    if (!d || (!d.commit && !d.message)) return null;

    return {
        sha: shortSha(d.commit),
        message: d.message?.split('\n')[0] ?? null,
        branch: d.branch,
    };
});

const failed = computed(() => deploy.value?.state === 'failed');

function onScroll(): void {
    const box = logBox.value;
    if (box) {
        following = box.scrollHeight - box.scrollTop - box.clientHeight < 24;
    }
}

watch(
    () => deploy.value?.log.length ?? 0,
    () => {
        if (!following) return;
        void nextTick(() => {
            if (logBox.value)
                logBox.value.scrollTop = logBox.value.scrollHeight;
        });
    },
);

watch(
    () => deploy.value?.notes.length ?? 0,
    () =>
        void nextTick(() => {
            if (notesBox.value)
                notesBox.value.scrollTop = notesBox.value.scrollHeight;
        }),
);

function cancel(): void {
    const d = deploy.value;
    if (!d || cancelling.value) return;
    cancelling.value = true;
    router.post(
        onWorkspace(
            serverlessRoutes.cancel({
                workspace: props.workspaceSlug,
                app: props.appId,
                deployment: d.id,
            }),
        ).url,
        {},
        {
            preserveScroll: true,
            onError: (errors) => {
                const message = firstError(errors);
                if (message) toast.error(message);
            },
            onFinish: () => {
                cancelling.value = false;
                void load(d.id);
            },
        },
    );
}

const copied = ref(false);
function copy(text: string): void {
    copyText(
        text,
        (value) => (copied.value = value !== null),
        () => toast.error(trans('Couldn’t copy; select it and copy by hand.')),
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal flex max-h-[85svh] flex-col font-ui text-foreground sm:max-w-3xl"
        >
            <DialogHeader class="min-w-0 pr-6">
                <DialogTitle class="flex min-w-0 items-center gap-2.5">
                    <span class="truncate">{{ heading }}</span>
                    <StatusBadge v-if="deploy" v-bind="deployBadge(deploy)" />
                </DialogTitle>
                <DialogDescription class="truncate">
                    {{ meta || $t('Loading…') }}
                </DialogDescription>
            </DialogHeader>

            <p
                v-if="commitLine"
                class="flex min-w-0 items-center gap-2 text-[13px]/5 text-fg-secondary"
            >
                <span
                    v-if="commitLine.sha"
                    class="shrink-0 rounded-[5px] bg-surface-well px-1.5 font-ui-mono text-[12px]/5 text-fg-primary"
                    >{{ commitLine.sha }}</span
                >
                <span class="min-w-0 truncate">{{ commitLine.message }}</span>
                <span
                    v-if="commitLine.branch"
                    class="ml-auto shrink-0 font-ui-mono text-[12px]/4 text-fg-muted"
                    >{{ commitLine.branch }}</span
                >
            </p>

            <div
                v-if="failed && deploy?.explanation"
                class="flex flex-col gap-1 rounded-[10px] border-[0.5px] border-edge-tray-panel bg-surface-tray-panel px-3.5 py-3 text-[13px]/5"
            >
                <p class="text-fg-primary">{{ deploy.explanation.cause }}</p>
                <p class="text-fg-secondary">{{ deploy.explanation.fix }}</p>
                <div
                    v-if="deploy.explanation.command"
                    class="mt-1 flex min-w-0 items-center gap-2"
                >
                    <code
                        class="min-w-0 flex-1 truncate rounded-[6px] bg-surface-well px-2 py-1 font-ui-mono text-[12px]/4 text-fg-primary"
                        >{{ deploy.explanation.command }}</code
                    >
                    <DashButton
                        size="sm"
                        :label="copied ? $t('Copied') : $t('Copy')"
                        @click="copy(deploy.explanation.command)"
                    />
                </div>
            </div>
            <p
                v-else-if="failed && deploy?.error"
                class="rounded-[10px] border-[0.5px] border-edge-tray-panel bg-surface-tray-panel px-3.5 py-3 text-[13px]/5 text-fg-primary"
            >
                {{ deploy.error }}
            </p>

            <ol
                v-if="deploy && deploy.notes.length"
                ref="notesBox"
                class="flex max-h-32 shrink-0 flex-col gap-0.5 overflow-y-auto rounded-[10px] border-[0.5px] border-edge-tray-panel bg-surface-tray-panel px-3.5 py-2.5 text-[12.5px]/[18px]"
                :aria-label="$t('What ServerOS did')"
            >
                <li
                    v-for="(note, index) in deploy.notes"
                    :key="index"
                    class="flex gap-2 text-fg-secondary last:text-fg-primary"
                >
                    <span
                        class="mt-[7px] size-1 shrink-0 rounded-full bg-fg-faint"
                        aria-hidden="true"
                    />
                    <span class="min-w-0 break-words">{{ note }}</span>
                </li>
            </ol>

            <div
                ref="logBox"
                class="min-h-48 grow overflow-auto rounded-[10px] border-[0.5px] border-edge-tray-panel bg-surface-well px-3.5 py-3 font-ui-mono text-[12px]/5 whitespace-pre-wrap text-fg-secondary"
                role="log"
                :aria-label="$t('Build log')"
                @scroll="onScroll"
            >
                <template v-if="deploy">
                    <div
                        v-for="(line, index) in deploy.log"
                        :key="`l${index}`"
                        class="min-h-5 break-all"
                    >
                        {{ line }}
                    </div>
                    <p v-if="deploy.log.length === 0" class="text-fg-faint">
                        {{
                            running
                                ? deploy.state === 'queued'
                                    ? $t('Waiting for the build machine…')
                                    : $t(
                                          'Waiting for the build to say something…',
                                      )
                                : $t('The build sent no output.')
                        }}
                    </p>
                </template>
                <p v-else-if="!error" class="text-fg-faint">
                    {{ $t('Loading…') }}
                </p>
            </div>

            <p v-if="error" class="text-[13px]/5 text-status-down" role="alert">
                {{ error }}
            </p>

            <div class="flex items-center justify-end gap-2">
                <span
                    v-if="running"
                    class="mr-auto flex items-center gap-1.5 text-[12px]/4 text-fg-muted"
                >
                    <span
                        class="size-1.5 animate-pulse rounded-full bg-status-deploying"
                        aria-hidden="true"
                    />
                    {{ $t('Following live') }}
                </span>
                <DashButton
                    v-if="canManage && running"
                    size="sm"
                    :label="$t('Cancel deploy')"
                    :loading="cancelling"
                    @click="cancel"
                />
                <DashButton
                    size="sm"
                    :label="$t('Close')"
                    @click="open = false"
                />
            </div>
        </DialogContent>
    </Dialog>
</template>
