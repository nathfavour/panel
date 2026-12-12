<?php

namespace App\Mcp\Tools\Serverless;

use App\Mcp\McpContext;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;

final class ListServerlessApps extends Tool
{
    public function name(): string
    {
        return 'list_serverless_apps';
    }

    public function enabled(): bool
    {
        return (bool) config('serverless.enabled');
    }

    public function title(): string
    {
        return 'List serverless apps';
    }

    public function description(): string
    {
        return 'Lists the workspace’s serverless apps: Next.js apps and static sites built on one of its machines and deployed to Cloudflare Workers, AWS Lambda, or S3 and CloudFront. Each has its id, name, slug, kind (where it runs, in words), repository and branch, address, state (new = never deployed, live, failed, removing), the account it deploys to, the live deploy (number, commit, when) and the newest deploy (number, state, when).';
    }

    public function handle(McpContext $context, array $arguments): array
    {
        if (! config('serverless.enabled')) {
            throw new ToolError('Serverless apps aren’t turned on for this panel.');
        }
        $apps = $context->workspace->serverlessApps()->with(['liveDeployment', 'integration'])->orderBy('name')->get();
        $last = ServerlessDeployment::query()->whereIn('id', ServerlessDeployment::query()->whereIn('serverless_app_id', $apps->pluck('id'))
            ->selectRaw('max(id) as id')->groupBy('serverless_app_id')->pluck('id'))->get()->keyBy('serverless_app_id');

        return ['apps' => $apps->map(fn (ServerlessApp $app) => ServerlessAppRef::row($app, $last->get($app->id)))->values()->all()];
    }
}
