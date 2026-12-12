<?php

namespace App\Support\Serverless;

use App\Jobs\Serverless\ActivateServerlessDeploy;
use App\Jobs\Serverless\StartServerlessBuild;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;
use App\Models\User;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\DeployOnPush;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * A serverless app's deploys, from a click, an API call or a push to its
 * branch: the build goes to the app's build machine as a serverless_build
 * job; when it finishes, the target makes its version live. Rollbacks skip
 * the machine and go straight to the provider.
 */
final class ServerlessDeploys
{
    public function __construct(private readonly DaemonJobQueue $queue) {}

    /**
     * Records a deploy and starts it. A deploy of the same commit that's
     * still running is returned instead of starting another.
     */
    public function deploy(ServerlessApp $app, ?User $user, string $trigger = ServerlessDeployment::MANUAL, ?string $commit = null, ?string $message = null): ServerlessDeployment
    {
        if ($app->state === ServerlessApp::REMOVING) {
            throw new RuntimeException(__('This app is being removed.'));
        }
        $running = $app->running();
        if ($running !== null && $commit !== null && $running->commit === $commit) {
            return $running;
        }

        $deployment = DB::transaction(function () use ($app, $user, $trigger, $commit, $message) {
            $deployment = $app->deployments()->create([
                'number' => $app->nextNumber(),
                'state' => ServerlessDeployment::QUEUED,
                'trigger' => $trigger,
                'branch' => $app->branch,
                'commit' => $commit,
                'message' => $message === null ? null : mb_substr($message, 0, 200),
                'machine_id' => $app->builder_machine_id,
                'user_id' => $user?->id,
            ]);
            $deployment->note(match ($trigger) {
                ServerlessDeployment::PUSH => __('Started by a push to :branch.', ['branch' => $app->branch]),
                default => $user === null ? __('Started.') : __('Started by :name.', ['name' => $user->name]),
            });

            return $deployment;
        });

        Activity::record($app->workspace, 'serverless.deploy', $app->name, $app->builder, $user, [
            'app' => $app->slug, 'deploy' => $deployment->number, 'trigger' => $trigger,
            ...($commit === null ? [] : ['commit' => substr($commit, 0, 7)]),
        ]);
        StartServerlessBuild::dispatch($deployment->id);

        return $deployment;
    }

    /** Sends a queued deploy's build to its machine. Run by StartServerlessBuild. */
    public function start(ServerlessDeployment $deployment): void
    {
        if ($deployment->state !== ServerlessDeployment::QUEUED) {
            return;
        }
        $app = $deployment->app;
        try {
            $machine = $this->builder($app);
            $plan = $app->target()->prepare($app, $deployment);
            foreach ($plan->notes as $note) {
                $deployment->note($note);
            }
            $job = [
                'type' => 'serverless_build',
                'run' => 'sl'.$app->id.'-'.$deployment->number,
                'image' => self::image($app),
                // Plain settings are exported in the script; secrets are added as the job is sent.
                'command' => BuildScript::for($app, $deployment, $plan),
                'checkout' => ['repo' => $app->repo, 'branch' => $app->branch],
                ...($deployment->commit === null ? [] : ['commit' => $deployment->commit]),
                ...($app->base_dir === null || $app->base_dir === '' ? [] : ['base_dir' => $app->base_dir]),
                'timeout_secs' => (int) config('serverless.build_timeout'),
                'cache' => 'serverless-'.$app->id,
            ];
            $record = $this->queue->queue(
                $machine,
                $this->actor($app, $deployment),
                'serverless_build',
                $job,
                null,
                // The clone and the image pull come on top of the build's own time.
                timeoutSecs: (int) config('serverless.build_timeout') + 1500,
                meta: ['app' => $app->slug, 'deploy' => $deployment->number],
                audit: false,
                // The app's settings and the target's tokens go with the job and are never stored.
                secretEnv: [...$app->settings(), ...$plan->secrets],
            );
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException) {
                report($e);
            }
            $this->failed($deployment, $e->getMessage());

            return;
        }

        $deployment->forceFill([
            'state' => $record->state === 'refused' ? ServerlessDeployment::FAILED : ServerlessDeployment::BUILDING,
            'daemon_job_id' => $record->id,
            'machine_id' => $machine->id,
            'started_at' => now(),
        ])->save();
        $deployment->note(__('Building on :machine.', ['machine' => $machine->name]));
        if ($record->state === 'refused') {
            $this->failed($deployment, (string) ($record->error['message'] ?? __('The machine turned the build down.')));
        }
    }

    /** A build job reported its end: the deploy moves on to the provider, or fails. */
    public function jobFinished(DaemonJob $job): void
    {
        if ($job->kind !== 'serverless_build' || $job->isActive()) {
            return;
        }
        $deployment = ServerlessDeployment::query()->where('daemon_job_id', $job->id)->first();
        if ($deployment === null || $deployment->state !== ServerlessDeployment::BUILDING) {
            return;
        }
        $result = is_array($job->result) ? $job->result : [];
        $commit = is_string($result['commit'] ?? null) && preg_match('/^[0-9a-f]{40}$/', $result['commit']) === 1 ? $result['commit'] : (self::checkedOut($job) ?? $deployment->commit);
        if ($job->state !== 'succeeded') {
            $deployment->forceFill(['commit' => $commit])->save();
            $error = is_array($job->error) ? (string) ($job->error['message'] ?? '') : '';
            $this->failed($deployment, $job->state === 'cancelled' ? __('The build was cancelled.') : ($error !== '' ? $error : __('The build failed. Its log says why.')), $job->state === 'cancelled');

            return;
        }
        $output = is_array($result['output'] ?? null) ? $result['output'] : null;
        if ($output === null) {
            $this->failed($deployment, __('The build finished without handing back what it made (result.json), so there’s nothing to put live.'));

            return;
        }
        $deployment->forceFill(['state' => ServerlessDeployment::ACTIVATING, 'commit' => $commit, 'output' => $output])->save();
        ActivateServerlessDeploy::dispatch($deployment->id);
    }

    /** Makes a built deploy live. Run by ActivateServerlessDeploy. */
    public function activate(ServerlessDeployment $deployment): void
    {
        if ($deployment->state !== ServerlessDeployment::ACTIVATING) {
            return;
        }
        $app = $deployment->app;
        try {
            $app->target()->activate($app, $deployment, $deployment->output ?? []);
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException) {
                report($e);
            }
            $this->failed($deployment, $e->getMessage());

            return;
        }
        $this->wentLive($app, $deployment);
        Activity::record($app->workspace, 'serverless.live', $app->name, null, $deployment->user, [
            'app' => $app->slug, 'deploy' => $deployment->number, 'version' => $deployment->version,
        ]);
    }

    /** Puts an earlier deploy back, as a deploy of its own. */
    public function rollback(ServerlessApp $app, ServerlessDeployment $to, User $user): ServerlessDeployment
    {
        if ($to->serverless_app_id !== $app->id || $to->state !== ServerlessDeployment::SUCCEEDED || $to->version === null) {
            throw new RuntimeException(__('Only a deploy that went live can be put back.'));
        }
        if ($app->live_deployment_id === $to->id) {
            throw new RuntimeException(__('Deploy #:number is live already.', ['number' => $to->number]));
        }
        $back = $app->deployments()->create([
            'number' => $app->nextNumber(),
            'state' => ServerlessDeployment::ACTIVATING,
            'trigger' => ServerlessDeployment::ROLLBACK,
            'branch' => $to->branch,
            'commit' => $to->commit,
            'message' => $to->message,
            'version' => $to->version,
            'output' => $to->output,
            'rollback_of' => $to->id,
            'user_id' => $user->id,
            'started_at' => now(),
        ]);
        try {
            $app->target()->rollback($app, $to);
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException) {
                report($e);
            }
            $back->fail($e->getMessage());

            throw new RuntimeException($e->getMessage(), previous: $e);
        }
        $back->note(__('Put deploy #:number back (version :version).', ['number' => $to->number, 'version' => $to->version]));
        $this->wentLive($app, $back);
        Activity::record($app->workspace, 'serverless.rollback', $app->name, null, $user, [
            'app' => $app->slug, 'deploy' => $to->number, 'version' => $to->version,
        ]);

        return $back;
    }

    /** Stops a deploy that hasn't gone live. */
    public function cancel(ServerlessDeployment $deployment): void
    {
        if ($deployment->finished()) {
            return;
        }
        $job = $deployment->job;
        if ($job !== null && $job->isActive()) {
            $this->queue->stopWaiting($job);
        }
        $this->failed($deployment, __('Cancelled.'), cancelled: true);
    }

    /**
     * Starts a deploy of every app in these workspaces that deploys pushes
     * to this branch of this repository.
     *
     * @param  list<int>  $workspaces
     * @return array{started: int, skipped: int}
     */
    public function onPush(array $workspaces, string $repo, string $branch, string $commit, string $message = ''): array
    {
        if (! config('serverless.enabled') || $workspaces === []) {
            return ['started' => 0, 'skipped' => 0];
        }
        $started = 0;
        $skipped = 0;
        $apps = ServerlessApp::query()->with('workspace')->whereIn('workspace_id', $workspaces)
            ->where('deploy_on_push', true)->where('branch', $branch)->where('state', '!=', ServerlessApp::REMOVING)->get();
        foreach ($apps as $app) {
            if (DeployOnPush::repoName($app->repo) !== strtolower($repo)) {
                continue;
            }
            try {
                $this->deploy($app, null, ServerlessDeployment::PUSH, $commit, $message);
                $started++;
            } catch (RuntimeException) {
                $skipped++;
            }
        }

        return ['started' => $started, 'skipped' => $skipped];
    }

    /** Why a machine can't build serverless apps, or null when it can. */
    public function builderRefusal(Machine $machine): ?string
    {
        if (! DaemonJobQueue::canBuildServerless($machine)) {
            return __(':machine runs a daemon too old to build serverless apps. Update it with “sudo serverosd update”.', ['machine' => $machine->name]);
        }

        return $this->queue->unavailable($machine, 'serverless_build');
    }

    /** The commit a build checked out, from its log: a failed job hands back no result. */
    private static function checkedOut(DaemonJob $job): ?string
    {
        foreach ($job->log ?? [] as $line) {
            if (preg_match('/Checked out ([0-9a-f]{40})/', (string) $line, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }

    public static function image(ServerlessApp $app): string
    {
        $images = (array) config('serverless.images');

        return (string) ($images[$app->node_version] ?? $images['22'] ?? 'node:22-bookworm');
    }

    private function builder(ServerlessApp $app): Machine
    {
        $machine = $app->builder;
        if ($machine === null || $machine->workspace_id !== $app->workspace_id) {
            throw new RuntimeException(__('This app has no machine to build on. Pick one in its settings.'));
        }
        if (($reason = $this->builderRefusal($machine)) !== null) {
            throw new RuntimeException($reason);
        }

        return $machine;
    }

    /** Who a build runs as: whoever started it, or whoever made the app (a push has no one). */
    private function actor(ServerlessApp $app, ServerlessDeployment $deployment): User
    {
        $user = $deployment->user ?? ($app->created_by === null ? null : User::query()->find($app->created_by)) ?? $app->workspace->owner;
        if (! $user instanceof User) {
            throw new RuntimeException(__('No one in the workspace can start this build.'));
        }

        return $user;
    }

    private function wentLive(ServerlessApp $app, ServerlessDeployment $deployment): void
    {
        $deployment->forceFill(['state' => ServerlessDeployment::SUCCEEDED, 'error' => null, 'finished_at' => now()])->save();
        $app->forceFill(['live_deployment_id' => $deployment->id, 'state' => ServerlessApp::LIVE, 'error' => null])->save();
    }

    private function failed(ServerlessDeployment $deployment, string $error, bool $cancelled = false): void
    {
        $deployment->fail($error);
        if ($cancelled) {
            $deployment->forceFill(['state' => ServerlessDeployment::CANCELLED])->save();
        }
        $app = $deployment->app;
        if ($app->live_deployment_id === null && $app->state !== ServerlessApp::REMOVING) {
            $app->forceFill(['state' => ServerlessApp::FAILED, 'error' => mb_substr($error, 0, 1000)])->save();
        }
    }
}
