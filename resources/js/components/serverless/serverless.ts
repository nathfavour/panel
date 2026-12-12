import { trans } from 'laravel-vue-i18n';
import type { Explanation } from '@/components/apps/appTypes';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';

export type Framework = 'nextjs' | 'static';
export type Provider = 'cloudflare' | 'aws';
export type AppState = 'new' | 'live' | 'failed' | 'removing';
export type DeployState =
    | 'queued'
    | 'building'
    | 'activating'
    | 'succeeded'
    | 'failed'
    | 'cancelled';
export type DeployTrigger = 'manual' | 'push' | 'rollback';

export type ServerlessRow = {
    id: number;
    name: string;
    slug: string;
    framework: Framework;
    provider: Provider;
    kind: string;
    repo: string;
    repoName: string;
    branch: string;
    url: string | null;
    state: AppState;
    account: string | null;
    domains: number;
    live: { number: number; commit: string | null; at: string | null } | null;
    last: { number: number; state: DeployState; at: string | null } | null;
};

export type EnvPair = { key: string; value: string | null };

export type ServerlessApp = ServerlessRow & {
    error: string | null;
    baseDir: string | null;
    installCommand: string | null;
    buildCommand: string | null;
    outputDir: string | null;
    nodeVersion: string;
    spa: boolean;
    deployOnPush: boolean;
    region: string | null;
    integrationId: number | null;
    builderMachineId: number | null;
    builder: { id: number; name: string; online: boolean } | null;
    env: EnvPair[];
    resources: Record<string, string>;
    removing: boolean;
};

export type Deployment = {
    id: number;
    number: number;
    state: DeployState;
    trigger: DeployTrigger;
    branch: string | null;
    commit: string | null;
    message: string | null;
    version: string | null;
    error: string | null;
    live: boolean;
    canRollback: boolean;
    rollbackOf: number | null;
    user: string | null;
    machine: string | null;
    createdAt: string | null;
    startedAt: string | null;
    finishedAt: string | null;
};

export type DeploymentLog = Deployment & {
    notes: string[];
    log: string[];
    jobState: string | null;
    explanation: Explanation | null;
};

export type DnsRecord = {
    type: string;
    name: string;
    value: string;
    /** validation or traffic */
    purpose: string;
};

export type Domain = {
    id: number;
    hostname: string;
    state: 'pending' | 'active' | 'failed';
    records: DnsRecord[];
    error: string | null;
    checkedAt: string | null;
};

export type Account = {
    id: number;
    provider: Provider;
    label: string;
    region: string | null;
};

export type Builder = {
    id: number;
    name: string;
    online: boolean;
    refusal: string | null;
};

export type Choices = {
    accounts: Account[];
    builders: Builder[];
    regions: { value: string; label: string }[];
    nodeVersions: string[];
    awsPolicy: string;
};

export type Detection = {
    found: boolean;
    framework: Framework | null;
    label: string | null;
    outputDir: string | null;
    buildCommand: string | null;
    note: string | null;
};

export const RUNNING: readonly DeployState[] = [
    'queued',
    'building',
    'activating',
];

export function isRunning(state: string): boolean {
    return (RUNNING as readonly string[]).includes(state);
}

export function providerName(provider: Provider): string {
    return provider === 'aws' ? 'AWS' : 'Cloudflare';
}

export function frameworkName(framework: Framework): string {
    return framework === 'nextjs' ? 'Next.js' : trans('Static site');
}

/** Where a new app would run, in the words the panel uses for an app. */
export function kindFor(framework: Framework, provider: Provider): string {
    if (framework === 'nextjs') {
        return provider === 'aws'
            ? trans('Next.js on AWS Lambda')
            : trans('Next.js on Cloudflare Workers');
    }

    return provider === 'aws'
        ? trans('Static site on S3 and CloudFront')
        : trans('Static site on Cloudflare');
}

export function shortSha(commit: string | null | undefined): string | null {
    return commit ? commit.slice(0, 7) : null;
}

/** An address without its scheme or trailing slash. */
export function bare(url: string | null | undefined): string {
    return (url ?? '').replace(/^https?:\/\//, '').replace(/\/$/, '');
}

export function appBadge(app: Pick<ServerlessRow, 'state' | 'last'>): {
    status: DashStatus;
    label: string;
} {
    if (app.state === 'removing') {
        return { status: 'stopped', label: trans('Removing') };
    }
    if (app.last && isRunning(app.last.state)) {
        return { status: 'deploying', label: trans('Deploying') };
    }
    if (app.state === 'failed') {
        return { status: 'down', label: trans('Failing') };
    }
    if (app.state === 'live') {
        return { status: 'live', label: trans('Live') };
    }

    return { status: 'pending', label: trans('Not deployed') };
}

export function deployBadge(deploy: Pick<Deployment, 'state' | 'live'>): {
    status: DashStatus;
    label: string;
} {
    switch (deploy.state) {
        case 'queued':
            return { status: 'deploying', label: trans('Queued') };
        case 'building':
            return { status: 'deploying', label: trans('Building') };
        case 'activating':
            return { status: 'deploying', label: trans('Activating') };
        case 'failed':
            return { status: 'down', label: trans('Failed') };
        case 'cancelled':
            return { status: 'stopped', label: trans('Cancelled') };
        default:
            return deploy.live
                ? { status: 'live', label: trans('Live') }
                : { status: 'stopped', label: trans('Succeeded') };
    }
}

export function triggerText(
    deploy: Pick<Deployment, 'trigger' | 'rollbackOf'>,
): string {
    if (deploy.trigger === 'rollback') {
        return deploy.rollbackOf
            ? trans('Rollback of #:number', {
                  number: String(deploy.rollbackOf),
              })
            : trans('Rollback');
    }

    return deploy.trigger === 'push' ? trans('Push') : trans('Manual');
}

/** How long a deploy took, or has been going: "1m 12s". */
export function took(
    deploy: Pick<Deployment, 'createdAt' | 'startedAt' | 'finishedAt'>,
    now = Date.now(),
): string | null {
    const from = deploy.startedAt ?? deploy.createdAt;
    if (!from) return null;
    const end = deploy.finishedAt ? new Date(deploy.finishedAt).getTime() : now;
    const total = Math.max(
        0,
        Math.round((end - new Date(from).getTime()) / 1000),
    );
    if (total < 60) return `${total}s`;
    const minutes = Math.floor(total / 60);
    if (minutes < 60) {
        return total % 60 ? `${minutes}m ${total % 60}s` : `${minutes}m`;
    }

    return `${Math.floor(minutes / 60)}h ${minutes % 60}m`;
}

export function ago(iso: string | null | undefined, now = Date.now()): string {
    if (!iso) return '';
    const seconds = Math.max(
        0,
        Math.round((now - new Date(iso).getTime()) / 1000),
    );
    if (seconds < 60) return trans('just now');
    const minutes = Math.floor(seconds / 60);
    if (minutes < 60) {
        return trans(':time ago', {
            time: trans(':count min', { count: String(minutes) }),
        });
    }
    const hours = Math.floor(minutes / 60);
    if (hours < 24) {
        return trans(':time ago', {
            time: trans(':count h', { count: String(hours) }),
        });
    }
    const days = Math.floor(hours / 24);

    return trans(':time ago', {
        time: trans(days === 1 ? '1 day' : ':count days', {
            count: String(days),
        }),
    });
}

export function when(iso: string | null | undefined): string {
    return iso
        ? new Date(iso).toLocaleString(undefined, {
              day: 'numeric',
              month: 'short',
              hour: '2-digit',
              minute: '2-digit',
          })
        : '';
}

/** The first validation error the server sent, for a toast. */
export function firstError(errors: Record<string, string>): string | null {
    return Object.values(errors)[0] ?? null;
}

let copyTimer: ReturnType<typeof setTimeout> | undefined;

/** Copies text and calls back with it, then with null a moment later. */
export function copyText(
    text: string,
    done: (value: string | null) => void,
    failed: () => void,
): void {
    void navigator.clipboard.writeText(text).then(() => {
        done(text);
        clearTimeout(copyTimer);
        copyTimer = setTimeout(() => done(null), 1500);
    }, failed);
}
