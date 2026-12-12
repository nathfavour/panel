<?php

namespace App\Mcp\Tools\Serverless;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Serverless\ServerlessDeploys;
use RuntimeException;

final class RollbackServerlessApp extends Tool
{
    public function __construct(private readonly ServerlessDeploys $deploys) {}

    public function name(): string
    {
        return 'rollback_serverless_app';
    }

    public function enabled(): bool
    {
        return (bool) config('serverless.enabled');
    }

    public function title(): string
    {
        return 'Roll back a serverless app';
    }

    public function description(): string
    {
        return 'Puts an earlier deploy of a serverless app live again, without building: Cloudflare points the Worker at that version, Lambda moves its live alias, and a static site on AWS has CloudFront serve that deploy’s folder. Recorded as a deploy of its own. Changes what visitors see straight away, so get the person’s go-ahead first and pass confirm set to the app’s slug. get_serverless_app lists the deploys that can be rolled back to.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'app' => ServerlessAppRef::schema(),
            'deploy' => Schema::integer('The number of the deploy to put back, from get_serverless_app.', 1),
            'confirm' => Schema::confirm('the app’s slug'),
        ], ['app', 'deploy', 'confirm']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, ['app' => ['required', 'string', 'max:100'], 'deploy' => ['required', 'integer', 'min:1'], 'confirm' => ['nullable', 'string', 'max:200']]);
        $app = ServerlessAppRef::find($context, $data['app']);
        $to = $app->deployments()->where('number', (int) $data['deploy'])->first()
            ?? throw new ToolError("{$app->name} has no deploy #{$data['deploy']}. get_serverless_app lists them.");
        if (($data['confirm'] ?? null) !== $app->slug) {
            throw new ToolError("This puts deploy #{$to->number} of {$app->name} live again. Ask the person first, then pass confirm set to “{$app->slug}” exactly.");
        }
        try {
            $back = $context->within(fn () => $this->deploys->rollback($app, $to, $context->user));
        } catch (RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }

        return ['deploy' => ServerlessAppRef::deployment($back, $app->refresh()), 'note' => "Deploy #{$to->number} of {$app->name} is live again, as #{$back->number}."];
    }
}
