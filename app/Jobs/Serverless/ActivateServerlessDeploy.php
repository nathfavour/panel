<?php

namespace App\Jobs\Serverless;

use App\Models\ServerlessDeployment;
use App\Support\Serverless\ServerlessDeploys;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Makes a built serverless deploy live at its provider. */
class ActivateServerlessDeploy implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    // Lambda can take a while to take new code, and a first deploy makes a distribution too.
    public int $timeout = 600;

    public function __construct(public int $deploymentId)
    {
        $this->afterCommit();
    }

    public function handle(ServerlessDeploys $deploys): void
    {
        $deployment = ServerlessDeployment::query()->find($this->deploymentId);
        if ($deployment !== null) {
            $deploys->activate($deployment);
        }
    }
}
