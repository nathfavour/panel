<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Check, Copy, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTray from '@/components/dash/DashTray.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { onWorkspace } from '@/lib/workspaceRoute';
import { toast } from '@/lib/toast';
import serverlessRoutes from '@/routes/workspace/serverless';
import { ago, bare, copyText, firstError, providerName } from './serverless';
import type { DnsRecord, Domain, ServerlessApp } from './serverless';

const props = defineProps<{
    workspaceSlug: string;
    app: ServerlessApp;
    domains: Domain[];
    canManage: boolean;
    now: number;
}>();

const form = useForm({ hostname: '' });
const checking = ref<number | null>(null);
const removing = ref<Domain | null>(null);
const removeBusy = ref(false);
const copied = ref<string | null>(null);

const args = (domain?: Domain) => ({
    workspace: props.workspaceSlug,
    app: props.app.id,
    ...(domain ? { domain: domain.id } : {}),
});

function add(): void {
    form.transform((data) => ({
        hostname: data.hostname
            .trim()
            .replace(/^https?:\/\//i, '')
            .replace(/\/.*$/, ''),
    })).post(onWorkspace(serverlessRoutes.domains.store(args())).url, {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

function check(domain: Domain): void {
    checking.value = domain.id;
    router.post(
        onWorkspace(
            serverlessRoutes.domains.check({ ...args(), domain: domain.id }),
        ).url,
        {},
        {
            preserveScroll: true,
            only: ['domains'],
            onError: (errors) => {
                const message = firstError(errors);
                if (message) toast.error(message);
            },
            onFinish: () => (checking.value = null),
        },
    );
}

function remove(): void {
    const domain = removing.value;
    if (!domain) return;
    removeBusy.value = true;
    router.delete(
        onWorkspace(
            serverlessRoutes.domains.destroy({ ...args(), domain: domain.id }),
        ).url,
        {
            preserveScroll: true,
            onError: (errors) => {
                const message = firstError(errors);
                if (message) toast.error(message);
            },
            onFinish: () => {
                removeBusy.value = false;
                removing.value = null;
            },
        },
    );
}

function copy(text: string): void {
    copyText(
        text,
        (value) => (copied.value = value),
        () => toast.error(trans('Couldn’t copy; select it and copy by hand.')),
    );
}

function badge(domain: Domain): { status: DashStatus; label: string } {
    switch (domain.state) {
        case 'active':
            return { status: 'live', label: trans('Active') };
        case 'failed':
            return { status: 'down', label: trans('Failed') };
        default:
            return { status: 'pending', label: trans('Waiting for DNS') };
    }
}

function purpose(record: DnsRecord): string {
    if (record.purpose === 'validation') {
        return trans(
            'Validation: proves you own the name, for the HTTPS certificate. Keep it there, so the certificate renews.',
        );
    }
    if (record.purpose === 'traffic') {
        return trans('Traffic: points the name at the app.');
    }

    return record.purpose;
}
</script>

<template>
    <div class="flex flex-col gap-3">
        <DashTray
            icon="globe-fill"
            :title="$t('Custom domains')"
            panel-class="px-0 py-0"
        >
            <template #meta>
                <span class="text-fg-tertiary">{{
                    app.provider === 'cloudflare'
                        ? $t('Live as soon as they’re added')
                        : $t('HTTPS from ACM, once the DNS checks out')
                }}</span>
            </template>

            <div
                v-if="app.url"
                class="flex min-h-11 items-center gap-3 border-b-[0.5px] border-edge-tabs px-[18px] py-2"
            >
                <FilledIcon name="globe" class="shrink-0 text-fg-muted" />
                <a
                    :href="app.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="min-w-0 truncate text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary hover:underline hover:underline-offset-4"
                    >{{ bare(app.url) }}</a
                >
                <span class="shrink-0 text-[12px]/4 text-fg-muted">{{
                    $t(':provider address', {
                        provider: providerName(app.provider),
                    })
                }}</span>
            </div>

            <ul v-if="domains.length">
                <li
                    v-for="domain in domains"
                    :key="domain.id"
                    class="flex flex-col gap-3 border-b-[0.5px] border-edge-tabs px-[18px] py-3 last:border-b-0"
                >
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <a
                            v-if="domain.state === 'active'"
                            :href="`https://${domain.hostname}`"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="min-w-0 truncate text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary hover:underline hover:underline-offset-4"
                            >{{ domain.hostname }}</a
                        >
                        <span
                            v-else
                            class="min-w-0 truncate text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                            >{{ domain.hostname }}</span
                        >
                        <StatusBadge v-bind="badge(domain)" />
                        <span
                            v-if="domain.checkedAt && domain.state !== 'active'"
                            class="text-[12px]/4 text-fg-muted"
                            >{{
                                $t('Checked :time', {
                                    time: ago(domain.checkedAt, now),
                                })
                            }}</span
                        >
                        <span class="flex-1" />
                        <span v-if="canManage" class="flex shrink-0 gap-2">
                            <DashButton
                                v-if="domain.state !== 'active'"
                                size="sm"
                                :label="$t('Check now')"
                                :loading="checking === domain.id"
                                :disabled="checking !== null"
                                @click="check(domain)"
                            />
                            <DashButton
                                size="sm"
                                :label="$t('Remove')"
                                @click="removing = domain"
                            />
                        </span>
                    </div>

                    <p
                        v-if="domain.error"
                        class="text-[12.5px]/[18px] text-status-down"
                        role="alert"
                    >
                        {{ domain.error }}
                    </p>

                    <div
                        v-if="
                            domain.records.length && domain.state !== 'active'
                        "
                        class="flex flex-col gap-2"
                    >
                        <p class="text-[12.5px]/[18px] text-fg-tertiary">
                            {{
                                $t(
                                    'Add these where the domain’s DNS is managed. ServerOS checks every few minutes.',
                                )
                            }}
                        </p>
                        <div
                            v-for="record in domain.records"
                            :key="`${record.type}-${record.name}`"
                            class="overflow-hidden rounded-[8px] border-[0.5px] border-edge-tray-panel bg-surface-well"
                        >
                            <div
                                class="flex items-start gap-2 border-b-[0.5px] border-edge-tray-panel px-3 py-2"
                            >
                                <span
                                    class="shrink-0 rounded-[4px] bg-surface-raised px-1.5 font-ui-mono text-[11px]/[18px] font-medium text-fg-primary"
                                    >{{ record.type }}</span
                                >
                                <span
                                    class="text-[12px]/[18px] text-fg-tertiary"
                                    >{{ purpose(record) }}</span
                                >
                            </div>
                            <dl
                                class="grid grid-cols-[52px_minmax(0,1fr)] text-[12px]/5"
                            >
                                <template
                                    v-for="part in [
                                        {
                                            label: $t('Name'),
                                            value: record.name,
                                        },
                                        {
                                            label: $t('Value'),
                                            value: record.value,
                                        },
                                    ]"
                                    :key="part.label"
                                >
                                    <dt class="px-3 py-1.5 text-fg-muted">
                                        {{ part.label }}
                                    </dt>
                                    <dd class="min-w-0 py-1 pr-1.5">
                                        <button
                                            type="button"
                                            class="group flex w-full cursor-pointer items-start gap-2 rounded-[5px] px-1.5 py-0.5 text-left font-ui-mono break-all text-fg-primary hover:bg-surface-hover focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                            :title="$t('Copy')"
                                            @click="copy(part.value)"
                                        >
                                            <span class="min-w-0 flex-1">{{
                                                part.value
                                            }}</span>
                                            <component
                                                :is="
                                                    copied === part.value
                                                        ? Check
                                                        : Copy
                                                "
                                                class="mt-1 size-3 shrink-0 text-fg-faint group-hover:text-fg-secondary"
                                                :stroke-width="1.75"
                                            />
                                        </button>
                                    </dd>
                                </template>
                            </dl>
                        </div>
                    </div>
                </li>
            </ul>
            <p v-else class="px-[18px] py-6 text-[13px]/5 text-fg-muted">
                {{ $t('No custom domains yet.') }}
            </p>

            <form
                v-if="canManage"
                class="flex flex-col gap-1.5 border-t-[0.5px] border-edge-tabs px-[18px] py-3"
                @submit.prevent="add"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <div class="dash-field max-w-full min-w-48 grow basis-64">
                        <input
                            v-model="form.hostname"
                            type="text"
                            inputmode="url"
                            autocomplete="off"
                            spellcheck="false"
                            :aria-label="$t('Domain')"
                            :placeholder="$t('www.example.com')"
                            class="font-ui-mono text-[12.5px]"
                        />
                    </div>
                    <DashButton
                        type="submit"
                        :icon="Plus"
                        :label="$t('Add')"
                        :loading="form.processing"
                        :disabled="form.hostname.trim() === ''"
                    />
                </div>
                <p
                    v-if="form.errors.hostname"
                    class="text-[12px]/4 text-status-down"
                    role="alert"
                >
                    {{ form.errors.hostname }}
                </p>
                <p v-else class="text-[12px]/4 text-fg-muted">
                    {{
                        app.provider === 'cloudflare'
                            ? $t(
                                  'It has to be in a zone on the same Cloudflare account. Cloudflare looks after its certificate.',
                              )
                            : $t(
                                  'ServerOS asks ACM for its certificate and shows the DNS records to add.',
                              )
                    }}
                </p>
            </form>
        </DashTray>

        <Dialog
            :open="removing !== null"
            @update:open="(value) => !value && (removing = null)"
        >
            <DialogContent class="gap-0 p-0 font-ui sm:max-w-md">
                <div class="flex flex-col gap-1 p-5">
                    <DialogTitle
                        class="text-[15px]/6 font-medium text-fg-primary"
                    >
                        {{
                            $t('Take :domain off :app?', {
                                domain: removing?.hostname ?? '',
                                app: app.name,
                            })
                        }}
                    </DialogTitle>
                    <DialogDescription class="text-[13px]/5 text-fg-tertiary">
                        {{
                            $t(
                                'It stops answering for the app straight away. DNS records you added stay where they are.',
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="dash-card-footer gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="removing = null"
                    />
                    <DashButton
                        variant="danger"
                        :label="$t('Remove domain')"
                        :loading="removeBusy"
                        @click="remove"
                    />
                </div>
            </DialogContent>
        </Dialog>
    </div>
</template>
