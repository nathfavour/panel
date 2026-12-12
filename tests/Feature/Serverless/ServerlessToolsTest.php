<?php

use App\Mcp\Scopes;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\ServerlessApp;
use App\Models\Workspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function () {
    config()->set('serverless.enabled', true);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Sleep::fake();
});

/** @return array{0: Workspace, 1: ServerlessApp} */
function sltApp(): array
{
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'builder-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.61'])->save();
    $integration = Integration::query()->create([
        'workspace_id' => $workspace->id, 'provider' => 'cloudflare', 'label' => 'CF', 'credentials' => ['token' => 'cf-token-1234567890abcdefghij'],
        'fingerprint' => Str::random(32), 'meta' => ['account_id' => 'acc1'], 'status' => 'connected',
    ]);
    $app = ServerlessApp::query()->create([
        'workspace_id' => $workspace->id, 'name' => 'Marketing site', 'slug' => 'marketing-site', 'framework' => 'static', 'provider' => 'cloudflare',
        'integration_id' => $integration->id, 'builder_machine_id' => $machine->id, 'repo' => 'https://github.com/acme/site', 'branch' => 'main',
        'env' => [['key' => 'PUBLIC_API', 'value' => 'https://api.example.com']], 'resources' => ['script' => 'marketing-site', 'account_id' => 'acc1'],
        'created_by' => $workspace->owner_id,
    ]);

    return [$workspace, $app];
}

test('AI apps list serverless apps and read one, with settings by name only', function () {
    [$workspace, $app] = sltApp();
    $app->deployments()->create(['number' => 1, 'state' => 'succeeded', 'trigger' => 'manual', 'version' => 'v1']);
    $key = mcpKey($workspace);

    $list = mcpCall($workspace, $key, 'list_serverless_apps');
    expect($list['error'])->toBeFalse()
        ->and($list['data']['apps'][0]['slug'])->toBe('marketing-site')
        ->and($list['data']['apps'][0]['kind'])->toBe('Static site on Cloudflare')
        ->and($list['data']['apps'][0]['lastDeploy']['number'])->toBe(1);

    $one = mcpCall($workspace, $key, 'get_serverless_app', ['app' => 'Marketing site']);
    expect($one['data']['app']['settings'])->toBe(['PUBLIC_API'])
        ->and($one['text'])->not->toContain('https://api.example.com')
        ->and($one['data']['deploys'][0]['version'])->toBe('v1')
        ->and($one['data']['app']['madeAtProvider'])->toBe(['Worker' => 'marketing-site']);
});

test('AI apps deploy a serverless app, and roll it back only once the person has confirmed', function () {
    [$workspace, $app] = sltApp();
    Http::fake([
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
        'api.cloudflare.com/client/v4/accounts/acc1/workers/scripts/marketing-site/deployments' => Http::response(['success' => true, 'result' => []]),
    ]);
    $key = mcpKey($workspace);

    $deploy = mcpCall($workspace, $key, 'deploy_serverless_app', ['app' => 'marketing-site']);
    expect($deploy['error'])->toBeFalse()
        ->and($deploy['data']['deploy']['number'])->toBe(1)
        ->and($deploy['data']['deploy']['state'])->toBe('building')
        ->and(DaemonJob::query()->sole()->kind)->toBe('serverless_build')
        ->and(Activity::query()->where('action', 'serverless.deploy')->value('meta'))->toMatchArray(['app' => 'marketing-site', 'deploy' => 1]);

    $old = $app->deployments()->create(['number' => 7, 'state' => 'succeeded', 'trigger' => 'manual', 'version' => 'ver-old']);
    $refused = mcpCall($workspace, $key, 'rollback_serverless_app', ['app' => 'marketing-site', 'deploy' => 7]);
    expect($refused['error'])->toBeTrue()->and($refused['text'])->toContain('pass confirm set to “marketing-site”');
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/deployments'));

    $back = mcpCall($workspace, $key, 'rollback_serverless_app', ['app' => 'marketing-site', 'deploy' => 7, 'confirm' => 'marketing-site']);
    expect($back['error'])->toBeFalse()
        ->and($back['data']['deploy']['rollbackOf'])->toBe(7)
        ->and($app->refresh()->liveDeployment->version)->toBe('ver-old');
});

test('the REST API reaches the same tools', function () {
    [$workspace, $app] = sltApp();
    [, $key] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);

    $this->withHeader('Authorization', "Bearer {$key}")->getJson('/api/v1/serverless-apps/'.$app->id)
        ->assertOk()
        ->assertJsonPath('data.app.slug', 'marketing-site');
});
