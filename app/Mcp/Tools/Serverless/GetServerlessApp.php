<?php

namespace App\Mcp\Tools\Serverless;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Models\ServerlessDeployment;
use App\Models\ServerlessDomain;
use App\Support\Serverless\ServerlessDeploys;
use App\Support\Serverless\ServerlessProps;

final class GetServerlessApp extends Tool
{
    public function name(): string
    {
        return 'get_serverless_app';
    }

    public function enabled(): bool
    {
        return (bool) config('serverless.enabled');
    }

    public function title(): string
    {
        return 'Get a serverless app';
    }

    public function description(): string
    {
        return 'One serverless app: what list_serverless_apps says, plus its build settings, its last 20 deploys (number, state: queued, building, activating, succeeded, failed or cancelled; trigger: manual, push or rollback; commit, message, the provider’s version, error, whether it’s live and whether it can be rolled back to), its custom domains with their state and the DNS records still to add, and what ServerOS made at the provider (Worker, Lambda function, S3 bucket, CloudFront distribution). Settings are listed by name only.';
    }

    public function inputSchema(): array
    {
        return Schema::object(['app' => ServerlessAppRef::schema()], ['app']);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['app' => ['required', 'string', 'max:100']]);
        $app = ServerlessAppRef::find($context, $data['app']);
        app(ServerlessDeploys::class)->expireStale($app);
        $props = ServerlessProps::app($app, false);

        return [
            'app' => [
                ...ServerlessAppRef::row($app),
                'error' => $props['error'],
                'build' => ['folder' => $props['baseDir'], 'installCommand' => $props['installCommand'], 'buildCommand' => $props['buildCommand'],
                    'outputFolder' => $props['outputDir'], 'nodeVersion' => $props['nodeVersion'], 'singlePageApp' => $props['spa'], 'deployOnPush' => $props['deployOnPush']],
                'buildMachine' => $props['builder'],
                'settings' => array_map(fn (array $row) => $row['key'], $props['env']),
                'madeAtProvider' => $props['resources'],
            ],
            'deploys' => $app->deployments()->with('user:id,name')->latest('id')->limit(20)->get()
                ->map(fn (ServerlessDeployment $d) => ServerlessAppRef::deployment($d, $app))->values()->all(),
            'domains' => $app->domains()->orderBy('id')->get()->map(fn (ServerlessDomain $d) => ServerlessProps::domain($d))->values()->all(),
            'page' => $context->url('/serverless/'.$app->id),
        ];
    }
}
