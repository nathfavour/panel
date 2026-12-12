<?php

namespace App\Jobs\Serverless;

use App\Models\ServerlessDeployment;
use App\Support\Serverless\ServerlessDeploys;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Gets the provider ready for a serverless deploy and sends its build to the machine. */
class StartServerlessBuild implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $deploymentId)
    {
        $this->afterCommit();
    }

    public function handle(ServerlessDeploys $deploys): void
    {
        $deployment = ServerlessDeployment::query()->find($this->deploymentId);
        if ($deployment !== null) {
            $deploys->start($deployment);
        }
    }
}
