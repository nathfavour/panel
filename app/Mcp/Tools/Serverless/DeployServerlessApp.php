<?php

namespace App\Mcp\Tools\Serverless;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\ServerlessDeployment;
use App\Support\Serverless\ServerlessDeploys;
use RuntimeException;

final class DeployServerlessApp extends Tool
{
    public function __construct(private readonly ServerlessDeploys $deploys) {}

    public function name(): string
    {
        return 'deploy_serverless_app';
    }

    public function enabled(): bool
    {
        return (bool) config('serverless.enabled');
    }

    public function title(): string
    {
        return 'Deploy a serverless app';
    }

    public function description(): string
    {
        return 'Deploys a serverless app: its build machine builds the branch’s newest commit (or the commit given) in a throwaway container and uploads it, then ServerOS makes it live at Cloudflare or AWS. It goes live on its own when the build works, so say what you’ll deploy and get the person’s go-ahead first. Returns the deploy straight away; follow it with get_serverless_app (a build takes a few minutes). A deploy of the same commit that’s still running is returned instead of starting another.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'app' => ServerlessAppRef::schema(),
            'commit' => Schema::string('A commit to deploy (7 to 40 hex characters). Default: the newest on the app’s branch.', maxLength: 40),
        ], ['app']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['app' => ['required', 'string', 'max:100'], 'commit' => ['nullable', 'string', 'regex:/^[0-9a-f]{7,40}$/']]);
        $app = ServerlessAppRef::find($context, $data['app']);
        try {
            $deployment = $context->within(fn () => $this->deploys->deploy($app, $context->user, ServerlessDeployment::MANUAL, $data['commit'] ?? null));
        } catch (RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }

        return ['deploy' => ServerlessAppRef::deployment($deployment->refresh(), $app->refresh()), 'note' => "Deploy #{$deployment->number} of {$app->name} started. get_serverless_app follows it."];
    }
}
