<?php

namespace App\Mcp\Tools\Serverless;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\ToolError;
use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;
use App\Support\Serverless\ServerlessProps;

/** Finding a serverless app by id, slug or name, and how tools show one. */
final class ServerlessAppRef
{
    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return Schema::string('The serverless app: its id, slug or name, as list_serverless_apps shows.', maxLength: 100);
    }

    public static function find(McpContext $context, mixed $reference): ServerlessApp
    {
        if (! config('serverless.enabled')) {
            throw new ToolError('Serverless apps aren’t turned on for this panel.');
        }
        $reference = trim((string) $reference);
        if ($reference === '') {
            throw new ToolError('Say which serverless app: its id, slug or name. list_serverless_apps shows them.');
        }
        $query = $context->workspace->serverlessApps();
        if (ctype_digit($reference) && ($app = (clone $query)->find((int) $reference)) !== null) {
            return $app;
        }
        $app = (clone $query)->where('slug', strtolower($reference))->first()
            ?? (clone $query)->whereRaw('lower(name) = ?', [mb_strtolower($reference)])->first();

        return $app ?? throw new ToolError("No serverless app “{$reference}” in {$context->workspace->name}. list_serverless_apps shows them.");
    }

    /** @return array<string, mixed> */
    public static function row(ServerlessApp $app, ?ServerlessDeployment $last = null): array
    {
        $row = ServerlessProps::row($app, $last);

        return [
            'id' => $row['id'], 'name' => $row['name'], 'slug' => $row['slug'], 'kind' => $row['kind'],
            'framework' => $row['framework'], 'provider' => $row['provider'], 'repo' => $row['repo'], 'branch' => $row['branch'],
            'url' => $row['url'], 'state' => $row['state'], 'account' => $row['account'], 'liveDeploy' => $row['live'], 'lastDeploy' => $row['last'],
        ];
    }

    /** @return array<string, mixed> */
    public static function deployment(ServerlessDeployment $deployment, ServerlessApp $app): array
    {
        $out = ServerlessProps::deployment($deployment, $app);
        unset($out['machine']);

        return $out;
    }
}
