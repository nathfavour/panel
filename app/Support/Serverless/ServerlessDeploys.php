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
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * A serverless app's deploys, from a click, an API call or a push to its
 * branch: the build goes to the app's build machine as a serverless_build
 * job; when it finishes, the target makes its version live. Rollbacks skip
 * the machine and go straight to the provider.
 *
 * Everything that changes the app at its provider (making a version live,
 * rolling back, removing it) holds the app's lock, so two of them never
 * interleave: one deploy can't publish code another uploaded. A build that
 * finishes after a newer deploy already went live keeps its version, to
 * roll back to, but doesn't replace the newer one.
 */
final class ServerlessDeploys
{
    /** How long a step at the provider may hold the app's lock. */
    private const int LOCK_SECONDS = 900;

    /** A deploy queued this long without reaching the machine never will. */
    private const int QUEUED_MINUTES = 15;

    /** A deploy still making itself live after this long was lost with its worker. */
    private const int ACTIVATING_MINUTES = 30;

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
        $this->expireStale($app);
        $running = $app->running();
        if ($running !== null && $commit !== null && $running->commit === $commit) {
            return $running;
        }

        $deployment = $this->numbered($app, fn (int $number) => [
            'number' => $number,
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
            // The deploy is linked to its job before the job goes out, so even a report that
            // comes back straight away finds the deploy it belongs to.
            $record = DaemonJobQueue::afterCommit(function () use ($machine, $app, $deployment, $job, $plan) {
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
                $deployment->forceFill([
                    'state' => ServerlessDeployment::BUILDING,
                    'daemon_job_id' => $record->id,
                    'machine_id' => $machine->id,
                    'started_at' => now(),
                ])->save();
                $deployment->note(__('Building on :machine.', ['machine' => $machine->name]));

                return $record;
            });
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException) {
                report($e);
            }
            $this->failed($deployment->refresh(), $e->getMessage());

            return;
        }

        if ($record->refresh()->state === 'refused') {
            $this->failed($deployment->refresh(), (string) ($record->error['message'] ?? __('The machine turned the build down.')));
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
        try {
            $this->locked($deployment->serverless_app_id, self::LOCK_SECONDS, function () use ($deployment) {
                $deployment->refresh();
                if ($deployment->state !== ServerlessDeployment::ACTIVATING) {
                    return;
                }
                $app = $deployment->app->refresh();
                $live = $app->liveDeployment;
                // A newer deploy (or a rollback, which is a deploy of its own) went live first: it stays.
                $makeLive = $live === null || $live->number < $deployment->number;
                $app->target()->activate($app, $deployment, $deployment->output ?? [], $makeLive);
                if (! $makeLive) {
                    $deployment->note(__('Deploy #:number went live while this one built, so it stays live. This version can be put back from the list.', ['number' => $live->number]));
                    $deployment->forceFill(['state' => ServerlessDeployment::SUCCEEDED, 'error' => null, 'finished_at' => now()])->save();

                    return;
                }
                $this->wentLive($app, $deployment);
                Activity::record($app->workspace, 'serverless.live', $app->name, null, $deployment->user, [
                    'app' => $app->slug, 'deploy' => $deployment->number, 'version' => $deployment->version,
                ]);
            });
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException && ! $e instanceof LockTimeoutException) {
                report($e);
            }
            $this->failed($deployment->refresh(), $e instanceof LockTimeoutException ? __('Another change to this app at its provider didn’t finish in time. Deploy again.') : $e->getMessage());
        }
    }

    /** Puts an earlier deploy back, as a deploy of its own. */
    public function rollback(ServerlessApp $app, ServerlessDeployment $to, User $user): ServerlessDeployment
    {
        if ($to->serverless_app_id !== $app->id || $to->state !== ServerlessDeployment::SUCCEEDED || $to->version === null) {
            throw new RuntimeException(__('Only a deploy that went live can be put back.'));
        }

        try {
            return $this->locked($app->id, 60, function () use ($app, $to, $user) {
                $app->refresh();
                if ($app->live_deployment_id === $to->id) {
                    throw new RuntimeException(__('Deploy #:number is live already.', ['number' => $to->number]));
                }
                $back = $this->numbered($app, fn (int $number) => [
                    'number' => $number,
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
            });
        } catch (LockTimeoutException) {
            throw new RuntimeException(__('A deploy of this app is going live right now. Try again in a minute.'));
        }
    }

    /**
     * Takes away what the app made at its provider, holding the app's lock
     * so no deploy goes live halfway through. False when it has to be asked
     * again later. It waits only briefly for the lock: the removal job tries
     * again later rather than outlast its own timeout.
     *
     * @throws LockTimeoutException
     */
    public function destroy(ServerlessApp $app): bool
    {
        return $this->locked($app->id, 30, fn () => $app->target()->destroy($app->refresh()));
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
     * Settles deploys that will never move on by themselves: a build whose
     * machine stopped reporting, one whose last report was missed, one that
     * never reached a machine, and one whose worker died making it live.
     */
    public function expireStale(ServerlessApp $app): void
    {
        foreach ($app->deployments()->whereIn('state', ServerlessDeployment::RUNNING)->with('job')->get() as $deployment) {
            $job = $deployment->job;
            if ($deployment->state === ServerlessDeployment::BUILDING && $job !== null && ! $job->isActive()) {
                $this->jobFinished($job);
            } elseif ($deployment->state === ServerlessDeployment::BUILDING && $job !== null && $job->isStale()) {
                $this->queue->stopWaiting($job);
                $this->failed($deployment, __('The build machine stopped reporting on this build. Check it’s online, then deploy again.'));
            } elseif ($deployment->state === ServerlessDeployment::QUEUED && $deployment->created_at?->lt(now()->subMinutes(self::QUEUED_MINUTES))) {
                $this->failed($deployment, __('This deploy never reached the build machine. Deploy again.'));
            } elseif ($deployment->state === ServerlessDeployment::ACTIVATING && $deployment->updated_at?->lt(now()->subMinutes(self::ACTIVATING_MINUTES))) {
                $this->failed($deployment, __('Making this deploy live didn’t finish. Deploy again.'));
            }
        }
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

    /**
     * Runs `$work` holding the app's lock, waiting up to `$wait` seconds for it.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws LockTimeoutException
     */
    private function locked(int $appId, int $wait, callable $work): mixed
    {
        return Cache::lock('serverless:app:'.$appId, self::LOCK_SECONDS)->block($wait, $work);
    }

    /**
     * Records a deploy with the app's next number, the app's row locked so
     * two deploys never take the same one.
     *
     * @param  callable(int): array<string, mixed>  $attributes
     */
    private function numbered(ServerlessApp $app, callable $attributes): ServerlessDeployment
    {
        return DB::transaction(function () use ($app, $attributes) {
            ServerlessApp::query()->whereKey($app->id)->lockForUpdate()->first();
            $number = (int) ServerlessDeployment::query()->where('serverless_app_id', $app->id)->max('number') + 1;

            return $app->deployments()->create($attributes($number));
        });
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
