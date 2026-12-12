<?php

use App\Jobs\Serverless\RemoveServerlessApp;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Serverless\ServerlessDeploys;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

const SL_CF_TOKEN = 'cf-token-for-serverless-tests-1234567890';

const SL_CF_ACCOUNT = '0123456789abcdef0123456789abcdef';

const SL_COMMIT = 'c0ffee0c0ffee0c0ffee0c0ffee0c0ffee0c0ffe';

beforeEach(function () {
    config()->set('serverless.enabled', true);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Sleep::fake();
});

/** @return array{0: Workspace, 1: Machine, 2: Integration} */
function slWorkspace(string $provider = 'cloudflare'): array
{
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['name' => 'builder-1']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.61'])->save();
    $integration = Integration::query()->create([
        'workspace_id' => $workspace->id,
        'provider' => $provider,
        'label' => $provider === 'aws' ? 'AWS 123456789012' : 'Acme Cloudflare',
        'credentials' => $provider === 'aws'
            ? ['access_key_id' => 'AKIASERVERLESSTEST01', 'secret_access_key' => 'serverless-test-secret-key-000000000000', 'region' => 'eu-west-2']
            : ['token' => SL_CF_TOKEN],
        'fingerprint' => Str::random(32),
        'meta' => $provider === 'aws' ? ['account' => '123456789012', 'region' => 'eu-west-2'] : ['account' => 'Acme', 'account_id' => SL_CF_ACCOUNT],
        'status' => 'connected',
    ]);

    return [$workspace, $machine, $integration];
}

/** @param  array<string, mixed>  $overrides */
function slApp(Workspace $workspace, Machine $machine, Integration $integration, array $overrides = []): ServerlessApp
{
    return ServerlessApp::query()->create([
        'workspace_id' => $workspace->id,
        'name' => 'Shop',
        'slug' => 'shop',
        'framework' => 'nextjs',
        'provider' => $integration->provider,
        'integration_id' => $integration->id,
        'region' => $integration->provider === 'aws' ? 'eu-west-2' : null,
        'builder_machine_id' => $machine->id,
        'repo' => 'https://github.com/acme/shop',
        'branch' => 'main',
        'env' => [['key' => 'API_URL', 'value' => 'https://api.example.com'], ['key' => 'STRIPE_KEY', 'value' => 'sk_live_supersecret']],
        'created_by' => $workspace->owner_id,
        ...$overrides,
    ]);
}

/** @return list<array<string, mixed>> the jobs sent to machines through the gateway, as the machine gets them */
function slSent(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (HttpRequest $r) => str_starts_with($r->url(), 'http://127.0.0.1:8090/') && isset($r->data()['command']))
        ->map(fn (HttpRequest $r) => json_decode((string) json_encode($r->data()['command']), true))
        ->values()
        ->all();
}

test('the list and an app page show for anyone in the workspace, and 404 when serverless is off', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    $app = slApp($workspace, $machine, $integration);

    $this->actingAs($workspace->owner)->get($workspace->url().'/serverless')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('workspace/Serverless')
            ->where('apps.0.name', 'Shop')
            ->where('apps.0.kind', 'Next.js on Cloudflare Workers')
            ->where('accounts.0.provider', 'cloudflare')
            ->where('builders.0.refusal', null));

    $this->actingAs($workspace->owner)->get($workspace->url().'/serverless/'.$app->id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('workspace/ServerlessShow')
            ->where('app.env.1.key', 'STRIPE_KEY')
            ->where('app.repoName', 'acme/shop'));

    config()->set('serverless.enabled', false);
    $this->actingAs($workspace->owner)->get($workspace->url().'/serverless')->assertNotFound();
});

test('making an app checks the name is free at Cloudflare, then deploys it on the build machine without storing a secret', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    Http::fake([
        'api.cloudflare.com/client/v4/accounts/'.SL_CF_ACCOUNT.'/workers/scripts/my-shop/settings' => Http::response(['success' => false, 'errors' => [['code' => 10007, 'message' => 'workers.api.error.script_not_found']]], 404),
        '127.0.0.1:8090/*' => Http::response(['queued' => true], 202),
    ]);

    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless', [
        'name' => 'My Shop',
        'framework' => 'nextjs',
        'provider' => 'cloudflare',
        'integrationId' => $integration->id,
        'builderMachineId' => $machine->id,
        'repo' => 'https://github.com/acme/shop',
        'branch' => 'main',
        'nodeVersion' => '22',
        'env' => [['key' => 'STRIPE_KEY', 'value' => 'sk_live_supersecret']],
    ])->assertRedirect();

    $app = ServerlessApp::query()->sole();
    expect($app->slug)->toBe('my-shop')
        ->and($app->kindLabel())->toBe('Next.js on Cloudflare Workers');

    $deployment = $app->deployments()->sole();
    expect($deployment->state)->toBe(ServerlessDeployment::BUILDING)
        ->and($deployment->number)->toBe(1);

    $job = DaemonJob::query()->sole();
    expect($job->kind)->toBe('serverless_build')
        ->and($job->machine_id)->toBe($machine->id)
        ->and($job->command['job']['image'])->toBe('node:22-bookworm')
        ->and($job->command['job']['checkout'])->toBe(['repo' => 'https://github.com/acme/shop', 'branch' => 'main'])
        ->and($job->command['job'])->not->toHaveKey('env')
        ->and($job->command['job']['command'])->toContain("export CLOUDFLARE_ACCOUNT_ID='".SL_CF_ACCOUNT."'")
        ->and($job->command['job']['command'])->toContain("export SERVEROS_SCRIPT='my-shop'")
        ->and($job->command['job']['command'])->toContain('npx opennextjs-cloudflare build')
        ->and($job->command['job']['command'])->toContain('--var "STRIPE_KEY:$STRIPE_KEY"');

    // The token and the app's settings went to the machine, but were never stored.
    $stored = json_encode($job->command);
    expect($stored)->not->toContain(SL_CF_TOKEN)->not->toContain('sk_live_supersecret');
    $sent = slSent()[0];
    expect($sent['job']['env']['CLOUDFLARE_API_TOKEN'])->toBe(SL_CF_TOKEN)
        ->and($sent['job']['env']['STRIPE_KEY'])->toBe('sk_live_supersecret')
        ->and($sent['job']['type'])->toBe('serverless_build')
        // Only secrets go as settings, so the machine's log scrubbing leaves names like the Worker's alone.
        ->and(array_keys($sent['job']['env']))->toEqualCanonicalizing(['CLOUDFLARE_API_TOKEN', 'STRIPE_KEY']);

    expect(Activity::query()->where('action', 'serverless.created')->exists())->toBeTrue()
        ->and(Activity::query()->where('action', 'serverless.deploy')->exists())->toBeTrue();
});

test('a name a Worker already has in the account is turned down, so nothing is replaced', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    Http::fake([
        'api.cloudflare.com/client/v4/accounts/*/workers/scripts/shop/settings' => Http::response(['success' => true, 'result' => []]),
    ]);

    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless', [
        'name' => 'Shop', 'framework' => 'static', 'provider' => 'cloudflare', 'integrationId' => $integration->id,
        'builderMachineId' => $machine->id, 'repo' => 'https://github.com/acme/shop', 'branch' => 'main', 'nodeVersion' => '22',
    ])->assertSessionHasErrors(['name' => 'This Cloudflare account already has a Worker called shop. Pick another name, so it isn’t replaced.']);

    expect(ServerlessApp::query()->count())->toBe(0);
});

test('a machine whose daemon is too old, or an account of another workspace, can’t be picked', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    $machine->forceFill(['daemon_version' => '0.1.1-pre.40'])->save();
    [, , $otherAccount] = slWorkspace();

    $payload = ['name' => 'Shop', 'framework' => 'static', 'provider' => 'cloudflare', 'builderMachineId' => $machine->id,
        'repo' => 'https://github.com/acme/shop', 'branch' => 'main', 'nodeVersion' => '22'];
    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless', [...$payload, 'integrationId' => $integration->id])
        ->assertSessionHasErrors(['builderMachineId']);
    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless', [...$payload, 'integrationId' => $otherAccount->id])
        ->assertSessionHasErrors(['integrationId']);
});

test('someone who can only view can’t make, deploy or remove apps', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    $app = slApp($workspace, $machine, $integration);
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->post($workspace->url().'/serverless/'.$app->id.'/deploys')->assertForbidden();
    $this->actingAs($viewer)->delete($workspace->url().'/serverless/'.$app->id)->assertForbidden();
    $this->actingAs($viewer)->get($workspace->url().'/serverless/'.$app->id)->assertOk()
        ->assertInertia(fn ($page) => $page->where('canManage', false)->where('app.env.1.value', null));
});

test('an app of another workspace is not found', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    $app = slApp($workspace, $machine, $integration);
    [$other] = slWorkspace();

    $this->actingAs($other->owner)->get($other->url().'/serverless/'.$app->id)->assertNotFound();
});

test('a build that finishes puts its Worker version live, and one that fails says why', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $app = slApp($workspace, $machine, $integration);
    $deploys = app(ServerlessDeploys::class);

    $first = $deploys->deploy($app, $workspace->owner);
    $job = DaemonJob::query()->findOrFail($first->refresh()->daemon_job_id);
    $job->forceFill(['state' => 'succeeded', 'result' => ['exit_code' => 0, 'commit' => SL_COMMIT, 'output' => [
        'provider' => 'cloudflare', 'version_id' => 'ver-1111', 'url' => 'https://shop.acme.workers.dev',
    ]]])->save();
    $deploys->jobFinished($job);

    $first->refresh();
    expect($first->state)->toBe(ServerlessDeployment::SUCCEEDED)
        ->and($first->version)->toBe('ver-1111')
        ->and($first->commit)->toBe(SL_COMMIT)
        ->and($app->refresh()->live_deployment_id)->toBe($first->id)
        ->and($app->state)->toBe(ServerlessApp::LIVE)
        ->and($app->url)->toBe('https://shop.acme.workers.dev');

    $second = $deploys->deploy($app, $workspace->owner);
    $failed = DaemonJob::query()->findOrFail($second->refresh()->daemon_job_id);
    $failed->forceFill(['state' => 'failed', 'error' => ['phase' => 'build', 'message' => 'The build exited with code 1.']])->save();
    $deploys->jobFinished($failed);

    expect($second->refresh()->state)->toBe(ServerlessDeployment::FAILED)
        ->and($second->error)->toBe('The build exited with code 1.')
        // The first deploy stays live, and the app with it.
        ->and($app->refresh()->live_deployment_id)->toBe($first->id)
        ->and($app->state)->toBe(ServerlessApp::LIVE);
});

test('a build that hands back nothing fails the deploy instead of putting nothing live', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $app = slApp($workspace, $machine, $integration);
    $deploys = app(ServerlessDeploys::class);
    $deployment = $deploys->deploy($app, $workspace->owner);
    $job = DaemonJob::query()->findOrFail($deployment->refresh()->daemon_job_id);
    $job->forceFill(['state' => 'succeeded', 'result' => ['exit_code' => 0, 'commit' => SL_COMMIT, 'output' => null]])->save();

    $deploys->jobFinished($job);

    expect($deployment->refresh()->state)->toBe(ServerlessDeployment::FAILED)
        ->and($deployment->error)->toContain('result.json')
        ->and($app->refresh()->state)->toBe(ServerlessApp::FAILED);
});

test('an offline build machine fails the deploy with what to do', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    $machine->forceFill(['last_seen_at' => now()->subHour()])->save();
    $app = slApp($workspace, $machine, $integration);

    $deployment = app(ServerlessDeploys::class)->deploy($app, $workspace->owner);

    expect($deployment->refresh()->state)->toBe(ServerlessDeployment::FAILED)
        ->and($deployment->error)->toContain('builder-1 is offline')
        ->and(DaemonJob::query()->count())->toBe(0);
});

test('rolling back on Cloudflare points the Worker at the earlier version, as a deploy of its own', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    $app = slApp($workspace, $machine, $integration, ['resources' => ['script' => 'shop', 'account_id' => SL_CF_ACCOUNT]]);
    $old = $app->deployments()->create(['number' => 1, 'state' => 'succeeded', 'trigger' => 'manual', 'commit' => SL_COMMIT, 'version' => 'ver-old']);
    $new = $app->deployments()->create(['number' => 2, 'state' => 'succeeded', 'trigger' => 'manual', 'version' => 'ver-new']);
    $app->forceFill(['live_deployment_id' => $new->id, 'state' => 'live'])->save();
    Http::fake(['api.cloudflare.com/client/v4/accounts/'.SL_CF_ACCOUNT.'/workers/scripts/shop/deployments' => Http::response(['success' => true, 'result' => ['id' => 'dep-3']])]);

    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless/'.$app->id.'/deploys/'.$old->id.'/rollback')
        ->assertSessionHasNoErrors();

    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST'
        && str_ends_with($r->url(), '/workers/scripts/shop/deployments')
        && $r['versions'] === [['version_id' => 'ver-old', 'percentage' => 100]]
        && $r->header('Authorization')[0] === 'Bearer '.SL_CF_TOKEN);
    $back = $app->deployments()->where('number', 3)->sole();
    expect($back->trigger)->toBe('rollback')
        ->and($back->rollback_of)->toBe($old->id)
        ->and($back->version)->toBe('ver-old')
        ->and($app->refresh()->live_deployment_id)->toBe($back->id)
        ->and(Activity::query()->where('action', 'serverless.rollback')->exists())->toBeTrue();

    // The live one can't be "rolled back" to.
    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless/'.$app->id.'/deploys/'.$back->id.'/rollback')
        ->assertSessionHasErrors('rollback');
});

test('a push to the branch deploys every app that deploys pushes of that repository', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $on = slApp($workspace, $machine, $integration);
    $off = slApp($workspace, $machine, $integration, ['slug' => 'docs', 'name' => 'Docs', 'deploy_on_push' => false]);
    $other = slApp($workspace, $machine, $integration, ['slug' => 'blog', 'name' => 'Blog', 'repo' => 'https://github.com/acme/blog']);

    $outcome = app(ServerlessDeploys::class)->onPush([$workspace->id], 'Acme/Shop', 'main', SL_COMMIT, 'Fix the cart');

    expect($outcome)->toBe(['started' => 1, 'skipped' => 0])
        ->and($on->deployments()->sole()->only(['trigger', 'commit', 'message']))->toBe(['trigger' => 'push', 'commit' => SL_COMMIT, 'message' => 'Fix the cart'])
        ->and($off->deployments()->count())->toBe(0)
        ->and($other->deployments()->count())->toBe(0)
        ->and(DaemonJob::query()->sole()->command['job']['commit'])->toBe(SL_COMMIT);

    // The same commit again while it's building isn't a second deploy.
    app(ServerlessDeploys::class)->onPush([$workspace->id], 'acme/shop', 'main', SL_COMMIT);
    expect($on->deployments()->count())->toBe(1);
});

test('removing an app deletes its Worker at Cloudflare, then the app', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    $app = slApp($workspace, $machine, $integration, ['resources' => ['script' => 'shop', 'account_id' => SL_CF_ACCOUNT]]);
    Http::fake(['api.cloudflare.com/client/v4/accounts/'.SL_CF_ACCOUNT.'/workers/scripts/shop*' => Http::response(['success' => true, 'result' => null])]);

    $this->actingAs($workspace->owner)->delete($workspace->url().'/serverless/'.$app->id)->assertRedirect();

    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/workers/scripts/shop?force=true'));
    expect(ServerlessApp::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'serverless.removed')->exists())->toBeTrue();
});

test('removing an app can leave what it made at the provider alone', function () {
    Queue::fake();
    [$workspace, $machine, $integration] = slWorkspace();
    $app = slApp($workspace, $machine, $integration);

    $this->actingAs($workspace->owner)->delete($workspace->url().'/serverless/'.$app->id, ['atProvider' => false])->assertRedirect();

    Queue::assertPushed(RemoveServerlessApp::class, fn (RemoveServerlessApp $job) => $job->appId === $app->id && $job->atProvider === false);
    expect($app->refresh()->state)->toBe(ServerlessApp::REMOVING);
});

test('settings change the next deploy, and where it runs stays as it is', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    $app = slApp($workspace, $machine, $integration);

    $this->actingAs($workspace->owner)->put($workspace->url().'/serverless/'.$app->id, [
        'name' => 'Shop', 'framework' => 'static', 'provider' => 'aws', 'integrationId' => $integration->id, 'builderMachineId' => $machine->id,
        'repo' => 'https://github.com/acme/shop', 'branch' => 'release', 'nodeVersion' => '24', 'buildCommand' => 'pnpm build:web',
        'env' => [['key' => 'API_URL', 'value' => 'https://api2.example.com']],
    ])->assertSessionHasNoErrors();

    $app->refresh();
    expect($app->framework)->toBe('nextjs')
        ->and($app->provider)->toBe('cloudflare')
        ->and($app->branch)->toBe('release')
        ->and($app->node_version)->toBe('24')
        ->and($app->build_command)->toBe('pnpm build:web')
        ->and($app->settings())->toBe(['API_URL' => 'https://api2.example.com']);
});

test('settings ServerOS sets for the build can’t be overridden', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    $app = slApp($workspace, $machine, $integration);

    $this->actingAs($workspace->owner)->put($workspace->url().'/serverless/'.$app->id, [
        'name' => 'Shop', 'integrationId' => $integration->id, 'builderMachineId' => $machine->id,
        'repo' => 'https://github.com/acme/shop', 'branch' => 'main', 'nodeVersion' => '22',
        'env' => [['key' => 'CLOUDFLARE_API_TOKEN', 'value' => 'mine']],
    ])->assertSessionHasErrors('env.0.key');
});

test('a failed build still says which commit it built, from its log', function () {
    [$workspace, $machine, $integration] = slWorkspace();
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $app = slApp($workspace, $machine, $integration);
    $deploys = app(ServerlessDeploys::class);
    $deployment = $deploys->deploy($app, $workspace->owner);
    $job = DaemonJob::query()->findOrFail($deployment->refresh()->daemon_job_id);
    $job->forceFill(['state' => 'failed', 'log' => ['Cloning https://github.com/acme/shop', 'Checked out '.SL_COMMIT, 'npm ERR! missing script: build'],
        'error' => ['phase' => 'build', 'message' => 'The build exited with code 1.']])->save();

    $deploys->jobFinished($job);

    expect($deployment->refresh()->commit)->toBe(SL_COMMIT)
        ->and($deployment->state)->toBe(ServerlessDeployment::FAILED)
        ->and($job->refresh()->command['timeout_secs'])->toBe((int) config('serverless.build_timeout') + 1500);
});
