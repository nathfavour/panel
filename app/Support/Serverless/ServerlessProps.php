<?php

namespace App\Support\Serverless;

use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;
use App\Models\ServerlessDomain;
use App\Models\Workspace;
use App\Support\Deploys\DeployFailure;
use App\Support\Integrations\Aws\AwsRegions;
use App\Support\Integrations\Capability;
use App\Support\Serverless\Targets\AwsTarget;

/** Serverless apps, their deploys and domains, as the pages show them. */
final class ServerlessProps
{
    /** @return array<string, mixed> */
    public static function row(ServerlessApp $app, ?ServerlessDeployment $last): array
    {
        $live = $app->liveDeployment;

        return [
            'id' => $app->id,
            'name' => $app->name,
            'slug' => $app->slug,
            'framework' => $app->framework,
            'provider' => $app->provider,
            'kind' => $app->kindLabel(),
            'repo' => $app->repo,
            'repoName' => self::repoName($app->repo),
            'branch' => $app->branch,
            'url' => $app->url,
            'state' => $app->state,
            'account' => $app->integration?->label,
            'domains' => (int) ($app->domains_count ?? 0),
            'live' => $live === null ? null : ['number' => $live->number, 'commit' => $live->commit, 'at' => $live->finished_at?->toIso8601String()],
            'last' => $last === null ? null : ['number' => $last->number, 'state' => $last->state, 'at' => ($last->finished_at ?? $last->created_at)?->toIso8601String()],
        ];
    }

    /** @return array<string, mixed> */
    public static function app(ServerlessApp $app, bool $canManage): array
    {
        $builder = $app->builder;

        return [
            ...self::row($app, null),
            'error' => $app->error,
            'baseDir' => $app->base_dir,
            'installCommand' => $app->install_command,
            'buildCommand' => $app->build_command,
            'outputDir' => $app->output_dir,
            'nodeVersion' => $app->node_version,
            'spa' => $app->spa,
            'deployOnPush' => $app->deploy_on_push,
            'region' => $app->region,
            'integrationId' => $app->integration_id,
            'builderMachineId' => $app->builder_machine_id,
            'builder' => $builder === null ? null : ['id' => $builder->id, 'name' => $builder->name, 'online' => $builder->isOnline()],
            // Values only for people who can change them; names for everyone.
            'env' => array_map(fn (array $row) => ['key' => $row['key'], 'value' => $canManage ? $row['value'] : null], array_values(array_filter($app->env ?? [], 'is_array'))),
            'resources' => array_filter([
                'Worker' => $app->resource('script'),
                'Lambda function' => $app->resource('function_name'),
                'Function URL' => $app->resource('function_url'),
                'S3 bucket' => $app->resource('bucket'),
                'CloudFront distribution' => $app->resource('distribution_id'),
                'CloudFront address' => $app->resource('distribution_domain'),
                'Region' => $app->provider === ServerlessApp::AWS ? $app->resource('region') ?? $app->region : null,
            ]),
            'removing' => $app->state === ServerlessApp::REMOVING,
        ];
    }

    /** @return array<string, mixed> */
    public static function deployment(ServerlessDeployment $deployment, ServerlessApp $app, bool $withLog = false): array
    {
        $job = $withLog ? $deployment->job : null;

        return [
            'id' => $deployment->id,
            'number' => $deployment->number,
            'state' => $deployment->state,
            'trigger' => $deployment->trigger,
            'branch' => $deployment->branch,
            'commit' => $deployment->commit,
            'message' => $deployment->message,
            'version' => $deployment->version,
            'error' => $deployment->error,
            'live' => $app->live_deployment_id === $deployment->id,
            'canRollback' => $deployment->state === ServerlessDeployment::SUCCEEDED && $deployment->version !== null && $app->live_deployment_id !== $deployment->id,
            'rollbackOf' => $deployment->rollback_of === null ? null : ServerlessDeployment::query()->whereKey($deployment->rollback_of)->value('number'),
            'user' => $deployment->user?->name,
            'machine' => $deployment->machine_id === null ? null : Machine::query()->whereKey($deployment->machine_id)->value('name'),
            'createdAt' => $deployment->created_at?->toIso8601String(),
            'startedAt' => $deployment->started_at?->toIso8601String(),
            'finishedAt' => $deployment->finished_at?->toIso8601String(),
            ...($withLog ? [
                'notes' => $deployment->log ?? [],
                'log' => $job === null ? [] : self::buildLog($job),
                'jobState' => $job?->state,
                'explanation' => $job === null || $job->state === 'succeeded' ? null : DeployFailure::explain($job),
            ] : []),
        ];
    }

    /** @return array<string, mixed> */
    public static function domain(ServerlessDomain $domain): array
    {
        return [
            'id' => $domain->id,
            'hostname' => $domain->hostname,
            'state' => $domain->state,
            'records' => $domain->records ?? [],
            'error' => $domain->error,
            'checkedAt' => $domain->checked_at?->toIso8601String(),
        ];
    }

    /**
     * What the new app and settings forms pick from: accounts that can take
     * serverless apps, machines that can build them, and AWS's regions.
     *
     * @return array<string, mixed>
     */
    public static function choices(Workspace $workspace): array
    {
        $deploys = app(ServerlessDeploys::class);

        return [
            'accounts' => $workspace->integrations()->whereIn('provider', ServerlessApp::PROVIDERS)->orderBy('label')->get()
                ->filter(fn (Integration $i) => in_array(Capability::Serverless, $i->provider()->capabilities(), true))
                ->map(fn (Integration $i) => ['id' => $i->id, 'provider' => $i->provider, 'label' => $i->label, 'region' => is_string($i->meta['region'] ?? null) ? $i->meta['region'] : null])
                ->values(),
            'builders' => $workspace->machines()->whereNull('hosted_by')->orderBy('name')->get()
                ->map(fn (Machine $m) => ['id' => $m->id, 'name' => $m->name, 'online' => $m->isOnline(), 'refusal' => $deploys->builderRefusal($m)])
                ->values(),
            'regions' => AwsRegions::options(),
            'nodeVersions' => ServerlessApp::NODE_VERSIONS,
            'awsPolicy' => AwsTarget::policy(),
        ];
    }

    /**
     * The build's output, with the end of it the machine sent with a failure
     * when the log itself stops short.
     *
     * @return list<string>
     */
    private static function buildLog(DaemonJob $job): array
    {
        $log = array_values(array_map('strval', $job->log ?? []));
        $tail = is_array($job->error) && is_array($job->error['output_tail'] ?? null) ? $job->error['output_tail'] : [];
        // The tail has blank lines as nulls; only lines with something in them that the log doesn't have are added.
        $missing = array_values(array_filter(array_map(fn ($line) => is_string($line) ? $line : '', $tail), fn (string $line) => trim($line) !== '' && ! in_array($line, $log, true)));

        return [...$log, ...$missing];
    }

    private static function repoName(string $repo): string
    {
        $path = (string) parse_url($repo, PHP_URL_PATH);

        return preg_replace('/\.git$/', '', trim($path, '/')) ?: $repo;
    }
}
