<?php

namespace App\Support;

use App\Events\DeployQueued;
use App\Models\Activity;
use App\Models\AppRemote;
use App\Models\ContainerRegistry;
use App\Models\DaemonJob;
use App\Models\DaemonRelease;
use App\Models\DeploySource;
use App\Models\ImpersonationView;
use App\Models\Machine;
use App\Models\ProjectNode;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Deploys\AppDatabase;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\AppLimits;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\AppScaling;
use App\Support\Deploys\DeployOnPush;
use App\Support\Deploys\HostControl;
use App\Support\Deploys\SettingNames;
use App\Support\GitHub\GitHubApp;
use App\Support\Imports\Dokploy\DokployData;
use App\Support\Integrations\GitLab\GitLabRepositories;
use App\Support\Integrations\OpenBao\SecretReferences;
use App\Support\Integrations\OpenBao\SecretRotation;
use App\Support\Integrations\Sentry\SentryReleases;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DaemonJobQueue
{
    public const DEPLOY_TIMEOUT_SECS = 1800;

    public const array NEEDS_PLAN = ['deploy', 'release', 'rollback', 'scale', 'service_exec', 'agent_run', 'service_clone', 'database_query', 'serverless_build'];

    private const array READS = ['database_query', 'service_logs', 'service_inspect', 'discover', 'file_list', 'file_read', 'package_updates', 'disk_usage', 'docker_resources', 'image_packages', 'repo_inspect'];

    /** @var list<callable(): void>|null jobs recorded in afterCommit(), sent once it commits */
    private static ?array $deferred = null;

    public function __construct(private readonly DaemonGatewayClient $gateway) {}

    /**
     * Runs `$work` inside a transaction with the jobs it queues recorded
     * now and sent to their machines only once the transaction commits:
     * none goes out for changes rolled back. One that can't be sent then
     * is marked refused, as it would have been straight away.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function afterCommit(callable $work): mixed
    {
        $outer = self::$deferred;
        self::$deferred = [];
        try {
            $result = $work();
            /** @var list<callable(): void> $sends filled by send() while `$work` ran */
            $sends = self::$deferred;
        } finally {
            self::$deferred = $outer;
        }
        DB::afterCommit(function () use ($sends) {
            foreach ($sends as $send) {
                try {
                    $send();
                } catch (RuntimeException $e) {
                    report($e);
                }
            }
        });

        return $result;
    }

    /** @param  array<string, mixed>  $job */
    public function unavailable(Machine $machine, ?string $kind = null, array $job = []): ?string
    {
        if (! config('daemon.commands_enabled')) {
            return 'Sending work to machines isn’t turned on for this panel.';
        }

        if ($kind !== null && ($reason = self::needsPlan($machine, $kind, $job)) !== null) {
            return $reason;
        }

        if ($machine->uid === null || $machine->disconnected_at !== null || $machine->last_seen_at === null || $machine->last_seen_at->lt(now()->subSeconds(60))) {
            return "{$machine->name} is offline, so it can’t take work right now. Check the machine is on and the ServerOS daemon is running.";
        }

        return null;
    }

    /** @param  array<string, mixed>  $job */
    public static function needsPlan(Machine $machine, string $kind, array $job = []): ?string
    {
        // A package's own machine is paid for by the package (agent time on ServerOS's machines).
        if (! in_array($kind, self::NEEDS_PLAN, true) || $machine->hosted_by !== null || $machine->workspace->isActive()) {
            return null;
        }
        // Fewer of an app's copies for another machine (stopping them, or
        // draining some) is clean-up, never new work.
        if ($kind === 'scale' && ($job['elsewhere'] ?? false) === true && is_int($job['replicas'] ?? null)
            && ($job['replicas'] === 0 || $job['replicas'] < (int) AppRemote::query()->where('node_machine_id', $machine->id)
                ->where('service', is_string($job['service'] ?? null) ? $job['service'] : '')->max('replicas'))) {
            return null;
        }

        return match ($kind) {
            'service_exec', 'agent_run' => 'The console needs a plan. Choose one in Billing to run commands again.',
            'database_query' => 'The Database tab needs a plan. Choose one in Billing to run queries again.',
            default => 'Deploys need a plan. Choose one in Billing to deploy again. Everything that’s already running keeps running.',
        };
    }

    /**
     * @param  array<string, mixed>  $job
     * @param  array<string, mixed>  $meta  more for the activity log
     *
     * @throws RuntimeException
     */
    public function deploy(Machine $machine, User $user, array $job, bool $hold = false, ?string $trigger = null, bool $noCache = false, array $meta = [], ?bool $snapshot = null): DaemonJob
    {
        $job = SentryReleases::withRelease($machine, AppScaling::forJob($machine, AppLimits::forJob($machine, $job)));
        // Building from scratch is for the one deploy that asks for it: the
        // next deploy copies this spec, so it's never left in.
        if (is_array($job['build'] ?? null)) {
            unset($job['build']['no_cache']);
        }
        if ($noCache) {
            $job['build'] = [...(is_array($job['build'] ?? null) ? $job['build'] : ['method' => 'dockerfile']), 'no_cache' => true];
        }
        // A caller whose service holds no data (copies for another machine) says so; others follow the app's setting.
        $job['snapshot_before'] = $snapshot ?? $machine->snapshotsBeforeDeploy((string) $job['service']);
        $database = $job['snapshot_before'] ? AppDatabase::for($machine, (string) $job['service'], (array) ($job['env'] ?? [])) : null;
        $job['snapshot_also'] = $database === null ? [] : [$database['key']];

        $meta = array_filter([...$meta, 'trigger' => $trigger, 'no_cache' => $noCache ?: null], fn ($value) => $value !== null);
        $record = $this->queue($machine, $user, 'deploy', $job, $job['service'], self::DEPLOY_TIMEOUT_SECS, meta: $meta, hold: $hold, trigger: $trigger);
        event(new DeployQueued($machine, $record, (array) ($job['domains'] ?? [])));

        return $record;
    }

    /**
     * Send a job that was held in the panel (a push deploy waiting for the
     * deploy before it) to its machine now.
     */
    public function release(DaemonJob $record): void
    {
        if (! $record->held || $record->state !== 'queued' || $record->command === null) {
            return;
        }
        $record->forceFill(['held' => false, 'phase' => null, 'log' => [...($record->log ?? []), 'The deploy before it finished: starting now.']])->save();

        if (($reason = self::needsPlan($record->machine, $record->kind)) !== null) {
            $record->forceFill(['state' => 'refused', 'error' => ['phase' => 'queue', 'message' => $reason], 'finished_at' => now()])->save();

            return;
        }

        // How many copies is decided now, not when it was held.
        $command = $record->command;
        if ($record->kind === 'deploy' && is_array($command['job'] ?? null)) {
            $command['job'] = AppScaling::forJob($record->machine, $command['job']);
            $record->forceFill(['command' => $command])->save();
        }

        try {
            self::recordSecretRead($record->machine, $record, $this->send($record->machine, $record, $command, how: ['held' => true]), ['held' => true]);
        } catch (RuntimeException) {
            // send() has marked it refused, with why.
        }
    }

    /**
     * @param  array<string, mixed>  $job
     * @param  array{kind: string, job: array<string, mixed>, service: string|null}|null  $then
     * @param  array<string, mixed>  $meta  what the activity log keeps instead of the job itself
     * @param  array<string, string>  $secretEnv  settings added to the job's env as it's sent, never stored (a one-off key)
     *
     * @throws RuntimeException
     */
    public function queue(Machine $machine, User $user, string $kind, array $job, ?string $service, int $timeoutSecs = 300, ?array $then = null, array $meta = [], bool $hold = false, ?string $trigger = null, bool $audit = true, array $secretEnv = []): DaemonJob
    {
        if (($reason = self::needsPlan($machine, $kind, $job)) !== null) {
            throw new RuntimeException($reason);
        }
        // Copies of another machine's app change only with that app.
        if ($trigger !== AppNodes::TRIGGER && (($reason = AppNodes::copyRefusal($machine, $kind, $job, $service)) !== null
            || ($then !== null && ($reason = AppNodes::copyRefusal($machine, $then['kind'], $then['job'], $then['service'])) !== null))) {
            throw new RuntimeException($reason);
        }
        if ($hold && $secretEnv !== []) {
            throw new RuntimeException('A job with secrets is sent straight away, never held.');
        }
        if (($reason = self::fieldRefusal($machine, $kind, $job)) !== null
            || ($then !== null && ($reason = self::fieldRefusal($machine, $then['kind'], $then['job'])) !== null)) {
            throw new RuntimeException($reason);
        }
        // Every deploy is checked here, whatever queued it: a tool, a workflow step, a retry.
        if ($kind === 'deploy') {
            self::keepResourceName($machine, $job, $service);
            HostControl::guard($job, $service);
        }
        if ($then !== null && $then['kind'] === 'deploy') {
            HostControl::guard($then['job'], $then['service']);
        }

        $session = AuditContext::viewAsSession($user);
        $command = [
            'actor' => self::actor($user, $session),
            'confirmed' => true,
            'timeout_secs' => $timeoutSecs,
            'job' => $job,
        ];

        $record = DaemonJob::query()->create([
            'id' => (string) Str::uuid(),
            'machine_id' => $machine->id,
            'user_id' => $user->id,
            'impersonation_session_id' => $session,
            'kind' => $kind,
            'command' => $command,
            'service' => $service,
            'state' => 'queued',
            'phase' => $hold ? 'waiting' : null,
            'log' => $hold ? ['Waiting for the deploy before it to finish.'] : [],
            'mcp_call_id' => self::callId(),
            'then' => $then,
            'trigger' => $trigger,
            'held' => $hold,
        ]);

        $read = $hold ? null : $this->send($machine, $record, $command, $secretEnv);
        // A scheduled command is recorded once, when it's saved, not every run.
        if ($audit) {
            $this->recordActivity($machine, $user, $kind, $job, $service, $meta);
        }
        // After the deploy's own line, so newest first the hand-off reads above "deployed".
        self::recordSecretRead($machine, $record, $read, []);

        return $record;
    }

    public function followUp(DaemonJob $job): ?DaemonJob
    {
        $then = $job->then;
        if ($then === null || $job->state !== 'succeeded') {
            return null;
        }
        $job->forceFill(['then' => null])->saveQuietly();

        $user = $job->user;
        if ($user === null) {
            return null;
        }

        $from = $job->mcp_call_id === null ? [] : ['via' => 'mcp', 'call' => $job->mcp_call_id];

        try {
            return AuditContext::within($from, fn () => $this->queue($job->machine, $user, $then['kind'], $then['job'], $then['service']));
        } catch (RuntimeException $e) {
            report($e);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $job
     * @param  array<string, mixed>  $meta
     */
    private function recordActivity(Machine $machine, User $user, string $kind, array $job, ?string $service, array $meta = []): void
    {
        $action = match ($kind) {
            'deploy', 'release' => 'service.deploy',
            'rollback' => 'service.rollback',
            'service_action' => in_array($job['action'] ?? null, ['start', 'stop', 'restart', 'reload'], true) ? 'service.'.$job['action'] : null,
            'service_exec', 'agent_run' => 'console.command',
            // A query is audited by what it asked; a listing of tables isn't.
            'database_query' => $meta === [] ? null : 'console.command',
            'adopt' => 'service.adopt',
            'service_remove' => 'service.remove',
            'service_repair' => 'service.repair',
            'service_clone' => 'service.clone',
            'image_update' => 'service.image_update',
            'file_write' => 'file.write',
            'file_delete' => 'file.delete',
            default => null,
        };
        if ($action === null) {
            if (in_array($kind, self::READS, true) && ! ($job['apply'] ?? false)) {
                AuditContext::nothingChanged();
            }
            if (in_array($kind, ['file_list', 'file_read'], true) && ($session = AuditContext::viewAsSession($user)) !== null) {
                ImpersonationView::query()->create([
                    'impersonation_session_id' => $session,
                    'route' => 'workspace.machines.files',
                    'parameters' => ['machine' => (string) $machine->id, 'path' => mb_substr((string) ($job['path'] ?? ''), 0, 500)],
                ]);
            }

            return;
        }

        if (str_starts_with($kind, 'file_')) {
            $bytes = isset($job['content_b64']) ? strlen((string) base64_decode((string) $job['content_b64'])) : null;
            Activity::record($machine->workspace_id, $action, (string) ($job['path'] ?? ''), $machine, $user, array_filter(['bytes' => $bytes], fn ($v) => $v !== null));

            return;
        }

        $name = $service;
        $found = null;
        foreach ($machine->inventory['services'] ?? [] as $candidate) {
            if (is_array($candidate) && ($candidate['key'] ?? null) === $service && is_string($candidate['name'] ?? null)) {
                $name = $candidate['name'];
                $found = $candidate;
                break;
            }
        }

        if ($kind === 'deploy' && preg_match('#/api/deploy-sources/(\w+)\.git$#', (string) ($job['repo'] ?? ''), $m) === 1
            && is_string($file = DeploySource::query()->where('token', $m[1])->value('filename'))) {
            $meta['upload'] = $file;
        }
        if ($kind === 'service_clone') {
            $meta += array_filter(['as' => $job['name'] ?? null, 'data' => (bool) ($job['copy_data'] ?? false)], fn ($v) => $v !== null);
        }
        if ($kind === 'rollback') {
            $meta['commit'] = substr((string) ($job['release'] ?? ''), 0, 7);
            $meta['data'] = ($job['restore'] ?? []) !== [];
        }
        if ($kind === 'release') {
            $meta['commit'] = substr((string) ($job['commit'] ?? ''), 0, 7);
        }
        if ($kind === 'image_update' && is_string($found['details']['image'] ?? null)) {
            $meta['image'] = $found['details']['image'];
        }
        if ($kind === 'service_exec' || $kind === 'agent_run') {
            $meta['command'] = mb_substr((string) ($job['command'] ?? ''), 0, 500);
        }
        if ($kind === 'agent_run') {
            $meta['isolated'] = true;
            $meta['allowed'] = array_values(array_filter((array) ($job['allow_hosts'] ?? []), 'is_string'));
        }
        if ($kind === 'service_remove' && ($job['delete_data'] ?? false)) {
            $meta['deleted_data'] = true;
        }
        if ($kind === 'service_remove' && $found !== null && ($found['origin'] ?? null) !== 'created') {
            $meta['adopted'] = true;
        }

        Activity::record($machine->workspace_id, $action, $name, $machine, $user, $meta);
    }

    /** @return array{kind: string, name: string, id: string} */
    /** @return array<string, string> */
    private static function actor(User $user, ?int $viewAs): array
    {
        $from = AuditContext::via();
        $workflow = ($from['via'] ?? null) === 'workflow';

        return array_filter([
            'kind' => 'user',
            'name' => $viewAs === null ? $user->email : AuditContext::SUPPORT,
            'id' => (string) $user->id,
            'via' => self::text($from['via'] ?? null),
            'client' => self::text($workflow ? ($from['workflow'] ?? null) : ($from['client'] ?? null)),
            'tool' => self::text($from['tool'] ?? null),
            'call' => self::text($workflow && isset($from['run']) ? 'run-'.$from['run'] : ($from['call'] ?? null)),
        ], fn (?string $value) => $value !== null && $value !== '');
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) ? mb_substr((string) $value, 0, 120) : null;
    }

    private static function callId(): ?string
    {
        $from = AuditContext::via();

        return in_array($from['via'] ?? null, ['mcp', 'api'], true) && is_string($from['call'] ?? null) ? $from['call'] : null;
    }

    /**
     * Stops waiting on a queued or running job: it's marked cancelled here,
     * and a job the machine has is cancelled there too (every daemon takes
     * cancel_job). If the machine finishes it anyway, that's still recorded.
     */
    public function stopWaiting(DaemonJob $job): void
    {
        $held = $job->held;
        $sent = false;
        if (! $held && $job->machine->uid !== null) {
            try {
                $this->gateway->control($job->machine, ['type' => 'cancel_job', 'job_id' => $job->id]);
                $sent = true;
            } catch (RuntimeException) {
                // Offline, or no gateway: the panel stops waiting all the same.
            }
        }
        $job->forceFill([
            'state' => 'cancelled',
            'held' => false,
            'error' => $held
                ? ['phase' => 'panel', 'message' => 'Cancelled before it was sent to the machine.']
                : ['phase' => 'panel', 'message' => $sent ? DaemonJob::STOPPED : DaemonJob::STOPPED_WAITING, 'stopped' => true],
            'finished_at' => now(),
        ])->save();
        if (! $held && in_array($job->kind, DaemonJob::LONG_KINDS, true) && is_string($job->service)) {
            app(DeployOnPush::class)->release($job->machine, $job->service);
        }
    }

    public function retry(DaemonJob $job, User $user): DaemonJob
    {
        $command = $job->command ?? throw new RuntimeException('This deploy can’t be retried.');
        if (($reason = self::needsPlan($job->machine, $job->kind, (array) ($command['job'] ?? []))) !== null
            || ($reason = AppNodes::copyRefusal($job->machine, $job->kind, (array) ($command['job'] ?? []), $job->service)) !== null) {
            throw new RuntimeException($reason);
        }
        // Sending a stack that controls its machine again can bring back one that was removed, with empty data.
        if ($job->kind === 'deploy') {
            self::keepResourceName($job->machine, (array) ($command['job'] ?? []), $job->service);
            HostControl::guard((array) ($command['job'] ?? []), $job->service);
        }
        $session = AuditContext::viewAsSession($user);
        $command['actor'] = self::actor($user, $session);
        // An old deploy's copies are what the app should run now.
        if ($job->kind === 'deploy' && is_array($command['job'] ?? null)) {
            $command['job'] = AppScaling::forJob($job->machine, $command['job']);
        }
        // What started the deploy before it still did: a push, a hook, a copy kept in step. Not a move's mark
        // (Imports::trigger()): tidying takes a deploy with it for the move's own, and takes a failed one off with its data.
        $trigger = str_starts_with((string) $job->trigger, 'import:') ? null : $job->trigger;

        $record = DaemonJob::query()->create([
            'id' => (string) Str::uuid(),
            'machine_id' => $job->machine_id,
            'user_id' => $user->id,
            'impersonation_session_id' => $session,
            'kind' => $job->kind,
            'command' => $command,
            'service' => $job->service,
            'state' => 'queued',
            'log' => [],
            'mcp_call_id' => self::callId(),
            'trigger' => $trigger,
        ]);

        $read = $this->send($job->machine, $record, $command, how: ['retry' => true]);
        $this->recordActivity($job->machine, $user, $job->kind, $command['job'] ?? [], $job->service, array_filter(['retry' => true, 'trigger' => $trigger]));
        self::recordSecretRead($job->machine, $record, $read, ['retry' => true]);

        return $record;
    }

    /**
     * A project's database or cache keeps its name: its port is offered to
     * the project's network, so an app can't be deployed in its place.
     *
     * @param  array<array-key, mixed>  $job
     *
     * @throws RuntimeException
     */
    private static function keepResourceName(Machine $machine, array $job, ?string $service): void
    {
        $name = filled($service) ? (string) $service : (is_string($job['service'] ?? null) ? $job['service'] : '');
        if ($name === '' || ! AppDeploys::isApp($job)) {
            return;
        }
        if (ProjectNode::query()->where('machine_id', $machine->id)->where('name', $name)->where('kind', '!=', 'app')->exists()) {
            throw new RuntimeException("{$name} is the name of a project’s database or service on {$machine->name}. Choose another name for this app.");
        }
    }

    private const array MAPS = ['files', 'env'];

    /**
     * @param  array<string, mixed>  $command
     * @return array<string, mixed>
     */
    private static function withMaps(array $command): array
    {
        foreach (self::MAPS as $field) {
            if (isset($command['job'][$field]) && is_array($command['job'][$field])) {
                $command['job'][$field] = (object) $command['job'][$field];
            }
        }

        return $command;
    }

    // Added as the job is sent, never stored: the database must never hold the token.
    /**
     * @param  array<string, mixed>  $command
     * @return array<string, mixed>
     */
    private function withRepoToken(Machine $machine, array $command): array
    {
        // A serverless build's checkout is cloned by the daemon with the token; the build never sees it.
        if (($command['job']['type'] ?? null) === 'serverless_build' && is_string($command['job']['checkout']['repo'] ?? null)) {
            $token = self::tokenFor($machine, $command['job']['checkout']['repo']);
            if ($token !== null) {
                $command['job']['checkout']['token'] = $token;
            }

            return $command;
        }
        $repo = $command['job']['repo'] ?? null;
        if (! in_array($command['job']['type'] ?? null, ['deploy', 'repo_inspect'], true) || ! is_string($repo)) {
            return $command;
        }
        if (! preg_match('#^https://github\.com/([A-Za-z0-9-]+)/([A-Za-z0-9._-]+?)(?:\.git)?/?$#', $repo, $m)) {
            // Only ever for an address on the account's own GitLab, so the token can't be sent anywhere else.
            $gitlab = app(GitLabRepositories::class)->find($machine->workspace, $repo);
            if ($gitlab !== null && self::canFetchPrivate($machine)) {
                $command['job']['repo_token'] = $gitlab[0]->credential('token');
            }

            return $command;
        }

        $token = app(GitHubApp::class)->tokenFor($machine->workspace, $m[1], $m[2]);
        if ($token === null) {
            return $command;
        }
        if (! self::canFetchPrivate($machine)) {
            throw new RuntimeException("{$machine->name}’s daemon is too old to deploy private repositories. Update it with “sudo serverosd update”, then deploy again.");
        }
        $command['job']['repo_token'] = $token;

        return $command;
    }

    /** A token for a private repository on the workspace's GitHub App or GitLab, if it has one. */
    private static function tokenFor(Machine $machine, string $repo): ?string
    {
        if (preg_match('#^https://github\.com/([A-Za-z0-9-]+)/([A-Za-z0-9._-]+?)(?:\.git)?/?$#', $repo, $m) === 1) {
            return app(GitHubApp::class)->tokenFor($machine->workspace, $m[1], $m[2]);
        }
        $gitlab = app(GitLabRepositories::class)->find($machine->workspace, $repo);

        return $gitlab === null ? null : $gitlab[0]->credential('token');
    }

    // Added as the job is sent, never stored, like the repository token: the
    // workspace's registry logins, for a deploy that pulls private images.
    /**
     * @param  array<string, mixed>  $command
     * @return array<string, mixed>
     */
    private function withRegistryLogins(Machine $machine, array $command): array
    {
        if (! in_array($command['job']['type'] ?? null, ['deploy', 'image_update'], true) || ! self::canUseRegistryLogins($machine)) {
            return $command;
        }
        $logins = $machine->workspace->containerRegistries()->orderBy('host')->get()
            ->map(fn (ContainerRegistry $registry) => ['host' => $registry->host, 'username' => $registry->username, 'password' => $registry->password])
            ->values()
            ->all();
        if ($logins !== []) {
            $command['job']['registries'] = $logins;
        }

        return $command;
    }

    /**
     * A deploy's settings that point at a secret in OpenBao (bao://…) leave
     * its env and go as `secrets`: one single-use token per secret, asked
     * for as the job is sent and never stored. The machine unwraps them, so
     * the values never pass through here.
     *
     * Also says what was asked for, for the activity log once the job is
     * on its way (null when nothing was).
     *
     * @param  array<string, mixed>  $command
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}
     *
     * @throws RuntimeException
     */
    private function withSecrets(Machine $machine, array $command): array
    {
        // With no OpenBao connected, bao:// is only text: nothing to fetch, so a plain value that starts with it isn't refused.
        if (($command['job']['type'] ?? null) !== 'deploy' || ! SecretReferences::usedBy($machine->workspace)) {
            return [$command, null];
        }
        $command['job'] = SecretReferences::outOfBuild((array) $command['job']);
        $env = (array) ($command['job']['env'] ?? []);
        if (SecretReferences::in($env) === []) {
            return [$command, null];
        }
        if (! self::canFetchSecrets($machine)) {
            throw new RuntimeException(self::whyNoSecrets($machine));
        }
        $fetched = (new SecretReferences)->forDeploy($machine->workspace, $env, self::checksSecretPaths($machine));
        $command['job']['env'] = $fetched['env'];
        $command['job']['secrets'] = $fetched['secrets'];

        return [$command, $fetched['read'] ?? null];
    }

    /**
     * Who was handed which secret, and when, once the gateway took the job
     * (or may have, without an answer: then `unconfirmed` says so):
     * OpenBao's own audit log has the other half, the machine unwrapping it.
     * Nothing when `$read` is null (no secrets, or the send was deferred and
     * records this itself once it goes).
     *
     * What started the deploy goes with it, since a push or a deploy hook
     * runs as the person who turned it on (or the workspace's owner).
     *
     * A held deploy is sent when something else lets it go (the deploy
     * before it finishing, or someone cancelling that deploy), so it's
     * recorded apart from the request that happened to do it: the source,
     * client, address and browser of a cancel don't belong to this entry.
     *
     * @param  array<string, mixed>|null  $read  as send() returns it, with `unconfirmed` when the gateway didn't answer
     * @param  array{retry?: true, held?: true}  $how
     */
    private static function recordSecretRead(Machine $machine, DaemonJob $record, ?array $read, array $how): void
    {
        if ($read === null) {
            return;
        }
        $meta = array_filter([...$read, ...$how, 'trigger' => $record->trigger, 'job' => $record->id], fn (mixed $value) => $value !== null && $value !== '');
        $write = fn () => $record->user === null
            ? Activity::system($machine->workspace_id, 'secret.read', $record->service, $machine, $meta)
            : Activity::record($machine->workspace_id, 'secret.read', $record->service, $machine, $record->user, $meta);
        isset($how['held']) ? AuditContext::detached($write) : $write();
        // A deploy that reported finished before its read was written was skipped by SecretRotation::deployed().
        try {
            SecretRotation::deployed($record->refresh());
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Whether the daemon fetches a deploy's secret settings from OpenBao
     * itself: it says so in its hello. One that doesn't would ignore
     * `secrets` and deploy without those settings.
     */
    public static function canFetchSecrets(Machine $machine): bool
    {
        return $machine->deploy_secrets;
    }

    /**
     * Whether the daemon asks OpenBao where each token was made before it
     * unwraps it, so it can be sent the path: it says so in its hello. One
     * that doesn't would ignore `path` and unwrap without asking.
     */
    public static function checksSecretPaths(Machine $machine): bool
    {
        return $machine->deploy_secrets_path === true;
    }

    /**
     * Why a machine isn't sent secrets. The gateway passes the daemon's
     * hello on, and one older than deploy_secrets drops it, so a missing
     * deploy_secrets can be either side. With the first daemon release that
     * says it set (daemon.deploy_secrets_since), a daemon at or past it
     * points at the gateway. Otherwise the panel can't tell, and says both.
     */
    private static function whyNoSecrets(Machine $machine): string
    {
        $since = config('daemon.deploy_secrets_since');
        if (! is_string($since) || $since === '' || ! self::versionKnown($machine)) {
            return __('This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao. Update whichever is older, then deploy again.');
        }

        return self::atLeast($machine, $since)
            ? __('This machine’s daemon can fetch secrets from OpenBao, but the gateway between it and ServerOS is older and leaves that out. Update the gateway, then deploy again.')
            : __('This machine’s daemon can’t fetch secrets from OpenBao yet. Update it, then deploy again.');
    }

    public static function canFetchPrivate(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.repo_token_since'));
    }

    public static function canInspect(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.inspect_since'));
    }

    public static function canSkipLogs(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.log_skip_since'));
    }

    public static function canRunTunnel(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.tunnel_since'));
    }

    // From this version a stack runs from a folder that outlives the deploy, so a repository's ./paths keep working.
    public static function canBuildFromFolder(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.base_dir_since'));
    }

    public static function canResolveRef(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.resolve_ref_since'));
    }

    /** Whether the daemon runs copies for another machine's proxy, and serves copies elsewhere. */
    public static function canRunElsewhere(Machine $machine): bool
    {
        $since = config('daemon.multi_server_since');

        return is_string($since) && $since !== '' && self::atLeast($machine, $since);
    }

    /** Whether the daemon can serve a scaled app's domains on secondary or edge machines. */
    public static function canRunMultiEntry(Machine $machine): bool
    {
        $since = config('daemon.multi_entry_since');

        return is_string($since) && $since !== '' && self::atLeast($machine, $since);
    }

    /** Whether the daemon can scale a named service inside a Compose app. */
    public static function canScaleCompose(Machine $machine): bool
    {
        $since = config('daemon.compose_scaling_since');

        return is_string($since) && $since !== '' && self::atLeast($machine, $since);
    }

    /** Whether the daemon mounts a volume read-only (`read_only` on a deploy's volumes). */
    public static function canMountReadOnly(Machine $machine): bool
    {
        $since = config('daemon.read_only_volumes_since');

        return is_string($since) && $since !== '' && self::atLeast($machine, $since);
    }

    /** Whether the daemon runs copies of an app whose read-write volumes are on shared storage (`shared_storage`). */
    public static function canShareStorage(Machine $machine): bool
    {
        $since = config('daemon.shared_storage_since');

        return is_string($since) && $since !== '' && self::atLeast($machine, $since);
    }

    /** Whether the daemon takes part in a coordinated rollout, `retire` with `rollback` included. */
    public static function canCoordinateRollout(Machine $machine): bool
    {
        $since = config('daemon.coordinated_rollout_since');

        return is_string($since) && $since !== '' && self::atLeast($machine, $since);
    }

    /**
     * The gate, and both refusals, for each feature a job field carries: one
     * for while no daemon release has it (updating can't help), one for a
     * machine whose daemon is older than the release that does.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const array FIELD_FEATURES = [
        'read_only_volumes' => ['daemon.read_only_volumes_since', 'Read-only volumes aren’t available yet: no ServerOS daemon release has them.', ':machine’s daemon can’t mount a volume read-only yet. It updates itself, or run “sudo serverosd update” on the server.'],
        'shared_storage' => ['daemon.shared_storage_since', 'Copies on shared storage aren’t available yet: no ServerOS daemon release has them.', ':machine’s daemon can’t run copies on shared storage yet. It updates itself, or run “sudo serverosd update” on the server.'],
        'coordinated_rollout' => ['daemon.coordinated_rollout_since', 'Staging a release on every machine first isn’t available yet: no ServerOS daemon release has it.', ':machine’s daemon can’t take a staged release back yet. It updates itself, or run “sudo serverosd update” on the server.'],
        'multi_entry' => ['daemon.multi_entry_since', 'Serving an app from other machines isn’t available yet: no ServerOS daemon release has it.', ':machine’s daemon can’t serve another machine’s app yet. It updates itself, or run “sudo serverosd update” on the server.'],
    ];

    /**
     * Why this machine can't use a feature a job field carries
     * (FIELD_FEATURES), in the reader's language, or null when it can.
     */
    public static function featureRefusal(Machine $machine, string $feature): ?string
    {
        [$key, $unreleased, $outdated] = self::FIELD_FEATURES[$feature];
        $since = config($key);
        if (! is_string($since) || $since === '') {
            return (string) __($unreleased);
        }

        return self::atLeast($machine, $since) ? null : (string) __($outdated, ['machine' => $machine->name]);
    }

    /**
     * Why a job can't go to this machine because it carries a field its
     * daemon doesn't have yet, or null. A daemon ignores a field it doesn't
     * know, so the job would do something else than asked: a read-only
     * volume mounted writable, a retire that stops the live release.
     *
     * @param  array<string, mixed>  $job
     */
    public static function fieldRefusal(Machine $machine, string $kind, array $job): ?string
    {
        $volumes = is_array($job['volumes'] ?? null) ? $job['volumes'] : [];
        $feature = match (true) {
            $kind === 'deploy' && self::hasReadOnlyVolume($volumes) => 'read_only_volumes',
            in_array($kind, ['deploy', 'scale'], true) && ($job['shared_storage'] ?? false) === true => 'shared_storage',
            $kind === 'retire' && ($job['rollback'] ?? false) === true => 'coordinated_rollout',
            $kind === 'upstreams' && ($job['edge'] ?? false) === true => 'multi_entry',
            default => null,
        };

        return $feature === null ? null : self::featureRefusal($machine, $feature);
    }

    /** @param  array<mixed>  $volumes  a deploy's volumes */
    public static function hasReadOnlyVolume(array $volumes): bool
    {
        return collect($volumes)->contains(fn (mixed $v) => is_array($v) && ($v['read_only'] ?? false) === true);
    }

    /** Whether the daemon runs an app as several copies (the scale job). */
    public static function canScale(Machine $machine): bool
    {
        $since = config('daemon.scaling_since');

        return is_string($since) && $since !== '' && self::atLeast($machine, $since);
    }

    /** Whether any daemon release can keep a number of backups other than 7 (DAEMON_BACKUP_KEEP_SINCE is set). */
    public static function backupKeepReleased(): bool
    {
        $since = config('daemon.backup_keep_since');

        return is_string($since) && $since !== '';
    }

    /** Whether the daemon keeps as many backups of each service as the machine's backup_keep says, not always 7. */
    public static function canChooseBackupKeep(Machine $machine): bool
    {
        return self::backupKeepReleased() && self::atLeast($machine, (string) config('daemon.backup_keep_since'));
    }

    public static function canLimitResources(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.resource_limits_since'));
    }

    /**
     * Whether the daemon builds with Railpack, runs prebuilt images, and
     * reads build settings, volumes, release and post-deploy commands, the
     * shared network and health start periods, installs Docker, and reads
     * a repository on any git host (repo_inspect).
     */
    public static function canDeployBuild(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.deploy_build_since'));
    }

    public static function canUseRegistryLogins(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.registry_logins_since'));
    }

    public static function canComposeFromRepo(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.compose_repo_since'));
    }

    public static function canFollowPolicy(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.policy_since'));
    }

    public static function canMaskIps(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.log_ip_masking_since'));
    }

    public static function canRemoveSystemd(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.systemd_remove_since'));
    }

    public static function canProjectData(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.project_data_since'));
    }

    /** Whether the daemon builds serverless apps in a throwaway container (serverless_build). */
    public static function canBuildServerless(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.serverless_build_since'));
    }

    /** Whether the daemon runs each coding agent run in a fresh container of its own (agent_run). */
    public static function canRunIsolatedAgents(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.agent_run_since'));
    }

    public static function canExecEnv(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.exec_env_since'));
    }

    public static function canClone(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.clone_since'));
    }

    public static function canInstallVersions(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.package_versions_since'));
    }

    public static function canAddPackages(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.package_add_since'));
    }

    public static function canQueryHostDatabases(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.host_database_since'));
    }

    public function rescan(Machine $machine, User $user): ?DaemonJob
    {
        if ($this->unavailable($machine) !== null) {
            return null;
        }

        $running = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('kind', 'discover')
            ->whereIn('state', ['queued', 'running'])
            ->where('created_at', '>', now()->subMinutes(2))
            ->latest()
            ->first();

        try {
            return $running ?? $this->queue($machine, $user, 'discover', ['type' => 'discover'], null, 120);
        } catch (RuntimeException) {
            return null;
        }
    }

    public static function canChooseProxy(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.proxy_choice_since'));
    }

    /** Whether a deploy can leave routing to a proxy or tunnel already on the machine. */
    public static function canUseExternalProxy(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.external_proxy_since'));
    }

    public static function canChooseHttps(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.https_choice_since'));
    }

    public static function canSetSiteOptions(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.site_options_since'));
    }

    public static function canCollectTraffic(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.traffic_since'));
    }

    /** Whether the daemon counts the sites in the machine's own web server configs too. */
    public static function canCountExistingSites(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.existing_sites_traffic_since'));
    }

    /**
     * Whether the daemon counts every site the machine serves (Caddy,
     * Traefik, servers in containers), lists the ones that write no log,
     * and starts or stops a log for one on request.
     */
    public static function canCountAnySite(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.any_site_traffic_since'));
    }

    public static function canWildcard(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.wildcard_domains_since'));
    }

    public static function canScanDisk(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.disk_usage_since'));
    }

    /** Whether the daemon lists, cleans up and updates container images, and reads their packages. */
    public static function canManageImages(Machine $machine): bool
    {
        return self::atLeast($machine, (string) config('daemon.images_since'));
    }

    public static function inspectReleased(): bool
    {
        $latest = DaemonRelease::latest('stable', 'amd64')?->version;

        return $latest !== null && DaemonRelease::compare($latest, (string) config('daemon.inspect_since')) >= 0;
    }

    // A release's number says what it can do; a build made on the machine (-local) doesn't say how old its code is.
    private static function versionKnown(Machine $machine): bool
    {
        $version = ltrim((string) $machine->daemon_version, 'v');

        return ! str_ends_with($version, '-local') && preg_match('/^\d+\.\d+\.\d+/', $version) === 1;
    }

    private static function atLeast(Machine $machine, string $since): bool
    {
        $version = ltrim((string) $machine->daemon_version, 'v');
        if (str_ends_with($version, '-local')) {
            return true;
        }

        return preg_match('/^\d+\.\d+\.\d+/', $version) === 1
            && DaemonRelease::compare($version, $since) >= 0;
    }

    /**
     * @param  array<string, mixed>  $command
     * @param  array<string, string>  $secretEnv
     * @param  array{retry?: true, held?: true}  $how  sent again, or after waiting for the deploy before it: for the activity log
     * @return array<string, mixed>|null what the job was handed from OpenBao, for the caller to record (null when it was deferred, which records it), with `unconfirmed` when the gateway didn't answer
     */
    private function send(Machine $machine, DaemonJob $record, array $command, array $secretEnv = [], array $how = []): ?array
    {
        if (self::$deferred !== null) {
            self::$deferred[] = fn () => self::recordSecretRead($machine, $record, $this->send($machine, $record, $command, $secretEnv, $how), $how);

            return null;
        }
        if ($secretEnv !== []) {
            $command['job']['env'] = [...(array) ($command['job']['env'] ?? []), ...$secretEnv];
        }

        if (is_array($command['job'] ?? null)) {
            $command['job'] = SettingNames::strip($command['job']);
        }

        $read = null;
        $unconfirmed = false;
        try {
            // Asked of every deploy however it's sent (queued, retried, or released after waiting), so none gives a domain to an app whose database is copying.
            if (($refused = DokployData::refusal($machine, $record->kind, is_array($command['job'] ?? null) ? $command['job'] : [])) !== null) {
                throw new RuntimeException($refused);
            }
            $command = $this->withRegistryLogins($machine, $this->withRepoToken($machine, self::withMaps($command)));
            // OpenBao's one-time tokens last, right before the job goes: one minted for a deploy refused above would never be used.
            [$command, $read] = $this->withSecrets($machine, $command);
            // withMaps again, so settings that were all references still go as an empty map.
            $this->gateway->dispatch($machine, $record->id, self::withMaps($command));
        } catch (RuntimeException $e) {
            // A job that may have been sent: it may be on the machine, so it stays queued, its read is written (saying
            // so), and the machine's reports settle it; one that never reports is shown as stale and stops blocking deploys.
            $unconfirmed = $e instanceof DispatchUnconfirmed;
            // Otherwise only a job the machine never reported on is refused: one it reported on at all, even only as
            // accepted, reached it, though the gateway's answer was lost.
            $turnedDown = $unconfirmed ? 0 : DaemonJob::query()->whereKey($record->id)->where('state', 'queued')->whereNull('acknowledged_at')->update([
                'state' => 'refused',
                'error' => json_encode(['phase' => 'queue', 'message' => $e->getMessage()]),
                'finished_at' => now(),
            ]);
            $record->refresh();
            if ($turnedDown > 0) {
                throw $e;
            }
            if ($unconfirmed) {
                // Only if nothing wrote to the job since: a report saved meanwhile keeps its own log lines.
                DaemonJob::query()->whereKey($record->id)->where('updated_at', $record->getRawOriginal('updated_at'))->update(['log' => json_encode([...($record->log ?? []), $e->getMessage()])]);
            }
        }

        // Only a job the gateway took (or may have) was handed its tokens: the caller records it.
        return $read !== null && $unconfirmed ? [...$read, 'unconfirmed' => true] : $read;
    }
}
