<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Ellipsis, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import NewAppDialog from '@/components/serverless/NewAppDialog.vue';
import {
    ago,
    appBadge,
    bare,
    firstError,
    isRunning,
    shortSha,
} from '@/components/serverless/serverless';
import type {
    Account,
    Builder,
    Provider,
    ServerlessRow,
} from '@/components/serverless/serverless';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { onWorkspace } from '@/lib/workspaceRoute';
import { toast } from '@/lib/toast';
import { integrations } from '@/routes/workspace';
import serverlessRoutes from '@/routes/workspace/serverless';
import type { Workspace } from '@/types';

const props = defineProps<{
    workspace: Workspace;
    apps: ServerlessRow[];
    canManage: boolean;
    accounts: Account[];
    builders: Builder[];
    regions: { value: string; label: string }[];
    nodeVersions: string[];
    awsPolicy: string;
}>();

type Filter = 'all' | Provider | 'failing';

const filter = ref<Filter>('all');
const search = ref('');
const creating = ref(false);
const now = ref(Date.now());
const searchWell =
    useTemplateRef<InstanceType<typeof SearchWell>>('searchWell');

const choices = computed(() => ({
    accounts: props.accounts,
    builders: props.builders,
    regions: props.regions,
    nodeVersions: props.nodeVersions,
    awsPolicy: props.awsPolicy,
}));

function failing(app: ServerlessRow): boolean {
    return (
        app.state === 'failed' ||
        (app.last?.state === 'failed' && app.state !== 'removing')
    );
}

const counts = computed(() => ({
    all: props.apps.length,
    cloudflare: props.apps.filter((a) => a.provider === 'cloudflare').length,
    aws: props.apps.filter((a) => a.provider === 'aws').length,
    failing: props.apps.filter(failing).length,
}));

const pills = computed(() =>
    (
        [
            { value: 'all', label: trans('All'), count: counts.value.all },
            {
                value: 'cloudflare',
                label: 'Cloudflare',
                count: counts.value.cloudflare,
            },
            { value: 'aws', label: 'AWS', count: counts.value.aws },
            {
                value: 'failing',
                label: trans('Failing'),
                count: counts.value.failing,
            },
        ] as { value: Filter; label: string; count: number }[]
    ).filter((pill) => pill.value === 'all' || pill.count > 0),
);

const shown = computed(() => {
    const needle = search.value.trim().toLowerCase();

    return props.apps.filter(
        (app) =>
            (filter.value === 'all' ||
                (filter.value === 'failing'
                    ? failing(app)
                    : app.provider === filter.value)) &&
            (!needle ||
                `${app.name} ${app.repoName} ${app.branch} ${app.url ?? ''} ${app.kind}`
                    .toLowerCase()
                    .includes(needle)),
    );
});

const deploying = computed(() =>
    props.apps.some((app) => app.last && isRunning(app.last.state)),
);

const summary = computed(() => {
    const live = props.apps.filter((a) => a.state === 'live').length;
    const running = props.apps.filter(
        (a) => a.last && isRunning(a.last.state),
    ).length;

    return [
        live === 1
            ? trans('1 live')
            : trans(':count live', { count: String(live) }),
        running
            ? running === 1
                ? trans('1 deploying')
                : trans(':count deploying', { count: String(running) })
            : null,
    ]
        .filter(Boolean)
        .join(', ');
});

const connectUrl = computed(
    () => onWorkspace(integrations(props.workspace.slug)).url,
);

function showHref(app: ServerlessRow, tab?: string): string {
    return onWorkspace(
        serverlessRoutes.show(
            { workspace: props.workspace.slug, app: app.id },
            tab ? { query: { tab } } : undefined,
        ),
    ).url;
}

function open(app: ServerlessRow): void {
    router.visit(showHref(app));
}

function deploy(app: ServerlessRow): void {
    router.post(
        onWorkspace(
            serverlessRoutes.deploy({
                workspace: props.workspace.slug,
                app: app.id,
            }),
        ).url,
        {},
        {
            preserveScroll: true,
            onError: (errors) => {
                const message = firstError(errors);
                if (message) toast.error(message);
            },
        },
    );
}

function repoLogo(app: ServerlessRow): string | null {
    if (/github\.com/i.test(app.repo)) return 'github';
    if (/gitlab/i.test(app.repo)) return 'gitlab';

    return null;
}

let tick: ReturnType<typeof setInterval> | undefined;
let reload: ReturnType<typeof setTimeout> | undefined;

function scheduleReload(): void {
    clearTimeout(reload);
    reload = setTimeout(
        () => {
            if (document.visibilityState === 'visible' && !creating.value) {
                router.reload({
                    only: ['apps'],
                    onFinish: scheduleReload,
                });
            } else {
                scheduleReload();
            }
        },
        deploying.value ? 4000 : 20000,
    );
}

function onKey(event: KeyboardEvent): void {
    const target = event.target as HTMLElement | null;
    if (
        event.key === '/' &&
        !['INPUT', 'TEXTAREA', 'SELECT'].includes(target?.tagName ?? '') &&
        !target?.isContentEditable
    ) {
        event.preventDefault();
        searchWell.value?.focus();
    }
}

onMounted(() => {
    const params = new URLSearchParams(window.location.search);
    if (params.has('new') && props.canManage) creating.value = true;
    tick = setInterval(() => (now.value = Date.now()), 10000);
    scheduleReload();
    window.addEventListener('keydown', onKey);
});

onBeforeUnmount(() => {
    clearInterval(tick);
    clearTimeout(reload);
    window.removeEventListener('keydown', onKey);
});
</script>

<template>
    <Head :title="$t('Serverless')" />

    <DashHeader :crumbs="[{ label: $t('Serverless') }]">
        <template v-if="canManage && apps.length" #actions>
            <DashButton
                variant="primary"
                :icon="Plus"
                :label="$t('New app')"
                @click="creating = true"
            />
        </template>
    </DashHeader>

    <div class="flex min-h-full flex-col">
        <div
            v-if="apps.length === 0"
            class="flex flex-1 flex-col items-center justify-center px-6 py-20 text-center"
        >
            <span
                class="flex size-10 items-center justify-center rounded-[10px] border-[0.5px] border-edge-control bg-surface-raised text-fg-tertiary shadow-tile"
                aria-hidden="true"
            >
                <FilledIcon name="globe-fill" :size="20" />
            </span>
            <h2
                class="mt-4 text-[15px]/6 font-medium tracking-[-0.01em] text-fg-primary"
            >
                {{ $t('No serverless apps yet') }}
            </h2>
            <p class="mt-1 max-w-md text-[13px]/5 text-fg-tertiary">
                {{
                    $t(
                        'Deploy a Next.js app or a static site from a repository to Cloudflare or AWS. One of your machines does the build, and every push can deploy it.',
                    )
                }}
            </p>
            <DashButton
                v-if="canManage"
                class="mt-5"
                variant="primary"
                :icon="Plus"
                :label="$t('New app')"
                @click="creating = true"
            />
            <p
                v-if="canManage && accounts.length === 0"
                class="mt-4 text-[12.5px]/5 text-fg-muted"
            >
                {{ $t('It deploys with a Cloudflare or AWS account.') }}
                <a
                    :href="connectUrl"
                    class="font-medium text-dash-blue hover:underline hover:underline-offset-4"
                    >{{ $t('Connect one in Integrations') }}</a
                >
            </p>
        </div>

        <template v-else>
            <div class="flex min-h-14 flex-wrap items-center gap-2 px-5 py-3">
                <SearchWell
                    ref="searchWell"
                    v-model="search"
                    :placeholder="$t('Search apps')"
                    :width="300"
                    class="max-sm:w-full!"
                />
                <FilterPills
                    v-model="filter"
                    :label="$t('Show')"
                    :options="pills"
                />
                <span class="min-w-0 flex-1" />
                <span class="text-[12px]/4 text-fg-muted">{{ summary }}</span>
            </div>

            <DashTable class="border-t-[0.5px] border-edge-tabs">
                <template #head>
                    <DashTh icon="layers-fill" :width="300" first>{{
                        $t('App')
                    }}</DashTh>
                    <DashTh icon="activity-fill" :width="150">{{
                        $t('State')
                    }}</DashTh>
                    <DashTh icon="branch-fill" :width="230">{{
                        $t('Repository')
                    }}</DashTh>
                    <DashTh icon="history" :width="210">{{
                        $t('Live deploy')
                    }}</DashTh>
                    <DashTh icon="globe-fill" fill>{{ $t('Address') }}</DashTh>
                </template>

                <DashTr
                    v-for="app in shown"
                    :key="app.id"
                    clickable
                    @click="open(app)"
                >
                    <DashTd first>
                        <span class="flex min-w-0 items-center gap-2">
                            <BrandLogo
                                v-if="app.framework === 'nextjs'"
                                name="next"
                            />
                            <FilledIcon
                                v-else
                                name="globe-fill"
                                class="shrink-0 text-fg-muted"
                            />
                            <a
                                :href="showHref(app)"
                                class="max-w-[140px] shrink-0 truncate font-medium tracking-[-0.01em] text-fg-primary"
                                @click.prevent
                                >{{ app.name }}</a
                            >
                            <span
                                class="flex min-w-0 items-center gap-1 truncate text-[12px]/4 tracking-[-0.005em] text-fg-faint"
                            >
                                <BrandLogo
                                    :name="app.provider"
                                    :size="12"
                                    class="shrink-0"
                                />
                                <span class="truncate">{{ app.kind }}</span>
                            </span>
                        </span>
                    </DashTd>
                    <DashTd>
                        <StatusBadge v-bind="appBadge(app)" />
                        <span
                            v-if="
                                app.last &&
                                app.last.state === 'failed' &&
                                app.state !== 'removing'
                            "
                            class="truncate text-[12px]/4 text-status-down"
                            >#{{ app.last.number }}</span
                        >
                    </DashTd>
                    <DashTd>
                        <BrandLogo
                            v-if="repoLogo(app)"
                            :name="repoLogo(app)"
                            :size="14"
                        />
                        <FilledIcon
                            v-else
                            name="branch-fill"
                            :size="14"
                            class="shrink-0 text-fg-muted"
                        />
                        <span
                            class="min-w-0 truncate font-ui-mono text-[12px]/4 text-fg-secondary"
                            :title="`${app.repo}@${app.branch}`"
                            >{{ app.repoName
                            }}<span class="text-fg-faint"
                                >@{{ app.branch }}</span
                            ></span
                        >
                    </DashTd>
                    <DashTd>
                        <template v-if="app.live">
                            <span
                                class="shrink-0 font-ui-mono text-[12px]/4 text-fg-primary"
                                >#{{ app.live.number }}</span
                            >
                            <span
                                v-if="app.live.commit"
                                class="shrink-0 font-ui-mono text-[12px]/4 text-fg-tertiary"
                                >{{ shortSha(app.live.commit) }}</span
                            >
                            <span
                                class="truncate text-[12px]/4 tracking-[-0.005em] text-fg-muted"
                                >{{ ago(app.live.at, now) }}</span
                            >
                        </template>
                        <span v-else class="text-[12px]/4 text-fg-faint">{{
                            $t('Not live yet')
                        }}</span>
                    </DashTd>
                    <DashTd>
                        <a
                            v-if="app.url"
                            :href="app.url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="min-w-0 truncate text-[12.5px]/4 tracking-[-0.005em] text-fg-secondary hover:text-fg-primary hover:underline hover:underline-offset-4"
                            @click.stop
                            >{{ bare(app.url) }}</a
                        >
                        <span v-else class="font-medium text-fg-faint">–</span>
                        <span
                            v-if="app.domains"
                            class="shrink-0 text-[12px]/4 text-fg-muted"
                            >{{
                                app.domains === 1
                                    ? $t('+1 domain')
                                    : $t('+:count domains', {
                                          count: String(app.domains),
                                      })
                            }}</span
                        >
                        <span class="min-w-0 flex-1" />
                        <DropdownMenu v-if="canManage">
                            <DropdownMenuTrigger as-child>
                                <button
                                    type="button"
                                    class="flex size-6 shrink-0 cursor-pointer items-center justify-center rounded-[6px] text-fg-muted hover:bg-surface-raised hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring) data-[state=open]:bg-surface-raised"
                                    :aria-label="
                                        $t('More for :name', {
                                            name: app.name,
                                        })
                                    "
                                    @click.stop
                                >
                                    <Ellipsis class="size-4" />
                                </button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                class="min-w-44 font-ui"
                                align="end"
                                @click.stop
                            >
                                <DropdownMenuItem
                                    :disabled="
                                        app.state === 'removing' ||
                                        Boolean(
                                            app.last &&
                                            isRunning(app.last.state),
                                        )
                                    "
                                    @select="deploy(app)"
                                >
                                    {{ $t('Deploy now') }}
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    @select="
                                        router.visit(showHref(app, 'domains'))
                                    "
                                >
                                    {{ $t('Domains') }}
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    @select="
                                        router.visit(showHref(app, 'settings'))
                                    "
                                >
                                    {{ $t('Settings') }}
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </DashTd>
                </DashTr>
            </DashTable>
            <p
                v-if="shown.length === 0"
                class="px-5 py-10 text-center text-[13px]/5 text-fg-muted"
            >
                {{ $t('Nothing matches.') }}
            </p>
        </template>
    </div>

    <NewAppDialog
        v-if="canManage"
        v-model:open="creating"
        :workspace-slug="workspace.slug"
        :choices="choices"
    />
</template>
