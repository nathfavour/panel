<?php

/*
 * What a review of the first version found: races between deploys, a fast build's report
 * arriving before its deploy was linked, certificates left behind, names one workspace could
 * keep from another, account changes, stuck builds, detection and the feature switch.
 */

use App\Jobs\Serverless\CheckServerlessDomains;
use App\Jobs\Serverless\RemoveServerlessApp;
use App\Mcp\Scopes;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\McpToken;
use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Activity\ActivityLine;
use App\Support\Serverless\Aws\CloudFrontConfig;
use App\Support\Serverless\BuildPlan;
use App\Support\Serverless\BuildScript;
use App\Support\Serverless\ServerlessDeploys;
use App\Support\Serverless\Targets\AwsLambda;
use App\Support\Serverless\Targets\CloudflareWorkers;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const SLR_COMMIT = 'abcdefabcdefabcdefabcdefabcdefabcdefabcd';

beforeEach(function () {
    config()->set('serverless.enabled', true);
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Sleep::fake();
});

/** @return array{0: Workspace, 1: ServerlessApp, 2: Integration} */
function slrApp(string $provider, string $framework = 'nextjs', array $resources = [], ?Workspace $workspace = null): array
{
    $workspace ??= Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.61'])->save();
    $integration = Integration::query()->create([
        'workspace_id' => $workspace->id, 'provider' => $provider, 'label' => $provider.' '.Str::random(4), 'fingerprint' => Str::random(32), 'status' => 'connected',
        'credentials' => $provider === 'aws' ? ['access_key_id' => 'AKIAREVIEWTEST000001', 'secret_access_key' => 'review-secret-000000000000000000000000', 'region' => 'eu-west-2'] : ['token' => 'cf-review-token-000000000000000000'],
        'meta' => $provider === 'aws' ? ['account' => '111111111111', 'region' => 'eu-west-2'] : ['account_id' => 'acc-one'],
    ]);
    $app = ServerlessApp::query()->create([
        'workspace_id' => $workspace->id, 'name' => 'Shop', 'slug' => 'shop-'.Str::lower(Str::random(4)), 'framework' => $framework, 'provider' => $provider,
        'integration_id' => $integration->id, 'region' => $provider === 'aws' ? 'eu-west-2' : null, 'builder_machine_id' => $machine->id,
        'repo' => 'https://github.com/acme/shop', 'branch' => 'main', 'resources' => $resources ?: null, 'created_by' => $workspace->owner_id,
    ]);

    return [$workspace, $app, $integration];
}

function slrXml(string $body, int $status = 200, array $headers = []): PromiseInterface
{
    return Http::response($body, $status, ['Content-Type' => 'text/xml', ...$headers]);
}

test('a build that finishes while its job is still being sent still goes live', function () {
    [, $app] = slrApp('cloudflare', 'static', ['script' => 'x', 'account_id' => 'acc-one']);
    $app->forceFill(['slug' => 'x'])->save();
    // The machine answers before the gateway does: the report lands inside the dispatch.
    Http::fake(['127.0.0.1:8090/*' => function (HttpRequest $r) {
        $job = isset($r->data()['command']) ? DaemonJob::query()->find($r->data()['id'] ?? null) : null;
        if ($job === null) {
            return Http::response(['queued' => true], 202);
        }
        $job->forceFill(['state' => 'succeeded', 'result' => ['exit_code' => 0, 'commit' => SLR_COMMIT, 'output' => ['version_id' => 'ver-fast', 'url' => 'https://x.acme.workers.dev']]])->save();
        app(ServerlessDeploys::class)->jobFinished($job);

        return Http::response(['queued' => true], 202);
    }]);

    $deployment = app(ServerlessDeploys::class)->deploy($app, $app->workspace->owner);

    expect($deployment->refresh()->state)->toBe(ServerlessDeployment::SUCCEEDED, (string) $deployment->error)
        ->and($deployment->version)->toBe('ver-fast')
        ->and($app->refresh()->live_deployment_id)->toBe($deployment->id);
});

test('an older build that finishes after a newer deploy went live keeps its version but not the live spot', function () {
    [, $app] = slrApp('aws', 'nextjs', ['bucket' => 'b', 'region' => 'eu-west-2', 'function_name' => 'serveros-shop', 'function_url' => 'https://u.lambda-url.eu-west-2.on.aws/', 'distribution_id' => 'E1', 'distribution_domain' => 'd.cloudfront.net']);
    $newer = $app->deployments()->create(['number' => 5, 'state' => 'succeeded', 'trigger' => 'manual', 'version' => '5']);
    $app->forceFill(['live_deployment_id' => $newer->id])->save();
    $older = $app->deployments()->create(['number' => 4, 'state' => ServerlessDeployment::ACTIVATING, 'trigger' => 'push', 'output' => ['key' => 'releases/4/server.zip']]);
    Http::fake(function (HttpRequest $r) {
        return match (true) {
            str_ends_with($r->url(), '/configuration') && $r->method() === 'GET' => Http::response(['State' => 'Active', 'LastUpdateStatus' => 'Successful']),
            str_ends_with($r->url(), '/versions') => Http::response(['Version' => '6'], 201),
            default => Http::response([], 200),
        };
    });

    app(ServerlessDeploys::class)->activate($older);

    expect($older->refresh()->state)->toBe(ServerlessDeployment::SUCCEEDED)
        ->and($older->version)->toBe('6')
        ->and($app->refresh()->live_deployment_id)->toBe($newer->id);
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/aliases'));
});

test('on Cloudflare, an older build that finishes last puts the newer live version back', function () {
    [, $app] = slrApp('cloudflare', 'static', ['script' => 'shop', 'account_id' => 'acc-one']);
    $app->forceFill(['slug' => 'shop'])->save();
    $newer = $app->deployments()->create(['number' => 3, 'state' => 'succeeded', 'trigger' => 'manual', 'version' => 'ver-new']);
    $app->forceFill(['live_deployment_id' => $newer->id])->save();
    $older = $app->deployments()->create(['number' => 2, 'state' => ServerlessDeployment::ACTIVATING, 'trigger' => 'push', 'output' => ['version_id' => 'ver-old']]);
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => []])]);

    app(ServerlessDeploys::class)->activate($older);

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/workers/scripts/shop/deployments') && $r['versions'] === [['version_id' => 'ver-new', 'percentage' => 100]]);
    expect($app->refresh()->live_deployment_id)->toBe($newer->id)
        ->and($older->refresh()->version)->toBe('ver-old');
});

test('deploy numbers keep counting past rollbacks', function () {
    [$workspace, $app] = slrApp('cloudflare', 'static', ['script' => 'shop', 'account_id' => 'acc-one']);
    $app->forceFill(['slug' => 'shop'])->save();
    $one = $app->deployments()->create(['number' => 1, 'state' => 'succeeded', 'trigger' => 'manual', 'version' => 'v1']);
    $two = $app->deployments()->create(['number' => 2, 'state' => 'succeeded', 'trigger' => 'manual', 'version' => 'v2']);
    $app->forceFill(['live_deployment_id' => $two->id])->save();
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => []]), '127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $back = app(ServerlessDeploys::class)->rollback($app, $one, $workspace->owner);
    $next = app(ServerlessDeploys::class)->deploy($app->refresh(), $workspace->owner);

    expect([$back->number, $next->number])->toBe([3, 4]);
});

test('Lambda runs the Node.js version the app builds with', function () {
    [, $app] = slrApp('aws', 'nextjs', ['bucket' => 'b', 'region' => 'eu-west-2', 'function_name' => 'serveros-shop', 'function_url' => 'https://u.lambda-url.eu-west-2.on.aws/', 'distribution_id' => 'E1']);
    $app->forceFill(['node_version' => '24'])->save();
    $deployment = $app->deployments()->create(['number' => 1, 'state' => ServerlessDeployment::ACTIVATING, 'trigger' => 'manual', 'output' => ['key' => 'releases/1/server.zip']]);
    Http::fake(function (HttpRequest $r) {
        return match (true) {
            str_ends_with($r->url(), '/configuration') && $r->method() === 'GET' => Http::response(['State' => 'Active', 'LastUpdateStatus' => 'Successful']),
            str_ends_with($r->url(), '/versions') => Http::response(['Version' => '1'], 201),
            default => Http::response([], 200),
        };
    });

    app(ServerlessDeploys::class)->activate($deployment);

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/configuration') && $r->method() === 'PUT' && $r['Runtime'] === 'nodejs24.x');
});

test('a monorepo’s nested standalone server is found before it’s checked for', function () {
    $step = AwsLambda::DEPLOY_STEP;

    expect(strpos($step, 'SERVER_DIR="$STANDALONE/$APP_PATH"'))->toBeLessThan(strpos($step, '[ -f "$SERVER_DIR/server.js" ] || fail'))
        ->and($step)->not->toContain('[ -f .next/standalone/server.js ]');
});

test('a Next.js app on Cloudflare builds with its own build command, then OpenNext without building again', function () {
    $app = new ServerlessApp(['name' => 'Shop', 'slug' => 'shop', 'framework' => 'nextjs', 'provider' => 'cloudflare', 'build_command' => 'pnpm codegen && pnpm build']);
    $script = BuildScript::for($app, new ServerlessDeployment(['number' => 1]), new BuildPlan(deploy: CloudflareWorkers::deployStep($app)));

    expect($script)->toContain("pnpm codegen && pnpm build\nsay \"Building with OpenNext\"\nnpx opennextjs-cloudflare build --skipNextBuild");
});

test('every static deploy puts the bucket policy back, so one that failed recovers', function () {
    [, $app] = slrApp('aws', 'static', ['bucket' => 'bkt', 'region' => 'eu-west-2', 'distribution_id' => 'E1', 'distribution_arn' => 'arn:aws:cloudfront::111111111111:distribution/E1', 'oac_id' => 'O1']);
    $config = CloudFrontConfig::staticSite('r', 'c', 'bkt', 'eu-west-2', '/releases/1/site', 'O1', false, false);
    $deployment = $app->deployments()->create(['number' => 2, 'state' => ServerlessDeployment::ACTIVATING, 'trigger' => 'manual', 'output' => ['prefix' => 'releases/2/site/']]);
    Http::fake(function (HttpRequest $r) use ($config) {
        return str_contains($r->url(), '/E1/config') && $r->method() === 'GET' ? slrXml($config, 200, ['ETag' => 'E']) : slrXml('<ok/>');
    });

    app(ServerlessDeploys::class)->activate($deployment);

    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'bkt.s3.eu-west-2.amazonaws.com/?policy') && str_contains($r->body(), 'distribution/E1'));
});

test('removing a domain that’s still waiting replaces the certificate request, and old requests are deleted', function () {
    [$workspace, $app] = slrApp('aws', 'static', ['bucket' => 'b', 'region' => 'eu-west-2', 'distribution_id' => 'E1', 'distribution_domain' => 'd.cloudfront.net', 'pending_certificate_arn' => 'arn:cert-both']);
    $keep = $app->domains()->create(['hostname' => 'shop.acme.dev', 'state' => 'pending']);
    $drop = $app->domains()->create(['hostname' => 'old.acme.dev', 'state' => 'pending']);
    $config = CloudFrontConfig::staticSite('r', 'c', 'b', 'eu-west-2', '/releases/1/site', 'O1', false, false);
    Http::fake(function (HttpRequest $r) use ($config) {
        if (str_starts_with($r->url(), 'https://acm.us-east-1.amazonaws.com/')) {
            return match ($r->header('X-Amz-Target')[0]) {
                'CertificateManager.RequestCertificate' => Http::response(['CertificateArn' => 'arn:cert-keep']),
                'CertificateManager.DescribeCertificate' => Http::response(['Certificate' => ['Status' => 'PENDING_VALIDATION']]),
                default => Http::response([]),
            };
        }

        return str_contains($r->url(), '/config') && $r->method() === 'GET' ? slrXml($config, 200, ['ETag' => 'E']) : slrXml('<ok/>');
    });

    $this->actingAs($workspace->owner)->delete($workspace->url().'/serverless/'.$app->id.'/domains/'.$drop->id)->assertSessionHasNoErrors();

    Http::assertSent(fn (HttpRequest $r) => ($r->header('X-Amz-Target')[0] ?? '') === 'CertificateManager.RequestCertificate' && $r['DomainName'] === 'shop.acme.dev' && ! isset($r['SubjectAlternativeNames']));
    expect($app->refresh()->resource('pending_certificate_arn'))->toBe('arn:cert-keep')
        ->and($app->staleCertificates())->toBe(['arn:cert-both']);

    CheckServerlessDomains::dispatchSync();

    Http::assertSent(fn (HttpRequest $r) => ($r->header('X-Amz-Target')[0] ?? '') === 'CertificateManager.DeleteCertificate' && $r['CertificateArn'] === 'arn:cert-both');
    expect($app->refresh()->staleCertificates())->toBe([])
        ->and($keep->refresh()->state)->toBe('pending');
});

test('removing the last domain still gets its certificate deleted', function () {
    [$workspace, $app] = slrApp('aws', 'static', ['bucket' => 'b', 'region' => 'eu-west-2', 'distribution_id' => 'E1', 'certificate_arn' => 'arn:cert-in-use']);
    $only = $app->domains()->create(['hostname' => 'shop.acme.dev', 'state' => 'active']);
    $config = CloudFrontConfig::withDomains(CloudFrontConfig::staticSite('r', 'c', 'b', 'eu-west-2', '/releases/1/site', 'O1', false, false), ['shop.acme.dev'], 'arn:cert-in-use');
    $inUse = true;
    Http::fake(function (HttpRequest $r) use ($config, &$inUse) {
        if (str_starts_with($r->url(), 'https://acm.us-east-1.amazonaws.com/')) {
            return $inUse
                ? Http::response(['__type' => 'ResourceInUseException', 'message' => 'in use'], 400, ['x-amzn-ErrorType' => 'ResourceInUseException'])
                : Http::response([]);
        }

        return str_contains($r->url(), '/config') && $r->method() === 'GET' ? slrXml($config, 200, ['ETag' => 'E']) : slrXml('<ok/>');
    });

    $this->actingAs($workspace->owner)->delete($workspace->url().'/serverless/'.$app->id.'/domains/'.$only->id)->assertSessionHasNoErrors();
    CheckServerlessDomains::dispatchSync();
    expect($app->refresh()->staleCertificates())->toBe(['arn:cert-in-use']);

    $inUse = false;
    CheckServerlessDomains::dispatchSync();
    expect($app->refresh()->staleCertificates())->toBe([])
        ->and($app->resource('certificate_arn'))->toBeNull();
});

test('a name waiting on DNS in one workspace doesn’t keep it from another; a live one does', function () {
    [, $squatter] = slrApp('aws', 'static', ['bucket' => 'b', 'region' => 'eu-west-2']);
    $squatter->domains()->create(['hostname' => 'shop.acme.dev', 'state' => 'pending']);
    [$owner, $real] = slrApp('cloudflare', 'static', ['script' => 'site', 'account_id' => 'acc-one']);
    $real->forceFill(['slug' => 'site'])->save();
    Http::fake([
        'api.cloudflare.com/client/v4/zones?name=shop.acme.dev*' => Http::response(['success' => true, 'result' => []]),
        'api.cloudflare.com/client/v4/zones?name=acme.dev*' => Http::response(['success' => true, 'result' => [['id' => 'z1', 'name' => 'acme.dev']]]),
        'api.cloudflare.com/client/v4/accounts/acc-one/workers/domains' => Http::response(['success' => true, 'result' => ['id' => 'wd1']]),
    ]);

    $this->actingAs($owner->owner)->post($owner->url().'/serverless/'.$real->id.'/domains', ['hostname' => 'shop.acme.dev'])->assertSessionHasNoErrors();
    expect($real->domains()->sole()->state)->toBe('active');

    [$third, $late] = slrApp('aws', 'static', ['bucket' => 'b2', 'region' => 'eu-west-2']);
    $this->actingAs($third->owner)->post($third->url().'/serverless/'.$late->id.'/domains', ['hostname' => 'shop.acme.dev'])
        ->assertSessionHasErrors(['hostname' => 'shop.acme.dev is live on another serverless app.']);
});

test('an app’s account can only change to one that reaches the same Cloudflare account once it has made something', function () {
    [$workspace, $app, $integration] = slrApp('cloudflare', 'static', ['script' => 'shop', 'account_id' => 'acc-one']);
    $other = Integration::query()->create(['workspace_id' => $workspace->id, 'provider' => 'cloudflare', 'label' => 'Other', 'credentials' => ['token' => 'cf-other-token-0000000000000000'], 'fingerprint' => Str::random(32), 'meta' => ['account_id' => 'acc-two'], 'status' => 'connected']);
    $same = Integration::query()->create(['workspace_id' => $workspace->id, 'provider' => 'cloudflare', 'label' => 'Same', 'credentials' => ['token' => 'cf-same-token-00000000000000000'], 'fingerprint' => Str::random(32), 'meta' => ['account_id' => 'acc-one'], 'status' => 'connected']);
    $form = fn (int $id) => ['name' => 'Shop', 'integrationId' => $id, 'builderMachineId' => $app->builder_machine_id, 'repo' => 'https://github.com/acme/shop', 'branch' => 'main', 'nodeVersion' => '22'];

    $this->actingAs($workspace->owner)->put($workspace->url().'/serverless/'.$app->id, $form($other->id))
        ->assertSessionHasErrors(['integrationId' => 'This app’s Worker is in another Cloudflare account. Pick a token for the same account, or make a new app.']);
    $this->actingAs($workspace->owner)->put($workspace->url().'/serverless/'.$app->id, $form($same->id))->assertSessionHasNoErrors();

    expect($app->refresh()->integration_id)->toBe($same->id);
});

test('builds whose machine stopped reporting, or whose report was missed, are settled', function () {
    [, $app] = slrApp('cloudflare', 'static', ['script' => 'shop', 'account_id' => 'acc-one']);
    $machine = $app->builder;
    $lost = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'serverless_build', 'state' => 'running', 'command' => ['timeout_secs' => 60, 'job' => []]]);
    $lost->forceFill(['updated_at' => now()->subHours(2)])->saveQuietly();
    $missed = DaemonJob::query()->create(['id' => (string) Str::uuid(), 'machine_id' => $machine->id, 'kind' => 'serverless_build', 'state' => 'failed', 'error' => ['message' => 'The build exited with code 2.'], 'command' => ['job' => []]]);
    $one = $app->deployments()->create(['number' => 1, 'state' => 'building', 'trigger' => 'manual', 'daemon_job_id' => $lost->id]);
    $two = $app->deployments()->create(['number' => 2, 'state' => 'building', 'trigger' => 'manual', 'daemon_job_id' => $missed->id]);

    app(ServerlessDeploys::class)->expireStale($app);

    expect($one->refresh()->state)->toBe('failed')
        ->and($one->error)->toContain('stopped reporting')
        ->and($two->refresh()->state)->toBe('failed')
        ->and($two->error)->toBe('The build exited with code 2.');
});

test('cancelling a deploy reads as a cancel in Activity', function () {
    [$workspace, $app] = slrApp('cloudflare', 'static', ['script' => 'shop', 'account_id' => 'acc-one']);
    $deployment = $app->deployments()->create(['number' => 1, 'state' => 'queued', 'trigger' => 'manual']);

    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless/'.$app->id.'/deploys/'.$deployment->id.'/cancel')->assertSessionHasNoErrors();

    $entry = Activity::query()->where('action', 'serverless.cancel')->sole();
    expect(ActivityLine::sentence($entry))->toContain('cancelled a deploy of');
});

test('with serverless turned off, its AI tools aren’t listed and the API answers 404', function () {
    [$workspace] = slrApp('cloudflare', 'static');
    config()->set('serverless.enabled', false);
    $key = mcpKey($workspace);
    [, $api] = McpToken::issueKey($workspace, $workspace->owner, 'CI', Scopes::ALL, McpToken::API);

    $names = collect(mcpRequest($workspace, $key, 'tools/list')->json('result.tools'))->pluck('name');
    expect($names)->not->toContain('list_serverless_apps', 'deploy_serverless_app');
    $this->withHeader('Authorization', "Bearer {$api}")->getJson('/api/v1/serverless-apps')->assertNotFound();
});

describe('reading what a GitHub repository is', function () {
    function slrDetect(Workspace $workspace, string $repo = 'https://github.com/acme/shop', string $base = ''): TestResponse
    {
        return test()->actingAs($workspace->owner)->getJson($workspace->url().'/serverless/detect?'.http_build_query(['repo' => $repo, 'branch' => 'main', 'baseDir' => $base]));
    }

    test('Next.js, a static site generator, plain HTML and an unreadable repository', function () {
        $workspace = Workspace::factory()->create();
        Http::fake([
            'api.github.com/repos/acme/next/contents/package.json*' => Http::response('{"dependencies":{"next":"16.4.5","react":"19.2.0"}}'),
            'api.github.com/repos/acme/astro/contents/site/package.json*' => Http::response('{"devDependencies":{"astro":"5.0.0"}}'),
            'api.github.com/repos/acme/html/contents/package.json*' => Http::response('', 404),
            'api.github.com/repos/acme/html/contents/index.html*' => Http::response('<h1>Hi</h1>'),
            'api.github.com/*' => Http::response('', 404),
        ]);

        slrDetect($workspace, 'https://github.com/acme/next')->assertOk()->assertJson(['found' => true, 'framework' => 'nextjs', 'label' => 'Next.js']);
        slrDetect($workspace, 'https://github.com/acme/astro', 'site')->assertOk()->assertJson(['framework' => 'static', 'label' => 'Astro', 'outputDir' => 'dist']);
        slrDetect($workspace, 'https://github.com/acme/html')->assertOk()->assertJson(['framework' => 'static', 'outputDir' => '.']);
        slrDetect($workspace, 'https://github.com/acme/missing')->assertOk()->assertJson(['found' => false]);
        slrDetect($workspace, 'https://gitlab.com/acme/shop')->assertOk()->assertJson(['found' => false]);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'gitlab.com'));
    });

    test('a private repository is read with the workspace’s GitHub App', function () {
        $workspace = Workspace::factory()->create();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        config()->set('services.github_app', ['id' => '12345', 'slug' => 'serveros', 'client_id' => 'Iv1.abc', 'client_secret' => 'shh', 'private_key' => base64_encode($pem)]);
        $workspace->githubInstallations()->create(['installation_id' => 42, 'account_login' => 'acme', 'account_type' => 'Organization']);
        Http::fake([
            'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_private_read']),
            'api.github.com/repos/acme/secret/contents/package.json*' => Http::response('{"dependencies":{"next":"16.4.5"}}'),
        ]);

        slrDetect($workspace, 'https://github.com/acme/secret')->assertOk()->assertJson(['framework' => 'nextjs']);

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/contents/package.json') && $r->hasHeader('Authorization', 'Bearer ghs_private_read'));
    });

    test('only people who can manage machines can ask', function () {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->create();
        $workspace->members()->attach($viewer, ['role' => 'viewer']);

        $this->actingAs($viewer)->getJson($workspace->url().'/serverless/detect?repo=https://github.com/acme/shop&branch=main')->assertForbidden();
    });
});

test('Lambda runs the Node.js the build used, even when the setting changed while it built', function () {
    [, $app] = slrApp('aws', 'nextjs', ['bucket' => 'b', 'region' => 'eu-west-2', 'function_name' => 'serveros-shop', 'function_url' => 'https://u.lambda-url.eu-west-2.on.aws/', 'distribution_id' => 'E1']);
    $app->forceFill(['node_version' => '24'])->save();
    $deployment = $app->deployments()->create(['number' => 1, 'state' => ServerlessDeployment::ACTIVATING, 'trigger' => 'manual', 'output' => ['key' => 'releases/1/server.zip', 'node' => '20']]);
    Http::fake(function (HttpRequest $r) {
        return match (true) {
            str_ends_with($r->url(), '/configuration') && $r->method() === 'GET' => Http::response(['State' => 'Active', 'LastUpdateStatus' => 'Successful']),
            str_ends_with($r->url(), '/versions') => Http::response(['Version' => '1'], 201),
            default => Http::response([], 200),
        };
    });

    app(ServerlessDeploys::class)->activate($deployment);

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/configuration') && $r->method() === 'PUT' && $r['Runtime'] === 'nodejs20.x');
});

test('an app removed while CloudFront still holds its certificate stays until the certificate is deleted', function () {
    Queue::fake();
    [, $app] = slrApp('aws', 'static', ['bucket' => 'b', 'region' => 'eu-west-2', 'certificate_arn' => 'arn:cert']);
    $inUse = true;
    Http::fake(function (HttpRequest $r) use (&$inUse) {
        if (str_starts_with($r->url(), 'https://acm.us-east-1.amazonaws.com/')) {
            return $inUse ? Http::response(['message' => 'in use'], 400, ['x-amzn-ErrorType' => 'ResourceInUseException']) : Http::response([]);
        }

        return str_contains($r->url(), 'list-type=2') ? Http::response('<ListBucketResult><IsTruncated>false</IsTruncated></ListBucketResult>', 200, ['Content-Type' => 'application/xml']) : Http::response('', 204);
    });

    (new RemoveServerlessApp($app->id))->handle();
    expect(ServerlessApp::query()->find($app->id))->not->toBeNull()
        ->and($app->refresh()->staleCertificates())->toBe(['arn:cert']);
    Queue::assertPushed(RemoveServerlessApp::class);

    $inUse = false;
    (new RemoveServerlessApp($app->id, true, 2))->handle();
    expect(ServerlessApp::query()->find($app->id))->toBeNull();
});
