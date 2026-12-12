<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Check, Copy, Ellipsis } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashCheckbox from '@/components/dash/DashCheckbox.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTab from '@/components/dash/DashTab.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTabs from '@/components/dash/DashTabs.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import DashTray from '@/components/dash/DashTray.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import CodeBlock from '@/components/serverless/CodeBlock.vue';
import DeployLogDialog from '@/components/serverless/DeployLogDialog.vue';
import DomainsPanel from '@/components/serverless/DomainsPanel.vue';
import ServerlessForm from '@/components/serverless/ServerlessForm.vue';
import {
    ago,
    appBadge,
    bare,
    copyText,
    deployBadge,
    firstError,
    isRunning,
    providerName,
    shortSha,
    took,
    triggerText,
    when,
} from '@/components/serverless/serverless';
import type {
    Account,
    Builder,
    Deployment,
    Domain,
    ServerlessApp,
} from '@/components/serverless/serverless';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { onWorkspace } from '@/lib/workspaceRoute';
import { toast } from '@/lib/toast';
import machinesRoutes from '@/routes/workspace/machines';
import serverlessRoutes from '@/routes/workspace/serverless';
import type { Workspace } from '@/types';

const props = defineProps<{
    workspace: Workspace;
    app: ServerlessApp;
    deployments: Deployment[];
    domains: Domain[];
    canManage: boolean;
    accounts: Account[];
    builders: Builder[];
    regions: { value: string; label: string }[];
    nodeVersions: string[];
    awsPolicy: string;
}>();

type Tab = 'deploys' | 'domains' | 'settings';
const TABS: readonly Tab[] = ['deploys', 'domains', 'settings'];

const tab = ref<Tab>('deploys');
const now = ref(Date.now());
const deploying = ref(false);
const removeOpen = ref(false);
const removeAtProvider = ref(true);
const removeBusy = ref(false);
const rollingBack = ref<Deployment | null>(null);
const rollbackBusy = ref(false);
const logOpen = ref(false);
const logFor = ref<{ id: number; number: number } | null>(null);

const route = computed(() => ({
    workspace: props.workspace.slug,
    app: props.app.id,
}));

const choices = computed(() => ({
    accounts: props.accounts,
    builders: props.builders,
    regions: props.regions,
    nodeVersions: props.nodeVersions,
    awsPolicy: props.awsPolicy,
}));

const listUrl = computed(
    () => onWorkspace(serverlessRoutes.index(props.workspace.slug)).url,
);

const builderUrl = computed(() =>
    props.app.builder
        ? onWorkspace(
              machinesRoutes.show({
                  workspace: props.workspace.slug,
                  machine: props.app.builder.id,
              }),
          ).url
        : null,
);

const running = computed(
    () => props.deployments.find((d) => isRunning(d.state)) ?? null,
);

const status = computed(() =>
    appBadge({
        state: props.app.state,
        last: running.value
            ? {
                  number: running.value.number,
                  state: running.value.state,
                  at: null,
              }
            : (props.app.last ?? null),
    }),
);

const account = computed(
    () => props.accounts.find((a) => a.id === props.app.integrationId) ?? null,
);

const repoHref = computed(() =>
    props.app.repo.startsWith('https://')
        ? props.app.repo.replace(/\.git$/, '')
        : null,
);

const tabs = computed<{ key: Tab; label: string; icon: FilledIconName }[]>(
    () => [
        { key: 'deploys', label: trans('Deploys'), icon: 'history' },
        { key: 'domains', label: trans('Domains'), icon: 'globe-fill' },
        { key: 'settings', label: trans('Settings'), icon: 'settings-fill' },
    ],
);

const pendingDomains = computed(
    () => props.domains.filter((d) => d.state === 'pending').length,
);

const resources = computed(() => Object.entries(props.app.resources ?? {}));

function selectTab(next: Tab): void {
    tab.value = next;
    const url = new URL(window.location.href);
    if (next === 'deploys') url.searchParams.delete('tab');
    else url.searchParams.set('tab', next);
    window.history.replaceState(window.history.state, '', url);
}

function openLog(deploy: { id: number; number: number }): void {
    logFor.value = { id: deploy.id, number: deploy.number };
    logOpen.value = true;
}

function toastErrors(errors: Record<string, string>): void {
    const message = firstError(errors);
    if (message) toast.error(message);
}

/** Opens the log of a deploy made by the request that just finished. */
function followNewest(before: number): void {
    const newest = props.deployments[0];
    if (newest && newest.id > before) {
        selectTab('deploys');
        openLog(newest);
    }
}

function newestId(): number {
    return props.deployments[0]?.id ?? 0;
}

function deploy(): void {
    const before = newestId();
    deploying.value = true;
    router.post(
        onWorkspace(serverlessRoutes.deploy(route.value)).url,
        {},
        {
            preserveScroll: true,
            onSuccess: () => followNewest(before),
            onError: toastErrors,
            onFinish: () => (deploying.value = false),
        },
    );
}

function rollback(): void {
    const target = rollingBack.value;
    if (!target) return;
    const before = newestId();
    rollbackBusy.value = true;
    router.post(
        onWorkspace(
            serverlessRoutes.rollback({
                ...route.value,
                deployment: target.id,
            }),
        ).url,
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                rollingBack.value = null;
                followNewest(before);
            },
            onError: (errors) => {
                rollingBack.value = null;
                toastErrors(errors);
            },
            onFinish: () => (rollbackBusy.value = false),
        },
    );
}

function cancel(target: Deployment): void {
    router.post(
        onWorkspace(
            serverlessRoutes.cancel({ ...route.value, deployment: target.id }),
        ).url,
        {},
        { preserveScroll: true, onError: toastErrors },
    );
}

function remove(): void {
    removeBusy.value = true;
    router.delete(onWorkspace(serverlessRoutes.destroy(route.value)).url, {
        data: { atProvider: removeAtProvider.value },
        onError: toastErrors,
        onFinish: () => (removeBusy.value = false),
    });
}

const copied = ref<string | null>(null);
function copy(text: string): void {
    copyText(
        text,
        (value) => (copied.value = value),
        () => toast.error(trans('Couldn’t copy; select it and copy by hand.')),
    );
}

function firstLine(text: string | null): string | null {
    return text ? text.split('\n')[0] : null;
}

// While a deploy runs, the page follows it.
let tick: ReturnType<typeof setInterval> | undefined;
let reload: ReturnType<typeof setTimeout> | undefined;
let polls = 0;

function scheduleReload(): void {
    clearTimeout(reload);
    const busy = running.value !== null || props.app.removing;
    reload = setTimeout(
        () => {
            polls += 1;
            if (document.visibilityState !== 'visible') {
                scheduleReload();

                return;
            }
            const only = ['app', 'deployments'];
            if (
                tab.value === 'domains' &&
                (pendingDomains.value || polls % 4 === 0)
            ) {
                only.push('domains');
            }
            router.reload({ only, onFinish: scheduleReload });
        },
        busy ? 3000 : 20000,
    );
}

// A deploy that starts or finishes changes how often the page asks.
watch(
    () => running.value?.id ?? null,
    () => scheduleReload(),
);

function onLogFinished(): void {
    router.reload({ only: ['app', 'deployments', 'domains'] });
}

onMounted(() => {
    const params = new URLSearchParams(window.location.search);
    const asked = params.get('tab');
    if (asked && (TABS as readonly string[]).includes(asked)) {
        tab.value = asked as Tab;
    }
    let follow = false;
    try {
        follow = sessionStorage.getItem('serverless.follow') === '1';
        sessionStorage.removeItem('serverless.follow');
    } catch {
        follow = false;
    }
    if (follow && running.value) {
        tab.value = 'deploys';
        openLog(running.value);
    }
    tick = setInterval(() => (now.value = Date.now()), 5000);
    scheduleReload();
});

onBeforeUnmount(() => {
    clearInterval(tick);
    clearTimeout(reload);
});
</script>

<template>
    <Head :title="app.name" />

    <DashHeader
        :crumbs="[
            { label: $t('Serverless'), href: listUrl },
            { label: app.name },
        ]"
    >
        <template v-if="canManage" #actions>
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <DashButton
                        :icon="Ellipsis"
                        :aria-label="$t('More actions')"
                        :title="$t('More actions')"
                    />
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    class="ds-modal min-w-52 font-ui"
                    align="end"
                >
                    <DropdownMenuItem v-if="app.url" as-child>
                        <a
                            :href="app.url"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            <FilledIcon name="open-fill" />
                            {{ $t('Open the site') }}
                        </a>
                    </DropdownMenuItem>
                    <DropdownMenuItem @select="selectTab('settings')">
                        <FilledIcon name="settings-fill" />
                        {{ $t('Settings') }}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        class="text-status-down!"
                        :disabled="app.removing && !app.error"
                        @select="removeOpen = true"
                    >
                        <FilledIcon name="box" />
                        {{ $t('Remove app') }}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
            <DashButton
                variant="primary"
                icon="upload-fill"
                :label="$t('Deploy')"
                :loading="deploying"
                :disabled="app.removing || running !== null"
                :title="
                    running
                        ? $t('Deploy #:number is still going', {
                              number: String(running.number),
                          })
                        : undefined
                "
                @click="deploy"
            />
        </template>
    </DashHeader>

    <div class="flex min-h-full flex-col">
        <div class="flex flex-col gap-1.5 px-6 pt-5 pb-4">
            <div class="flex flex-wrap items-center gap-3">
                <span
                    class="flex size-7 shrink-0 items-center justify-center rounded-[7px] border-[0.5px] border-edge-control bg-surface-raised shadow-tile"
                    aria-hidden="true"
                >
                    <BrandLogo
                        v-if="app.framework === 'nextjs'"
                        name="next"
                        :size="15"
                    />
                    <FilledIcon
                        v-else
                        name="globe-fill"
                        :size="15"
                        class="text-fg-muted"
                    />
                </span>
                <h1
                    class="min-w-0 truncate text-[20px]/7 font-medium tracking-[-0.02em] text-fg-primary"
                >
                    {{ app.name }}
                </h1>
                <StatusBadge v-bind="status" />
            </div>
            <p
                class="flex flex-wrap items-center gap-y-1 text-[13px]/5 tracking-[-0.005em] text-fg-tertiary max-sm:flex-col max-sm:items-start"
            >
                <span class="flex items-center gap-1.5">
                    <BrandLogo :name="app.provider" :size="13" />
                    {{ app.kind }}
                </span>
                <template v-if="app.url">
                    <span class="mx-1.5 max-sm:hidden" aria-hidden="true"
                        >·</span
                    >
                    <a
                        :href="app.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="text-fg-secondary hover:text-fg-primary hover:underline hover:underline-offset-4"
                        >{{ bare(app.url) }}</a
                    >
                </template>
                <span class="mx-1.5 max-sm:hidden" aria-hidden="true">·</span>
                <a
                    v-if="repoHref"
                    :href="repoHref"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="font-ui-mono text-[12.5px] hover:text-fg-secondary hover:underline hover:underline-offset-4"
                    >{{ app.repoName }}@{{ app.branch }}</a
                >
                <span v-else class="font-ui-mono text-[12.5px]"
                    >{{ app.repoName }}@{{ app.branch }}</span
                >
                <template v-if="app.builder">
                    <span class="mx-1.5 max-sm:hidden" aria-hidden="true"
                        >·</span
                    >
                    <span class="flex items-center gap-1">
                        {{ $t('Builds on') }}
                        <Link
                            v-if="builderUrl"
                            :href="builderUrl"
                            class="text-fg-secondary hover:text-fg-primary hover:underline hover:underline-offset-4"
                            >{{ app.builder.name }}</Link
                        >
                        <span
                            v-if="!app.builder.online"
                            class="text-status-pending"
                            >{{ $t('(offline)') }}</span
                        >
                    </span>
                </template>
            </p>
        </div>

        <div
            v-if="app.removing && !app.error"
            class="mx-6 mb-4 flex items-start gap-2.5 rounded-[10px] border-[0.5px] border-edge-tray-panel bg-surface-tray-panel px-3.5 py-3 text-[13px]/5 text-fg-secondary"
            role="status"
        >
            <FilledIcon
                name="info-fill"
                :size="15"
                class="mt-0.5 shrink-0 text-fg-muted"
            />
            {{
                $t(
                    'Being removed. It goes from this list once what it made is gone.',
                )
            }}
        </div>
        <div
            v-else-if="app.error"
            class="mx-6 mb-4 flex items-start gap-2.5 rounded-[10px] border-[0.5px] border-[color-mix(in_srgb,var(--dash-down)_28%,transparent)] bg-[color-mix(in_srgb,var(--dash-down)_7%,transparent)] px-3.5 py-3 text-[13px]/5 text-fg-primary"
            role="alert"
        >
            <FilledIcon
                name="info-fill"
                :size="15"
                class="mt-0.5 shrink-0 text-status-down"
            />
            <span class="min-w-0 break-words">{{
                app.removing
                    ? $t(
                          'Removing it stopped: :error Remove it again to try once more, or untick the box to only take it out of ServerOS.',
                          { error: app.error },
                      )
                    : app.error
            }}</span>
        </div>

        <DashTabs>
            <DashTab
                v-for="item in tabs"
                :key="item.key"
                :label="item.label"
                :icon="item.icon"
                :active="tab === item.key"
                @click="selectTab(item.key)"
            >
                <template
                    v-if="item.key === 'domains' && domains.length"
                    #suffix
                >
                    <span class="text-fg-muted tabular-nums">{{
                        domains.length
                    }}</span>
                </template>
            </DashTab>
        </DashTabs>

        <template v-if="tab === 'deploys'">
            <template v-if="deployments.length">
                <DashTable>
                    <template #head>
                        <DashTh icon="sort-fill" :width="78" first>#</DashTh>
                        <DashTh icon="activity-fill" :width="138">{{
                            $t('State')
                        }}</DashTh>
                        <DashTh icon="branch-fill" :width="340">{{
                            $t('Commit')
                        }}</DashTh>
                        <DashTh icon="update-fill" :width="150">{{
                            $t('Trigger')
                        }}</DashTh>
                        <DashTh icon="user-fill" :width="140">{{
                            $t('Who')
                        }}</DashTh>
                        <DashTh icon="history" fill>{{ $t('When') }}</DashTh>
                    </template>

                    <DashTr
                        v-for="item in deployments"
                        :key="item.id"
                        clickable
                        @click="openLog(item)"
                    >
                        <DashTd first>
                            <span
                                class="font-ui-mono text-[12.5px]/4 font-medium text-fg-primary"
                                >#{{ item.number }}</span
                            >
                        </DashTd>
                        <DashTd>
                            <StatusBadge v-bind="deployBadge(item)" />
                        </DashTd>
                        <DashTd>
                            <span
                                class="flex max-w-[320px] min-w-0 items-center gap-2"
                            >
                                <span
                                    v-if="item.commit"
                                    class="shrink-0 font-ui-mono text-[12px]/4 text-fg-secondary"
                                    >{{ shortSha(item.commit) }}</span
                                >
                                <span
                                    class="min-w-0 truncate text-[12.5px]/4 tracking-[-0.005em]"
                                    :class="
                                        item.state === 'failed' && item.error
                                            ? 'text-status-down'
                                            : 'text-fg-tertiary'
                                    "
                                    :title="
                                        item.state === 'failed' && item.error
                                            ? item.error
                                            : (item.message ?? undefined)
                                    "
                                    >{{
                                        item.state === 'failed' && item.error
                                            ? firstLine(item.error)
                                            : (firstLine(item.message) ??
                                              (item.commit
                                                  ? ''
                                                  : $t('Latest on :branch', {
                                                        branch:
                                                            item.branch ??
                                                            app.branch,
                                                    })))
                                    }}</span
                                >
                            </span>
                        </DashTd>
                        <DashTd>
                            <span
                                class="truncate text-[12.5px]/4 text-fg-secondary"
                                >{{ triggerText(item) }}</span
                            >
                        </DashTd>
                        <DashTd>
                            <span
                                class="truncate text-[12.5px]/4 text-fg-secondary"
                                >{{
                                    item.user ??
                                    (item.trigger === 'push'
                                        ? $t('GitHub')
                                        : '–')
                                }}</span
                            >
                        </DashTd>
                        <DashTd>
                            <span
                                class="truncate text-[12px]/4 text-fg-muted"
                                :title="when(item.createdAt)"
                                >{{ ago(item.createdAt, now) }}</span
                            >
                            <span
                                v-if="took(item, now)"
                                class="shrink-0 font-ui-mono text-[11.5px]/4 text-fg-faint"
                                >{{ took(item, now) }}</span
                            >
                            <span class="min-w-0 flex-1" />
                            <DropdownMenu>
                                <DropdownMenuTrigger as-child>
                                    <button
                                        type="button"
                                        class="flex size-6 shrink-0 cursor-pointer items-center justify-center rounded-[6px] text-fg-muted hover:bg-surface-raised hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring) data-[state=open]:bg-surface-raised"
                                        :aria-label="
                                            $t('More for deploy #:number', {
                                                number: String(item.number),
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
                                    <DropdownMenuItem @select="openLog(item)">
                                        {{ $t('View log') }}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        v-if="canManage && item.canRollback"
                                        :disabled="app.removing"
                                        @select="rollingBack = item"
                                    >
                                        {{ $t('Roll back to this') }}
                                    </DropdownMenuItem>
                                    <template
                                        v-if="
                                            canManage && isRunning(item.state)
                                        "
                                    >
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem
                                            class="text-status-down!"
                                            @select="cancel(item)"
                                        >
                                            {{ $t('Cancel deploy') }}
                                        </DropdownMenuItem>
                                    </template>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </DashTd>
                    </DashTr>
                </DashTable>
                <p class="px-6 py-3 text-[12px]/4 text-fg-muted">
                    {{
                        app.deployOnPush
                            ? $t(
                                  'Every push to :branch deploys. Any deploy that went live can be put back in one click.',
                                  { branch: app.branch },
                              )
                            : $t(
                                  'Deploys only start from here. Any deploy that went live can be put back in one click.',
                              )
                    }}
                </p>
            </template>
            <div
                v-else
                class="flex flex-1 flex-col items-center justify-center px-6 py-16 text-center"
            >
                <h2
                    class="text-[15px]/6 font-medium tracking-[-0.01em] text-fg-primary"
                >
                    {{ $t('No deploys yet') }}
                </h2>
                <p class="mt-1 max-w-sm text-[13px]/5 text-fg-tertiary">
                    {{
                        $t(
                            'The first deploy builds :branch on :machine and puts it live.',
                            {
                                branch: app.branch,
                                machine: app.builder?.name ?? $t('a machine'),
                            },
                        )
                    }}
                </p>
                <DashButton
                    v-if="canManage"
                    class="mt-5"
                    variant="primary"
                    icon="upload-fill"
                    :label="$t('Deploy')"
                    :loading="deploying"
                    :disabled="app.removing"
                    @click="deploy"
                />
            </div>
        </template>

        <div v-else-if="tab === 'domains'" class="px-5 py-4 md:px-6">
            <DomainsPanel
                class="max-w-4xl"
                :workspace-slug="workspace.slug"
                :app="app"
                :domains="domains"
                :can-manage="canManage"
                :now="now"
            />
        </div>

        <div
            v-else
            class="grid items-start gap-3 px-5 py-4 md:px-6 xl:grid-cols-[minmax(0,1fr)_380px]"
        >
            <ServerlessForm
                :key="app.id"
                tray
                :workspace-slug="workspace.slug"
                :choices="choices"
                :app="app"
                :can-manage="canManage"
            >
                <template v-if="canManage" #footer="{ processing, dirty }">
                    <div
                        class="z-10 flex items-center gap-3 rounded-[10px] border-[0.5px] border-edge-tray-panel bg-surface-tray-panel px-4 py-2.5"
                        :class="{ 'sticky bottom-3 shadow-tile': dirty }"
                    >
                        <span class="text-[12.5px]/4 text-fg-muted">{{
                            dirty
                                ? $t('The next deploy uses what you save.')
                                : $t('No changes.')
                        }}</span>
                        <span class="grow" />
                        <DashButton
                            type="submit"
                            variant="primary"
                            :label="$t('Save')"
                            :loading="processing"
                            :disabled="!dirty"
                        />
                    </div>
                </template>
            </ServerlessForm>

            <div class="flex flex-col gap-3">
                <DashTray
                    icon="package-fill"
                    :title="$t('What ServerOS made')"
                    panel-class="px-0 py-0"
                >
                    <template v-if="account" #meta>
                        <span class="flex items-center gap-1 text-fg-tertiary">
                            <BrandLogo :name="app.provider" :size="12" />
                            {{ account.label }}
                        </span>
                    </template>
                    <dl v-if="resources.length" class="flex flex-col">
                        <div
                            v-for="[label, value] in resources"
                            :key="label"
                            class="flex flex-col gap-0.5 border-b-[0.5px] border-edge-tabs px-[18px] py-2.5 last:border-b-0"
                        >
                            <dt class="text-[12px]/4 text-fg-muted">
                                {{ $t(label) }}
                            </dt>
                            <dd class="min-w-0">
                                <button
                                    type="button"
                                    class="group -mx-1.5 flex w-[calc(100%+12px)] cursor-pointer items-start gap-2 rounded-[5px] px-1.5 py-0.5 text-left font-ui-mono text-[12px]/[18px] break-all text-fg-primary hover:bg-surface-hover focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                    :title="$t('Copy')"
                                    @click="copy(value)"
                                >
                                    <span class="min-w-0 flex-1">{{
                                        value
                                    }}</span>
                                    <component
                                        :is="copied === value ? Check : Copy"
                                        class="mt-[3px] size-3 shrink-0 text-fg-faint group-hover:text-fg-secondary"
                                        :stroke-width="1.75"
                                    />
                                </button>
                            </dd>
                        </div>
                    </dl>
                    <p
                        v-else
                        class="px-[18px] py-4 text-[13px]/5 text-fg-muted"
                    >
                        {{
                            $t(
                                'Nothing yet. The first deploy makes it at :provider.',
                                { provider: providerName(app.provider) },
                            )
                        }}
                    </p>
                </DashTray>

                <DashTray
                    v-if="app.provider === 'aws'"
                    icon="key-fill"
                    :title="$t('IAM policy')"
                    panel-class="gap-2.5 px-[18px] py-3"
                >
                    <p class="text-[12.5px]/[18px] text-fg-tertiary">
                        {{
                            $t(
                                'The AWS key needs this policy as well, to make the Lambda function, bucket, CloudFront distribution and certificates.',
                            )
                        }}
                    </p>
                    <CodeBlock
                        :code="awsPolicy"
                        :label="$t('IAM policy')"
                        :max-height="260"
                    />
                </DashTray>
            </div>
        </div>
    </div>

    <DeployLogDialog
        v-model:open="logOpen"
        :workspace-slug="workspace.slug"
        :app-id="app.id"
        :deployment-id="logFor?.id ?? null"
        :number="logFor?.number ?? null"
        :can-manage="canManage"
        @finished="onLogFinished"
    />

    <Dialog
        :open="rollingBack !== null"
        @update:open="(value) => !value && (rollingBack = null)"
    >
        <DialogContent class="gap-0 p-0 font-ui sm:max-w-md">
            <div class="flex flex-col gap-1 p-5">
                <DialogTitle class="text-[15px]/6 font-medium text-fg-primary">
                    {{
                        $t('Put deploy #:number back?', {
                            number: String(rollingBack?.number ?? ''),
                        })
                    }}
                </DialogTitle>
                <DialogDescription class="text-[13px]/5 text-fg-tertiary">
                    {{
                        $t(
                            'It goes live again as a new deploy, without a build. Settings changed since then aren’t part of it.',
                        )
                    }}
                </DialogDescription>
            </div>
            <div class="dash-card-footer gap-2">
                <DashButton :label="$t('Cancel')" @click="rollingBack = null" />
                <DashButton
                    variant="primary"
                    :label="$t('Roll back')"
                    :loading="rollbackBusy"
                    @click="rollback"
                />
            </div>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="removeOpen">
        <DialogContent class="gap-0 p-0 font-ui sm:max-w-md">
            <div class="flex flex-col gap-1 p-5">
                <DialogTitle class="text-[15px]/6 font-medium text-fg-primary">
                    {{ $t('Remove :name?', { name: app.name }) }}
                </DialogTitle>
                <DialogDescription class="text-[13px]/5 text-fg-tertiary">
                    {{
                        $t(
                            'Its deploys and domains go from ServerOS. The repository isn’t touched.',
                        )
                    }}
                </DialogDescription>
                <label
                    class="mt-3 flex cursor-pointer items-start gap-2.5 rounded-[8px] border-[0.5px] border-edge-tray-panel bg-surface-tray-panel px-3 py-2.5"
                >
                    <DashCheckbox
                        v-model="removeAtProvider"
                        class="mt-0.5"
                        :label="
                            $t('Also delete what it made at :provider', {
                                provider: providerName(app.provider),
                            })
                        "
                    />
                    <span class="flex flex-col">
                        <span class="text-[13px]/5 text-fg-primary">{{
                            $t('Also delete what it made at :provider', {
                                provider: providerName(app.provider),
                            })
                        }}</span>
                        <span class="text-[12px]/4 text-fg-muted">{{
                            app.provider === 'aws'
                                ? $t(
                                      'The Lambda function or bucket, the CloudFront distribution and its certificates.',
                                  )
                                : $t('The Worker and its custom domains.')
                        }}</span>
                    </span>
                </label>
            </div>
            <div class="dash-card-footer gap-2">
                <DashButton :label="$t('Cancel')" @click="removeOpen = false" />
                <DashButton
                    variant="danger"
                    :label="$t('Remove app')"
                    :loading="removeBusy"
                    @click="remove"
                />
            </div>
        </DialogContent>
    </Dialog>
</template>
