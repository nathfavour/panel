<script setup lang="ts">
import { useForm, usePage } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashSwitch from '@/components/dash/DashSwitch.vue';
import EnvRows from '@/components/deploy/EnvRows.vue';
import RepoList from '@/components/deploy/RepoList.vue';
import type {
    GitHubRepositories,
    GitLabRepositories,
} from '@/components/deploy/RepoList.vue';
import { envRow } from '@/components/deploy/envFile';
import type { EnvRow } from '@/components/deploy/envFile';
import {
    error as errorClass,
    field,
    hint as hintClass,
    label as labelClass,
    select as selectClass,
} from '@/components/deploy/styles';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import { SelectMenu } from '@/components/ui/select';
import type { SelectMenuOption } from '@/components/ui/select';
import { onWorkspace, workspacePath } from '@/lib/workspaceRoute';
import { integrations } from '@/routes/workspace';
import githubRoutes from '@/routes/workspace/github';
import gitlabRoutes from '@/routes/workspace/gitlab';
import serverlessRoutes from '@/routes/workspace/serverless';
import CodeBlock from './CodeBlock.vue';
import FormSection from './FormSection.vue';
import { kindFor, providerName } from './serverless';
import type {
    Builder,
    Choices,
    Detection,
    Framework,
    Provider,
    ServerlessApp,
} from './serverless';

/**
 * The fields of a serverless app: the new app dialog's, and the app's
 * Settings tab (where what it is and where it runs are fixed).
 */
const props = withDefaults(
    defineProps<{
        workspaceSlug: string;
        choices: Choices;
        app?: ServerlessApp | null;
        canManage?: boolean;
        /** Laid out in trays on a page, rather than in a dialog. */
        tray?: boolean;
    }>(),
    { app: null, canManage: true, tray: false },
);

const emit = defineEmits<{ saved: [] }>();

defineSlots<{
    footer?: (props: {
        processing: boolean;
        dirty: boolean;
        ready: boolean;
    }) => unknown;
}>();

const page = usePage<{ githubApp?: boolean }>();
const editing = computed(() => props.app !== null);
const readOnly = computed(() => !props.canManage);

function usable(builder: Builder): boolean {
    return builder.online && builder.refusal === null;
}

function firstAccount(provider: Provider) {
    return props.choices.accounts.find((a) => a.provider === provider) ?? null;
}

const startProvider: Provider =
    props.app?.provider ?? props.choices.accounts[0]?.provider ?? 'cloudflare';
const startNode = props.choices.nodeVersions.includes('22')
    ? '22'
    : (props.choices.nodeVersions.at(-1) ?? '22');

const form = useForm({
    name: props.app?.name ?? '',
    framework: (props.app?.framework ?? 'nextjs') as Framework,
    provider: startProvider,
    integrationId: (props.app?.integrationId ??
        firstAccount(startProvider)?.id ??
        null) as number | null,
    region: (props.app?.region ??
        firstAccount(startProvider)?.region ??
        'us-east-1') as string | null,
    builderMachineId: (props.app?.builderMachineId ??
        props.choices.builders.find(usable)?.id ??
        null) as number | null,
    repo: props.app?.repo ?? '',
    branch: props.app?.branch ?? 'main',
    baseDir: props.app?.baseDir ?? '',
    installCommand: props.app?.installCommand ?? '',
    buildCommand: props.app?.buildCommand ?? '',
    outputDir: props.app?.outputDir ?? '',
    nodeVersion: props.app?.nodeVersion ?? startNode,
    spa: props.app?.spa ?? false,
    deployOnPush: props.app?.deployOnPush ?? true,
});

const rows = ref<EnvRow[]>(
    (props.app?.env ?? []).map((pair) => envRow(pair.key, pair.value ?? '')),
);
const rowsNow = (): string =>
    JSON.stringify(
        rows.value
            .filter((r) => r.name.trim() !== '' && r.value !== '')
            .map((r) => [r.name.trim(), r.value]),
    );
const savedRows = ref(rowsNow());
const rowsChanged = computed(() => rowsNow() !== savedRows.value);

const errors = computed(() => form.errors as Record<string, string>);
const envError = computed(
    () =>
        Object.entries(errors.value).find(([key]) =>
            key.startsWith('env'),
        )?.[1] ?? null,
);

// Which fields the person set themselves, so a detection doesn't undo them.
const touched = ref({
    name: editing.value,
    framework: editing.value,
    outputDir: editing.value,
    buildCommand: editing.value,
    region: editing.value,
});

const showBuild = ref(props.tray);

// Repository: pick one from GitHub or GitLab, or paste its address.
const repoQuery = ref(props.app?.repo ?? '');
const github = ref<GitHubRepositories | null>(null);
const gitlab = ref<GitLabRepositories | null>(null);
const picker = computed(
    () =>
        !editing.value &&
        (Boolean(page.props.githubApp) || Boolean(gitlab.value?.connected)),
);

function normalised(text: string): string {
    const value = text.trim();
    if (/^(?:www\.)?github\.com\//i.test(value)) return `https://${value}`;

    return value;
}

const repoProblem = computed(() => {
    const value = repoQuery.value.trim();
    if (value.startsWith('git@') || value.startsWith('ssh://')) {
        return trans('Use the repository’s https address.');
    }
    if (/^http:\/\//i.test(value)) {
        return trans('Use https, not http.');
    }

    return null;
});

watch(repoQuery, (text) => {
    const value = normalised(text);
    form.repo = /^https:\/\/\S+$/i.test(value) ? value : '';
});

function pickRepository(url: string): void {
    const found = [
        ...(github.value?.repositories ?? []),
        ...(gitlab.value?.repositories ?? []),
    ].find((repository) => repository.url === url);
    repoQuery.value = url;
    if (found?.branch) form.branch = found.branch;
}

async function getJson<T>(url: string): Promise<T | null> {
    try {
        const response = await fetch(url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });

        return response.ok ? ((await response.json()) as T) : null;
    } catch {
        return null;
    }
}

async function loadRepositories(): Promise<void> {
    const empty = { connected: false, accounts: [], repositories: [] };
    const [fromGitHub, fromGitLab] = await Promise.all([
        page.props.githubApp
            ? getJson<GitHubRepositories>(
                  onWorkspace(githubRoutes.repositories(props.workspaceSlug))
                      .url,
              )
            : Promise.resolve(null),
        getJson<GitLabRepositories>(
            onWorkspace(gitlabRoutes.repositories(props.workspaceSlug)).url,
        ),
    ]);
    github.value = page.props.githubApp ? (fromGitHub ?? empty) : null;
    gitlab.value = fromGitLab ?? empty;
}

// The name follows the repository until it's typed in.
watch(
    () => form.repo,
    (repo) => {
        if (touched.value.name || !repo) return;
        const last = repo
            .replace(/\.git$/, '')
            .replace(/\/+$/, '')
            .split('/')
            .pop();
        if (last) form.name = last.slice(0, 60);
    },
);

// What the repository looks like, read from its package.json on GitHub.
const detection = ref<Detection | null>(null);
const detecting = ref(false);
let detectTimer: ReturnType<typeof setTimeout> | undefined;
let detectAsked = '';

function apply(found: Detection): void {
    if (!found.found) return;
    if (found.framework && !touched.value.framework) {
        form.framework = found.framework;
    }
    if (!touched.value.outputDir) form.outputDir = found.outputDir ?? '';
    if (!touched.value.buildCommand) {
        form.buildCommand = found.buildCommand ?? '';
    }
}

async function detect(): Promise<void> {
    const key = `${form.repo}#${form.branch}#${form.baseDir}`;
    detectAsked = key;
    detecting.value = true;
    const found = await getJson<Detection>(
        onWorkspace(
            serverlessRoutes.detect(props.workspaceSlug, {
                query: {
                    repo: form.repo,
                    branch: form.branch.trim(),
                    ...(form.baseDir.trim()
                        ? { baseDir: form.baseDir.trim() }
                        : {}),
                },
            }),
        ).url,
    );
    if (detectAsked !== key) return;
    detecting.value = false;
    detection.value = found;
    if (found) apply(found);
}

watch(
    () => [form.repo, form.branch, form.baseDir] as const,
    ([repo, branch]) => {
        clearTimeout(detectTimer);
        if (editing.value) return;
        if (!/^https:\/\/github\.com\/[^/]+\/[^/]+/i.test(repo) || !branch) {
            detection.value = null;
            detecting.value = false;
            detectAsked = '';

            return;
        }
        detectTimer = setTimeout(() => void detect(), 450);
    },
);

// Where it runs.
const accounts = computed(() =>
    props.choices.accounts.filter((a) => a.provider === form.provider),
);
const accountOptions = computed<SelectMenuOption<number>[]>(() =>
    accounts.value.map((a) => ({
        value: a.id,
        label: a.label,
        hint: a.provider === 'aws' && a.region ? a.region : undefined,
    })),
);
const regionLocked = computed(() => editing.value && props.app?.live !== null);
const regionOptions = computed<SelectMenuOption<string>[]>(() =>
    props.choices.regions.map((r) => ({
        value: r.value,
        label: r.label,
        hint: r.value,
    })),
);
const regionLabel = computed(
    () =>
        props.choices.regions.find((r) => r.value === form.region)?.label ??
        form.region,
);
const connectUrl = computed(
    () =>
        onWorkspace(
            integrations(props.workspaceSlug, {
                query: { connect: form.provider },
            }),
        ).url,
);

function setProvider(provider: Provider): void {
    if (editing.value || form.provider === provider) return;
    form.provider = provider;
    const account = firstAccount(provider);
    form.integrationId = account?.id ?? null;
    if (provider === 'aws' && !touched.value.region) {
        form.region = account?.region ?? form.region ?? 'us-east-1';
    }
}

function setAccount(id: number): void {
    form.integrationId = id;
    const account = props.choices.accounts.find((a) => a.id === id);
    if (
        account?.provider === 'aws' &&
        account.region &&
        !touched.value.region &&
        !regionLocked.value
    ) {
        form.region = account.region;
    }
}

function setRegion(region: string): void {
    touched.value.region = true;
    form.region = region;
}

function setFramework(framework: Framework): void {
    if (editing.value) return;
    touched.value.framework = true;
    form.framework = framework;
}

// The machine that builds it.
const builderOptions = computed<SelectMenuOption<number>[]>(() =>
    props.choices.builders.map((b) => ({
        value: b.id,
        label: b.name,
        disabled: b.id !== props.app?.builderMachineId && !usable(b),
        hint: b.refusal ?? (b.online ? undefined : trans('Offline')),
    })),
);
const chosenBuilder = computed(
    () =>
        props.choices.builders.find((b) => b.id === form.builderMachineId) ??
        null,
);

const kind = computed(() => kindFor(form.framework, form.provider));
const isStatic = computed(() => form.framework === 'static');
const ready = computed(
    () =>
        form.repo !== '' &&
        form.branch.trim() !== '' &&
        form.name.trim() !== '' &&
        form.integrationId !== null &&
        form.builderMachineId !== null &&
        (form.provider !== 'aws' || Boolean(form.region)),
);
const dirty = computed(() => form.isDirty || rowsChanged.value);

function follow(on: boolean): void {
    try {
        if (on) sessionStorage.setItem('serverless.follow', '1');
        else sessionStorage.removeItem('serverless.follow');
    } catch {
        // Without storage the log just doesn't open by itself.
    }
}

function submit(): void {
    if (readOnly.value) return;
    const blank = (value: string) => (value.trim() === '' ? null : value);
    form.transform((data) => ({
        ...data,
        region: data.provider === 'aws' ? data.region : null,
        baseDir: blank(data.baseDir),
        installCommand: blank(data.installCommand),
        buildCommand: blank(data.buildCommand),
        outputDir: data.framework === 'static' ? blank(data.outputDir) : null,
        spa: data.framework === 'static' && data.spa,
        env: rows.value
            .filter((row) => row.name.trim() !== '' && row.value !== '')
            .map((row) => ({ key: row.name.trim(), value: row.value })),
        ...(editing.value ? {} : { deployNow: true }),
    }));
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            form.defaults();
            savedRows.value = rowsNow();
            emit('saved');
        },
        onError: (errs: Record<string, string>) => {
            follow(false);
            const keys = Object.keys(errs);
            if (
                keys.some((key) =>
                    [
                        'installCommand',
                        'buildCommand',
                        'outputDir',
                        'nodeVersion',
                    ].includes(key),
                )
            ) {
                showBuild.value = true;
            }
        },
    };
    if (props.app) {
        form.put(
            onWorkspace(
                serverlessRoutes.update({
                    workspace: props.workspaceSlug,
                    app: props.app.id,
                }),
            ).url,
            options,
        );
    } else {
        // The new app's page opens its first deploy's log.
        follow(true);
        form.post(
            onWorkspace(serverlessRoutes.store(props.workspaceSlug)).url,
            options,
        );
    }
}

onMounted(() => {
    if (!editing.value) void loadRepositories();
});

onBeforeUnmount(() => clearTimeout(detectTimer));

const focusRing =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)';
const segment = `flex cursor-pointer items-center gap-1.5 ${focusRing}`;

defineExpose({ submit });
</script>

<template>
    <form
        class="flex min-h-0 flex-col"
        :class="tray ? 'gap-3' : ''"
        novalidate
        @submit.prevent="submit"
    >
        <div
            class="flex flex-col"
            :class="tray ? 'gap-3' : 'min-h-0 gap-6 overflow-y-auto px-5 py-5'"
        >
            <FormSection
                :tray="tray"
                icon="branch-fill"
                :title="$t('Repository')"
            >
                <div class="flex flex-col gap-1.5">
                    <label for="serverless-repo" :class="labelClass">{{
                        $t('Repository')
                    }}</label>
                    <div :class="field">
                        <FilledIcon
                            name="branch-fill"
                            :size="15"
                            class="shrink-0 text-fg-muted"
                        />
                        <input
                            id="serverless-repo"
                            v-model="repoQuery"
                            type="text"
                            inputmode="url"
                            autocomplete="off"
                            spellcheck="false"
                            :disabled="readOnly"
                            :placeholder="
                                picker
                                    ? $t('Search your repos, or paste a URL')
                                    : 'https://github.com/you/site'
                            "
                            class="font-ui-mono text-[12.5px]"
                        />
                    </div>
                    <p v-if="errors.repo" :class="errorClass" role="alert">
                        {{ errors.repo }}
                    </p>
                    <p v-else-if="repoProblem" :class="errorClass" role="alert">
                        {{ repoProblem }}
                    </p>
                    <p v-else-if="!picker && !editing" :class="hintClass">
                        {{
                            $t(
                                'An https link to the repository on GitHub, GitLab or your own git server.',
                            )
                        }}
                    </p>
                </div>

                <RepoList
                    v-if="picker"
                    v-model:query="repoQuery"
                    searchless
                    :github="github"
                    :gitlab="gitlab"
                    :available="Boolean(page.props.githubApp)"
                    :connect-url="workspacePath('/settings/github/connect')"
                    :gitlab-connect-url="
                        onWorkspace(integrations(workspaceSlug)).url
                    "
                    @import="pickRepository"
                />

                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="flex flex-col gap-1.5">
                        <label for="serverless-branch" :class="labelClass">{{
                            $t('Branch')
                        }}</label>
                        <div :class="field">
                            <input
                                id="serverless-branch"
                                v-model.trim="form.branch"
                                type="text"
                                autocomplete="off"
                                spellcheck="false"
                                :disabled="readOnly"
                                placeholder="main"
                                class="font-ui-mono text-[12.5px]"
                            />
                        </div>
                        <p
                            v-if="errors.branch"
                            :class="errorClass"
                            role="alert"
                        >
                            {{ errors.branch }}
                        </p>
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label for="serverless-folder" :class="labelClass"
                            >{{ $t('Folder') }}
                            <span class="font-normal text-fg-muted">{{
                                $t('optional')
                            }}</span></label
                        >
                        <div :class="field">
                            <input
                                id="serverless-folder"
                                v-model.trim="form.baseDir"
                                type="text"
                                autocomplete="off"
                                spellcheck="false"
                                :disabled="readOnly"
                                placeholder="apps/web"
                                class="font-ui-mono text-[12.5px]"
                            />
                        </div>
                        <p
                            v-if="errors.baseDir"
                            :class="errorClass"
                            role="alert"
                        >
                            {{ errors.baseDir }}
                        </p>
                        <p v-else :class="hintClass">
                            {{ $t('For a monorepo: where the app is.') }}
                        </p>
                    </div>
                </div>

                <p
                    v-if="detecting"
                    class="flex items-center gap-2 text-[12.5px]/4 text-fg-muted"
                    role="status"
                >
                    <span
                        class="size-1.5 animate-pulse rounded-full bg-fg-faint"
                        aria-hidden="true"
                    />
                    {{ $t('Reading package.json…') }}
                </p>
                <div
                    v-else-if="detection && (detection.found || detection.note)"
                    class="flex items-start gap-2.5 rounded-[8px] border-[0.5px] border-edge-tray-panel bg-surface-tray-panel px-3 py-2.5 text-[12.5px]/[18px]"
                    role="status"
                >
                    <BrandLogo
                        v-if="detection.found"
                        :name="detection.label ?? detection.framework ?? ''"
                        :size="15"
                        class="mt-px shrink-0"
                    />
                    <FilledIcon
                        v-else
                        name="info-fill"
                        :size="15"
                        class="mt-px shrink-0 text-fg-muted"
                    />
                    <span class="flex min-w-0 flex-col gap-0.5">
                        <span
                            v-if="detection.found"
                            class="font-medium text-fg-primary"
                            >{{
                                $t('Looks like :what.', {
                                    what: detection.label ?? '',
                                })
                            }}
                            <span
                                v-if="detection.framework === 'static'"
                                class="font-normal text-fg-tertiary"
                                >{{ $t('It deploys as a static site.') }}</span
                            ></span
                        >
                        <span v-if="detection.note" class="text-fg-tertiary">{{
                            detection.note
                        }}</span>
                    </span>
                </div>
            </FormSection>

            <FormSection :tray="tray" icon="layers-fill" :title="$t('The app')">
                <div class="flex flex-col gap-1.5">
                    <label for="serverless-name" :class="labelClass">{{
                        $t('Name')
                    }}</label>
                    <div :class="field">
                        <input
                            id="serverless-name"
                            v-model="form.name"
                            type="text"
                            maxlength="60"
                            autocomplete="off"
                            :disabled="readOnly"
                            placeholder="marketing-site"
                            @input="touched.name = true"
                        />
                    </div>
                    <p v-if="errors.name" :class="errorClass" role="alert">
                        {{ errors.name }}
                    </p>
                    <p v-else-if="!editing" :class="hintClass">
                        {{
                            $t(
                                'Also its name at the provider, like the Worker or the Lambda function.',
                            )
                        }}
                    </p>
                </div>

                <div v-if="!editing" class="flex flex-col gap-1.5">
                    <span :class="labelClass">{{ $t('What it is') }}</span>
                    <div
                        class="ds-segments self-start"
                        role="group"
                        :aria-label="$t('What it is')"
                    >
                        <button
                            v-for="option in [
                                {
                                    value: 'nextjs' as const,
                                    label: 'Next.js',
                                    logo: 'next',
                                },
                                {
                                    value: 'static' as const,
                                    label: $t('Static site'),
                                    logo: null,
                                },
                            ]"
                            :key="option.value"
                            type="button"
                            :class="segment"
                            :aria-pressed="form.framework === option.value"
                            @click="setFramework(option.value)"
                        >
                            <BrandLogo
                                v-if="option.logo"
                                :name="option.logo"
                                :size="13"
                            />
                            <FilledIcon
                                v-else
                                name="globe-fill"
                                :size="13"
                                class="text-fg-muted"
                            />
                            {{ option.label }}
                        </button>
                    </div>
                    <p :class="hintClass">
                        {{
                            form.framework === 'nextjs'
                                ? $t(
                                      'Server rendering, API routes and images, on Workers or Lambda.',
                                  )
                                : $t(
                                      'Plain files from the build: Astro, Vite, Gatsby, Eleventy and the like, or plain HTML.',
                                  )
                        }}
                    </p>
                    <p v-if="errors.framework" :class="errorClass" role="alert">
                        {{ errors.framework }}
                    </p>
                </div>
            </FormSection>

            <FormSection
                :tray="tray"
                icon="globe-fill"
                :title="$t('Where it runs')"
            >
                <template v-if="editing" #meta>
                    <span
                        class="flex items-center gap-1.5 text-[12.5px] tracking-[-0.005em] text-fg-tertiary"
                    >
                        <BrandLogo :name="form.provider" :size="13" />
                        {{ kind }}
                    </span>
                </template>

                <div v-if="!editing" class="flex flex-col gap-1.5">
                    <span :class="labelClass">{{ $t('Provider') }}</span>
                    <div
                        class="ds-segments self-start"
                        role="group"
                        :aria-label="$t('Provider')"
                    >
                        <button
                            v-for="provider in ['cloudflare', 'aws'] as const"
                            :key="provider"
                            type="button"
                            :class="segment"
                            :aria-pressed="form.provider === provider"
                            @click="setProvider(provider)"
                        >
                            <BrandLogo :name="provider" :size="13" />
                            {{ providerName(provider) }}
                        </button>
                    </div>
                    <p :class="hintClass">{{ kind }}</p>
                </div>

                <div
                    class="grid gap-3"
                    :class="{ 'sm:grid-cols-2': form.provider === 'aws' }"
                >
                    <div class="flex flex-col gap-1.5">
                        <label for="serverless-account" :class="labelClass">{{
                            $t(':provider account', {
                                provider: providerName(form.provider),
                            })
                        }}</label>
                        <SelectMenu
                            v-if="accounts.length"
                            id="serverless-account"
                            :model-value="form.integrationId"
                            :options="accountOptions"
                            :disabled="readOnly"
                            :class="selectClass"
                            @update:model-value="setAccount"
                        />
                        <p
                            v-else
                            class="flex min-h-8 items-center rounded-[7px] border-[0.5px] border-dashed border-edge-control px-2.5 py-1.5 text-[12.5px]/[18px] text-fg-tertiary"
                        >
                            <span>
                                {{
                                    $t('No :provider account connected yet.', {
                                        provider: providerName(form.provider),
                                    })
                                }}
                                <a
                                    v-if="canManage"
                                    :href="connectUrl"
                                    class="font-medium text-dash-blue hover:underline hover:underline-offset-4"
                                    >{{
                                        $t('Connect :provider', {
                                            provider: providerName(
                                                form.provider,
                                            ),
                                        })
                                    }}</a
                                >
                            </span>
                        </p>
                        <p
                            v-if="errors.integrationId"
                            :class="errorClass"
                            role="alert"
                        >
                            {{ errors.integrationId }}
                        </p>
                    </div>

                    <div
                        v-if="form.provider === 'aws'"
                        class="flex flex-col gap-1.5"
                    >
                        <label for="serverless-region" :class="labelClass">{{
                            $t('Region')
                        }}</label>
                        <SelectMenu
                            v-if="!regionLocked"
                            id="serverless-region"
                            :model-value="form.region"
                            :options="regionOptions"
                            :disabled="readOnly"
                            :class="selectClass"
                            @update:model-value="setRegion"
                        />
                        <div v-else :class="[field, 'opacity-70']">
                            <span class="truncate">{{ regionLabel }}</span>
                            <span
                                class="ml-auto font-ui-mono text-[11.5px] text-fg-muted"
                                >{{ form.region }}</span
                            >
                        </div>
                        <p
                            v-if="errors.region"
                            :class="errorClass"
                            role="alert"
                        >
                            {{ errors.region }}
                        </p>
                        <p v-else-if="regionLocked" :class="hintClass">
                            {{
                                $t(
                                    'Fixed once it has gone live. A new region means a new app.',
                                )
                            }}
                        </p>
                    </div>
                </div>

                <div
                    v-if="form.provider === 'aws' && !tray"
                    class="flex flex-col gap-1.5"
                >
                    <p :class="hintClass">
                        {{
                            $t(
                                'The AWS key needs this policy as well, to make the Lambda function, bucket, CloudFront distribution and certificates.',
                            )
                        }}
                    </p>
                    <CodeBlock
                        :code="choices.awsPolicy"
                        :label="$t('IAM policy')"
                        :max-height="160"
                    />
                </div>
            </FormSection>

            <FormSection :tray="tray" icon="terminal-fill" :title="$t('Build')">
                <div class="flex flex-col gap-1.5">
                    <label for="serverless-builder" :class="labelClass">{{
                        $t('Build machine')
                    }}</label>
                    <SelectMenu
                        v-if="choices.builders.length"
                        id="serverless-builder"
                        :model-value="form.builderMachineId"
                        :options="builderOptions"
                        :disabled="readOnly"
                        :placeholder="$t('Pick a machine')"
                        :class="selectClass"
                        @update:model-value="form.builderMachineId = $event"
                    />
                    <p
                        v-else
                        class="rounded-[7px] border-[0.5px] border-dashed border-edge-control px-2.5 py-1.5 text-[12.5px]/[18px] text-fg-tertiary"
                    >
                        {{
                            $t(
                                'Builds run on one of your machines. Connect one first.',
                            )
                        }}
                    </p>
                    <p
                        v-if="errors.builderMachineId"
                        :class="errorClass"
                        role="alert"
                    >
                        {{ errors.builderMachineId }}
                    </p>
                    <p
                        v-else-if="chosenBuilder && !usable(chosenBuilder)"
                        :class="errorClass"
                    >
                        {{
                            chosenBuilder.refusal ??
                            $t(
                                ':name is offline, so deploys wait until it’s back.',
                                { name: chosenBuilder.name },
                            )
                        }}
                    </p>
                    <p v-else :class="hintClass">
                        {{
                            $t(
                                'It builds in a throwaway container there, then uploads the result.',
                            )
                        }}
                    </p>
                </div>

                <button
                    v-if="!tray"
                    type="button"
                    class="flex cursor-pointer items-center gap-1 self-start text-[13px]/5 font-medium text-fg-secondary hover:text-fg-primary"
                    :class="focusRing"
                    :aria-expanded="showBuild"
                    @click="showBuild = !showBuild"
                >
                    <ChevronRight
                        class="size-3.5 transition-transform"
                        :class="{ 'rotate-90': showBuild }"
                    />
                    {{ $t('Build settings') }}
                </button>

                <div
                    v-if="showBuild"
                    class="flex flex-col gap-3.5"
                    :class="
                        tray
                            ? ''
                            : 'rounded-[10px] border-[0.5px] border-edge-tray-panel p-3.5'
                    "
                >
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="flex flex-col gap-1.5">
                            <label
                                for="serverless-install"
                                :class="labelClass"
                                >{{ $t('Install command') }}</label
                            >
                            <div :class="field">
                                <input
                                    id="serverless-install"
                                    v-model="form.installCommand"
                                    type="text"
                                    autocomplete="off"
                                    spellcheck="false"
                                    :disabled="readOnly"
                                    placeholder="npm ci"
                                    class="font-ui-mono text-[12.5px]"
                                />
                            </div>
                            <p
                                v-if="errors.installCommand"
                                :class="errorClass"
                                role="alert"
                            >
                                {{ errors.installCommand }}
                            </p>
                            <p v-else :class="hintClass">
                                {{
                                    $t(
                                        'Empty: npm, pnpm, yarn or bun, from the lockfile.',
                                    )
                                }}
                            </p>
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label for="serverless-build" :class="labelClass">{{
                                $t('Build command')
                            }}</label>
                            <div :class="field">
                                <input
                                    id="serverless-build"
                                    v-model="form.buildCommand"
                                    type="text"
                                    autocomplete="off"
                                    spellcheck="false"
                                    :disabled="readOnly"
                                    placeholder="npm run build"
                                    class="font-ui-mono text-[12.5px]"
                                    @input="touched.buildCommand = true"
                                />
                            </div>
                            <p
                                v-if="errors.buildCommand"
                                :class="errorClass"
                                role="alert"
                            >
                                {{ errors.buildCommand }}
                            </p>
                            <p v-else :class="hintClass">
                                {{
                                    $t(
                                        'Empty: the build script in package.json.',
                                    )
                                }}
                            </p>
                        </div>
                        <div v-if="isStatic" class="flex flex-col gap-1.5">
                            <label
                                for="serverless-output"
                                :class="labelClass"
                                >{{ $t('Output folder') }}</label
                            >
                            <div :class="field">
                                <input
                                    id="serverless-output"
                                    v-model.trim="form.outputDir"
                                    type="text"
                                    autocomplete="off"
                                    spellcheck="false"
                                    :disabled="readOnly"
                                    placeholder="dist"
                                    class="font-ui-mono text-[12.5px]"
                                    @input="touched.outputDir = true"
                                />
                            </div>
                            <p
                                v-if="errors.outputDir"
                                :class="errorClass"
                                role="alert"
                            >
                                {{ errors.outputDir }}
                            </p>
                            <p v-else :class="hintClass">
                                {{
                                    $t(
                                        'Empty: the first of dist, build, out or public with an index.html.',
                                    )
                                }}
                            </p>
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <span :class="labelClass">{{
                                $t('Node.js version')
                            }}</span>
                            <div
                                class="ds-segments self-start"
                                role="group"
                                :aria-label="$t('Node.js version')"
                            >
                                <button
                                    v-for="version in choices.nodeVersions"
                                    :key="version"
                                    type="button"
                                    :class="segment"
                                    :disabled="readOnly"
                                    :aria-pressed="form.nodeVersion === version"
                                    @click="form.nodeVersion = version"
                                >
                                    {{ version }}
                                </button>
                            </div>
                            <p
                                v-if="errors.nodeVersion"
                                :class="errorClass"
                                role="alert"
                            >
                                {{ errors.nodeVersion }}
                            </p>
                        </div>
                    </div>

                    <div
                        class="flex flex-col divide-y-[0.5px] divide-edge-tabs"
                    >
                        <label
                            v-if="isStatic"
                            class="flex cursor-pointer items-center justify-between gap-4 py-2.5"
                        >
                            <span class="flex flex-col">
                                <span
                                    class="text-[13px]/5 font-medium text-fg-primary"
                                    >{{ $t('Single-page app') }}</span
                                >
                                <span :class="hintClass">{{
                                    $t(
                                        'Paths with no file get index.html, for apps that route in the browser.',
                                    )
                                }}</span>
                            </span>
                            <DashSwitch
                                v-model="form.spa"
                                :disabled="readOnly"
                                :label="$t('Single-page app')"
                            />
                        </label>
                        <label
                            class="flex cursor-pointer items-center justify-between gap-4 py-2.5"
                        >
                            <span class="flex flex-col">
                                <span
                                    class="text-[13px]/5 font-medium text-fg-primary"
                                    >{{
                                        $t('Deploy every push to :branch', {
                                            branch: form.branch || 'main',
                                        })
                                    }}</span
                                >
                                <span :class="hintClass">{{
                                    $t(
                                        'Pushes come through the GitHub App, so this works for repositories it can see.',
                                    )
                                }}</span>
                            </span>
                            <DashSwitch
                                v-model="form.deployOnPush"
                                :disabled="readOnly"
                                :label="$t('Deploy every push')"
                            />
                        </label>
                    </div>
                </div>
            </FormSection>

            <FormSection :tray="tray" icon="key-fill" :title="$t('Settings')">
                <template v-if="tray" #meta>
                    <span class="text-fg-tertiary">{{
                        $t('Environment variables')
                    }}</span>
                </template>
                <EnvRows
                    v-if="!readOnly"
                    v-model="rows"
                    :flags="false"
                    :error="envError"
                />
                <ul
                    v-else-if="app && app.env.length"
                    class="overflow-clip rounded-[8px] border-[0.5px] border-edge-tray-panel"
                >
                    <li
                        v-for="pair in app.env"
                        :key="pair.key"
                        class="flex h-9 items-center gap-3 border-b-[0.5px] border-edge-tabs px-3 last:border-b-0"
                    >
                        <span
                            class="min-w-0 flex-1 truncate font-ui-mono text-[12px]/4 text-fg-primary"
                            >{{ pair.key }}</span
                        >
                        <span class="text-[12px]/4 text-fg-faint">{{
                            $t('Hidden')
                        }}</span>
                    </li>
                </ul>
                <p v-else class="text-[12.5px]/4 text-fg-muted">
                    {{ $t('No settings.') }}
                </p>
                <p v-if="!readOnly" :class="hintClass">
                    {{
                        $t(
                            'The build gets them, and so does a Next.js app while it runs.',
                        )
                    }}
                </p>
            </FormSection>
        </div>

        <slot
            name="footer"
            :processing="form.processing"
            :dirty="dirty"
            :ready="ready"
        />
    </form>
</template>
