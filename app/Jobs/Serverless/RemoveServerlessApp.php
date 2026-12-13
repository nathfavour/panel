<?php

namespace App\Jobs\Serverless;

use App\Models\Activity;
use App\Models\ServerlessApp;
use App\Support\Serverless\ServerlessDeploys;
use App\Support\Serverless\ServerlessFailed;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Takes away what ServerOS made for a serverless app at its provider, then
 * the app itself. CloudFront has to finish turning a distribution off
 * before it can be deleted, so this asks again every few minutes until
 * it's gone (for up to a few hours), and says why if it can't.
 */
class RemoveServerlessApp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    // Emptying a big bucket takes a while; waiting for the app's lock never takes more than 30 seconds.
    public int $timeout = 600;

    private const int MAX_ROUNDS = 60;

    public function __construct(public int $appId, public bool $atProvider = true, public int $round = 1) {}

    public function handle(): void
    {
        $app = ServerlessApp::query()->find($this->appId);
        if ($app === null) {
            return;
        }
        if ($this->atProvider) {
            try {
                if (! app(ServerlessDeploys::class)->destroy($app)) {
                    if ($this->round >= self::MAX_ROUNDS) {
                        $app->forceFill(['error' => __('CloudFront still hasn’t let go of the distribution. Delete it in the AWS console, then remove the app again.')])->save();

                        return;
                    }
                    self::dispatch($this->appId, true, $this->round + 1)->delay(now()->addMinutes(3));

                    return;
                }
            } catch (ServerlessFailed $e) {
                $app->forceFill(['error' => $e->getMessage()])->save();

                return;
            } catch (LockTimeoutException) {
                self::dispatch($this->appId, true, $this->round + 1)->delay(now()->addMinutes(3));

                return;
            }
        }
        Activity::system($app->workspace_id, 'serverless.removed', $app->name, null, ['app' => $app->slug]);
        $app->delete();
    }
}
