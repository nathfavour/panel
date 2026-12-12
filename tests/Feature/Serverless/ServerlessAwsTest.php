<?php

use App\Jobs\Serverless\CheckServerlessDomains;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;
use App\Models\ServerlessDomain;
use App\Models\Workspace;
use App\Support\Integrations\Aws\AwsSigner;
use App\Support\Serverless\Aws\AwsApi;
use App\Support\Serverless\Aws\CloudFrontConfig;
use App\Support\Serverless\Aws\S3PostPolicy;
use App\Support\Serverless\BuildPlan;
use App\Support\Serverless\BuildScript;
use App\Support\Serverless\ServerlessDeploys;
use App\Support\Serverless\Targets\AwsLambda;
use App\Support\Serverless\Targets\AwsStatic;
use App\Support\Serverless\Targets\CloudflareWorkers;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

const SLA_KEY = 'AKIASERVERLESSTEST01';

const SLA_SECRET = 'serverless-test-secret-key-000000000000';

beforeEach(function () {
    config()->set('serverless.enabled', true);
    Sleep::fake();
});

/** @return array{0: Workspace, 1: ServerlessApp} */
function slaApp(string $framework, array $resources = []): array
{
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now(), 'daemon_version' => '0.1.1-pre.61'])->save();
    $integration = Integration::query()->create([
        'workspace_id' => $workspace->id, 'provider' => 'aws', 'label' => 'AWS 123456789012',
        'credentials' => ['access_key_id' => SLA_KEY, 'secret_access_key' => SLA_SECRET, 'region' => 'eu-west-2'],
        'fingerprint' => Str::random(32), 'meta' => ['account' => '123456789012', 'region' => 'eu-west-2'], 'status' => 'connected',
    ]);
    $app = ServerlessApp::query()->create([
        'workspace_id' => $workspace->id, 'name' => 'Shop', 'slug' => 'shop', 'framework' => $framework, 'provider' => 'aws',
        'integration_id' => $integration->id, 'region' => 'eu-west-2', 'builder_machine_id' => $machine->id,
        'repo' => 'https://github.com/acme/shop', 'branch' => 'main', 'spa' => false,
        'env' => [['key' => 'API_URL', 'value' => 'https://api.example.com']],
        'resources' => ['bucket' => 'serveros-shop-abc123', 'region' => 'eu-west-2', ...$resources],
        'created_by' => $workspace->owner_id,
    ]);

    return [$workspace, $app];
}

function slaDeployment(ServerlessApp $app, int $number, array $output, string $state = ServerlessDeployment::ACTIVATING, ?string $version = null): ServerlessDeployment
{
    return $app->deployments()->create(['number' => $number, 'state' => $state, 'trigger' => 'manual', 'output' => $output, 'version' => $version]);
}

function slaXml(string $body, int $status = 200, array $headers = []): PromiseInterface
{
    return Http::response($body, $status, ['Content-Type' => 'text/xml', ...$headers]);
}

function slaAwsError(string $code, int $status = 404, bool $json = false): PromiseInterface
{
    return $json
        ? Http::response(['message' => $code.' here', 'Type' => 'User'], $status, ['x-amzn-ErrorType' => $code])
        : slaXml('<ErrorResponse><Error><Type>Sender</Type><Code>'.$code.'</Code><Message>'.$code.' here</Message></Error></ErrorResponse>', $status);
}

/** @return list<HttpRequest> */
function slaSent(string $contains): array
{
    return collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn (HttpRequest $r) => str_contains($r->url(), $contains))->values()->all();
}

test('a static site’s first deploy makes the CloudFront distribution, reading only this app’s bucket', function () {
    [, $app] = slaApp('static');
    $deployment = slaDeployment($app, 1, ['provider' => 'aws', 'kind' => 'static', 'prefix' => 'releases/1/site/', 'has_404' => true]);
    Http::fake([
        'cloudfront.amazonaws.com/2020-05-31/origin-access-control' => slaXml('<OriginAccessControl><Id>EOAC1</Id></OriginAccessControl>', 201, ['ETag' => 'E1']),
        'cloudfront.amazonaws.com/2020-05-31/distribution' => slaXml('<Distribution><Id>EDIST1</Id><ARN>arn:aws:cloudfront::123456789012:distribution/EDIST1</ARN><Status>InProgress</Status><DomainName>d111.cloudfront.net</DomainName></Distribution>', 201, ['ETag' => 'E2']),
        'serveros-shop-abc123.s3.eu-west-2.amazonaws.com/*' => Http::response('', 204),
    ]);

    app(ServerlessDeploys::class)->activate($deployment);

    expect($deployment->refresh()->state)->toBe(ServerlessDeployment::SUCCEEDED)
        ->and($deployment->version)->toBe('releases/1/site')
        ->and($app->refresh()->url)->toBe('https://d111.cloudfront.net')
        ->and($app->resource('distribution_id'))->toBe('EDIST1')
        ->and($app->resource('oac_id'))->toBe('EOAC1');

    $distribution = slaSent('/2020-05-31/distribution')[0];
    expect($distribution->body())->toContain('<OriginPath>/releases/1/site</OriginPath>')
        ->toContain('<DomainName>serveros-shop-abc123.s3.eu-west-2.amazonaws.com</DomainName>')
        ->toContain('<OriginAccessControlId>EOAC1</OriginAccessControlId>')
        ->toContain('<ResponsePagePath>/404.html</ResponsePagePath><ResponseCode>404</ResponseCode>')
        ->and($distribution->header('Authorization')[0])->toStartWith('AWS4-HMAC-SHA256 Credential='.SLA_KEY.'/')
        ->and($distribution->header('Authorization')[0])->toContain('/us-east-1/cloudfront/aws4_request');

    $policy = collect(slaSent('serveros-shop-abc123.s3'))->first(fn (HttpRequest $r) => str_contains($r->url(), '?policy'));
    $statement = json_decode($policy->body(), true)['Statement'][0];
    expect($statement['Principal'])->toBe(['Service' => 'cloudfront.amazonaws.com'])
        ->and($statement['Resource'])->toBe('arn:aws:s3:::serveros-shop-abc123/*')
        ->and($statement['Condition']['StringEquals']['AWS:SourceArn'])->toBe('arn:aws:cloudfront::123456789012:distribution/EDIST1');
});

test('later static deploys and rollbacks only point CloudFront at another folder and clear its cache', function () {
    [$workspace, $app] = slaApp('static', ['distribution_id' => 'EDIST1', 'distribution_domain' => 'd111.cloudfront.net', 'oac_id' => 'EOAC1']);
    $config = CloudFrontConfig::staticSite('ref', 'ServerOS: Shop', 'serveros-shop-abc123', 'eu-west-2', '/releases/1/site', 'EOAC1', false, false);
    Http::fake([
        'cloudfront.amazonaws.com/2020-05-31/distribution/EDIST1/config' => function (HttpRequest $r) use ($config) {
            return $r->method() === 'GET' ? slaXml($config, 200, ['ETag' => 'ETAG-A']) : slaXml('<Distribution><Id>EDIST1</Id></Distribution>', 200, ['ETag' => 'ETAG-B']);
        },
        'cloudfront.amazonaws.com/2020-05-31/distribution/EDIST1/invalidation' => slaXml('<Invalidation><Id>I1</Id><Status>InProgress</Status></Invalidation>', 201),
        'serveros-shop-abc123.s3.eu-west-2.amazonaws.com/*' => Http::response('', 204),
    ]);
    $first = slaDeployment($app, 1, ['prefix' => 'releases/1/site/'], ServerlessDeployment::SUCCEEDED, 'releases/1/site');
    $second = slaDeployment($app, 2, ['provider' => 'aws', 'kind' => 'static', 'prefix' => 'releases/2/site/', 'has_404' => false]);

    app(ServerlessDeploys::class)->activate($second);

    $put = collect(slaSent('/EDIST1/config'))->first(fn (HttpRequest $r) => $r->method() === 'PUT');
    expect($put->header('If-Match')[0])->toBe('ETAG-A')
        ->and(CloudFrontConfig::originPath($put->body()))->toBe('/releases/2/site')
        ->and(slaSent('/EDIST1/invalidation'))->toHaveCount(1)
        ->and(slaSent('/EDIST1/invalidation')[0]->body())->toContain('<Path>/*</Path>')
        ->and($app->refresh()->live_deployment_id)->toBe($second->id);

    $back = app(ServerlessDeploys::class)->rollback($app, $first, $workspace->owner);

    $puts = collect(slaSent('/EDIST1/config'))->filter(fn (HttpRequest $r) => $r->method() === 'PUT')->values();
    expect(CloudFrontConfig::originPath($puts->last()->body()))->toBe('/releases/1/site')
        ->and(slaSent('/EDIST1/invalidation'))->toHaveCount(2)
        ->and($app->refresh()->live_deployment_id)->toBe($back->id);
});

test('Next.js on Lambda: the first deploy makes the function, its live alias and URL, and CloudFront in front', function () {
    [, $app] = slaApp('nextjs');
    $deployment = slaDeployment($app, 1, ['provider' => 'aws', 'kind' => 'lambda', 'key' => 'releases/1/server.zip', 'arch' => 'aarch64']);
    $exists = false;
    Http::fake(function (HttpRequest $r) use (&$exists) {
        $url = $r->url();
        $method = $r->method();
        if (str_starts_with($url, 'https://lambda.eu-west-2.amazonaws.com/2015-03-31/functions/serveros-shop/configuration')) {
            return $exists ? Http::response(['State' => 'Active', 'LastUpdateStatus' => 'Successful']) : slaAwsError('ResourceNotFoundException', 404, true);
        }
        if ($url === 'https://lambda.eu-west-2.amazonaws.com/2015-03-31/functions' && $method === 'POST') {
            $exists = true;

            return Http::response(['FunctionName' => 'serveros-shop', 'State' => 'Pending'], 201);
        }
        if (str_ends_with($url, '/functions/serveros-shop/versions')) {
            return Http::response(['Version' => '1'], 201);
        }
        if (str_ends_with($url, '/aliases/live') && $method === 'PUT') {
            return slaAwsError('ResourceNotFoundException', 404, true);
        }
        if (str_ends_with($url, '/functions/serveros-shop/aliases')) {
            return Http::response(['Name' => 'live', 'FunctionVersion' => '1'], 201);
        }
        if (str_contains($url, '/2021-10-31/functions/serveros-shop/url')) {
            return $method === 'GET' ? slaAwsError('ResourceNotFoundException', 404, true) : Http::response(['FunctionUrl' => 'https://abc123xyz.lambda-url.eu-west-2.on.aws/'], 201);
        }
        if (str_contains($url, '/functions/serveros-shop/policy')) {
            return Http::response(['Statement' => '{}'], 201);
        }
        if ($url === 'https://iam.amazonaws.com/') {
            return match (true) {
                str_contains($r->body(), 'Action=GetRole') => slaAwsError('NoSuchEntity'),
                str_contains($r->body(), 'Action=CreateRole') => slaXml('<CreateRoleResponse><CreateRoleResult><Role><Arn>arn:aws:iam::123456789012:role/serveros-serverless-lambda</Arn></Role></CreateRoleResult></CreateRoleResponse>'),
                default => slaXml('<AttachRolePolicyResponse/>'),
            };
        }
        if (str_contains($url, '/2020-05-31/function/serveros-forwarded-host/describe')) {
            return slaAwsError('NoSuchFunctionExists');
        }
        if ($url === 'https://cloudfront.amazonaws.com/2020-05-31/function') {
            return slaXml('<FunctionSummary><Name>serveros-forwarded-host</Name></FunctionSummary>', 201, ['ETag' => 'EFN1']);
        }
        if (str_ends_with($url, '/function/serveros-forwarded-host/publish')) {
            return slaXml('<FunctionSummary><FunctionMetadata><FunctionARN>arn:aws:cloudfront::123456789012:function/serveros-forwarded-host</FunctionARN><Stage>LIVE</Stage></FunctionMetadata></FunctionSummary>');
        }
        if ($url === 'https://cloudfront.amazonaws.com/2020-05-31/distribution') {
            return slaXml('<Distribution><Id>EDIST2</Id><ARN>arn:aws:cloudfront::123456789012:distribution/EDIST2</ARN><DomainName>d222.cloudfront.net</DomainName></Distribution>', 201);
        }

        return Http::response('unexpected '.$method.' '.$url, 500);
    });

    app(ServerlessDeploys::class)->activate($deployment);

    expect($deployment->refresh()->state)->toBe(ServerlessDeployment::SUCCEEDED, (string) $deployment->error)
        ->and($deployment->version)->toBe('1')
        ->and($app->refresh()->url)->toBe('https://d222.cloudfront.net')
        ->and($app->resource('function_url'))->toBe('https://abc123xyz.lambda-url.eu-west-2.on.aws/');

    $create = collect(slaSent('lambda.eu-west-2.amazonaws.com/2015-03-31/functions'))->first(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/functions'));
    expect($create['Code'])->toBe(['S3Bucket' => 'serveros-shop-abc123', 'S3Key' => 'releases/1/server.zip'])
        ->and($create['Handler'])->toBe('serveros-lambda.handler')
        ->and($create['Runtime'])->toBe('nodejs22.x')
        ->and($create['Architectures'])->toBe(['arm64'])
        ->and($create['Role'])->toBe('arn:aws:iam::123456789012:role/serveros-serverless-lambda')
        ->and($create['Environment']['Variables'])->toBe(['API_URL' => 'https://api.example.com', 'NODE_ENV' => 'production']);

    $alias = collect(slaSent('/aliases'))->first(fn (HttpRequest $r) => $r->method() === 'POST');
    expect($alias['FunctionVersion'])->toBe('1');
    $distribution = collect(slaSent('cloudfront.amazonaws.com/2020-05-31/distribution'))->first()->body();
    expect($distribution)->toContain('<DomainName>abc123xyz.lambda-url.eu-west-2.on.aws</DomainName>')
        ->toContain('<FunctionARN>arn:aws:cloudfront::123456789012:function/serveros-forwarded-host</FunctionARN>')
        ->toContain('<PathPattern>/_next/static/*</PathPattern>')
        ->toContain('<OriginRequestPolicyId>'.CloudFrontConfig::ALL_VIEWER_EXCEPT_HOST.'</OriginRequestPolicyId>');
});

test('rolling back Next.js on Lambda moves only the live alias', function () {
    [$workspace, $app] = slaApp('nextjs', ['function_name' => 'serveros-shop', 'distribution_id' => 'EDIST2']);
    $old = slaDeployment($app, 1, ['key' => 'releases/1/server.zip'], ServerlessDeployment::SUCCEEDED, '1');
    $new = slaDeployment($app, 2, ['key' => 'releases/2/server.zip'], ServerlessDeployment::SUCCEEDED, '2');
    $app->forceFill(['live_deployment_id' => $new->id])->save();
    Http::fake(['lambda.eu-west-2.amazonaws.com/2015-03-31/functions/serveros-shop/aliases/live' => Http::response(['Name' => 'live', 'FunctionVersion' => '1'])]);

    app(ServerlessDeploys::class)->rollback($app, $old, $workspace->owner);

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && $r['FunctionVersion'] === '1');
    expect($app->refresh()->liveDeployment->rollback_of)->toBe($old->id);
});

test('a domain on AWS waits for its certificate, then goes on the distribution with it', function () {
    [$workspace, $app] = slaApp('static', ['distribution_id' => 'EDIST1', 'distribution_domain' => 'd111.cloudfront.net']);
    $config = CloudFrontConfig::staticSite('ref', 'ServerOS: Shop', 'serveros-shop-abc123', 'eu-west-2', '/releases/1/site', 'EOAC1', false, false);
    $status = 'PENDING_VALIDATION';
    Http::fake(function (HttpRequest $r) use (&$status, $config) {
        if (str_starts_with($r->url(), 'https://acm.us-east-1.amazonaws.com/')) {
            return match ($r->header('X-Amz-Target')[0]) {
                'CertificateManager.RequestCertificate' => Http::response(['CertificateArn' => 'arn:aws:acm:us-east-1:123456789012:certificate/c1']),
                'CertificateManager.DescribeCertificate' => Http::response(['Certificate' => ['Status' => $status, 'DomainValidationOptions' => [[
                    'DomainName' => 'shop.example.com',
                    'ResourceRecord' => ['Name' => '_abc.shop.example.com.', 'Type' => 'CNAME', 'Value' => '_def.acm-validations.aws.'],
                ]]]]),
                default => Http::response([]),
            };
        }
        if (str_contains($r->url(), '/EDIST1/config')) {
            return $r->method() === 'GET' ? slaXml($config, 200, ['ETag' => 'ETAG-A']) : slaXml('<Distribution/>');
        }

        return Http::response('unexpected', 500);
    });

    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless/'.$app->id.'/domains', ['hostname' => 'Shop.Example.com'])->assertSessionHasNoErrors();

    $domain = ServerlessDomain::query()->sole();
    expect($domain->hostname)->toBe('shop.example.com')
        ->and($domain->state)->toBe(ServerlessDomain::PENDING)
        ->and($domain->records)->toBe([
            ['type' => 'CNAME', 'name' => '_abc.shop.example.com', 'value' => '_def.acm-validations.aws', 'purpose' => 'validation'],
            ['type' => 'CNAME', 'name' => 'shop.example.com', 'value' => 'd111.cloudfront.net', 'purpose' => 'traffic'],
        ]);

    $status = 'ISSUED';
    CheckServerlessDomains::dispatchSync();

    $put = collect(slaSent('/EDIST1/config'))->first(fn (HttpRequest $r) => $r->method() === 'PUT');
    expect(CloudFrontConfig::aliases($put->body()))->toBe(['shop.example.com'])
        ->and($put->body())->toContain('<ACMCertificateArn>arn:aws:acm:us-east-1:123456789012:certificate/c1</ACMCertificateArn>')
        ->and($domain->refresh()->state)->toBe(ServerlessDomain::ACTIVE)
        ->and($app->refresh()->resource('certificate_arn'))->toBe('arn:aws:acm:us-east-1:123456789012:certificate/c1');
});

test('a domain on Cloudflare goes on the Worker in its zone straight away', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $integration = Integration::query()->create([
        'workspace_id' => $workspace->id, 'provider' => 'cloudflare', 'label' => 'CF', 'credentials' => ['token' => 'cf-token-1234567890abcdefghij'],
        'fingerprint' => Str::random(32), 'meta' => ['account_id' => 'acc1'], 'status' => 'connected',
    ]);
    $app = ServerlessApp::query()->create([
        'workspace_id' => $workspace->id, 'name' => 'Site', 'slug' => 'site', 'framework' => 'static', 'provider' => 'cloudflare',
        'integration_id' => $integration->id, 'builder_machine_id' => $machine->id, 'repo' => 'https://github.com/acme/site', 'branch' => 'main',
    ]);
    Http::fake([
        'api.cloudflare.com/client/v4/zones?name=www.example.org*' => Http::response(['success' => true, 'result' => []]),
        'api.cloudflare.com/client/v4/zones?name=example.org*' => Http::response(['success' => true, 'result' => [['id' => 'zone-1', 'name' => 'example.org']]]),
        'api.cloudflare.com/client/v4/accounts/acc1/workers/domains' => Http::response(['success' => true, 'result' => ['id' => 'wd-1']]),
    ]);

    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless/'.$app->id.'/domains', ['hostname' => 'www.example.org'])->assertSessionHasNoErrors();

    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && $r['zone_id'] === 'zone-1' && $r['service'] === 'site' && $r['hostname'] === 'www.example.org');
    expect(ServerlessDomain::query()->sole()->only(['state', 'external_id']))->toBe(['state' => 'active', 'external_id' => 'wd-1']);
});

test('the upload form only lets a build put files in its own folder, signed with the account’s key', function () {
    $at = new DateTimeImmutable('2027-01-02 10:00:00', new DateTimeZone('UTC'));
    $form = S3PostPolicy::make(SLA_KEY, SLA_SECRET, 'eu-west-2', 'serveros-shop-abc123', 'releases/7/', $at);
    $policy = json_decode(base64_decode($form['fields']['policy']), true);

    expect($form['url'])->toBe('https://serveros-shop-abc123.s3.eu-west-2.amazonaws.com/')
        ->and($form['prefix'])->toBe('releases/7/')
        ->and($policy['expiration'])->toBe('2027-01-02T12:00:00Z')
        ->and($policy['conditions'])->toContain(['starts-with', '$key', 'releases/7/'])
        ->and($policy['conditions'])->toContain(['bucket' => 'serveros-shop-abc123'])
        ->and($form['fields']['x-amz-credential'])->toBe(SLA_KEY.'/20270102/eu-west-2/s3/aws4_request')
        ->and($form['fields']['x-amz-signature'])->toBe(hash_hmac('sha256', $form['fields']['policy'], AwsSigner::signingKey(SLA_SECRET, $at, 'eu-west-2', 's3')))
        ->and(json_encode($form))->not->toContain(SLA_SECRET);
});

test('CloudFront config changes touch only what they mean to', function () {
    $config = CloudFrontConfig::staticSite('ref-1', 'ServerOS: Shop', 'b', 'eu-west-2', '/releases/1/site', 'EOAC1', false, true);

    $moved = CloudFrontConfig::withOriginPath($config, '/releases/2/site');
    expect(CloudFrontConfig::originPath($moved))->toBe('/releases/2/site')
        // Nothing else in the config changed.
        ->and(str_replace('/releases/2/site', '/releases/1/site', $moved))->toBe(CloudFrontConfig::withOriginPath($config, '/releases/1/site'));

    $domains = CloudFrontConfig::withDomains($config, ['a.example.com', 'b.example.com'], 'arn:cert');
    expect(CloudFrontConfig::aliases($domains))->toBe(['a.example.com', 'b.example.com'])
        ->and($domains)->toContain('<SSLSupportMethod>sni-only</SSLSupportMethod>')
        // Aliases stays where CloudFront's schema wants it: right after CallerReference.
        ->and(strpos($domains, '<Aliases>'))->toBeLessThan(strpos($domains, '<DefaultRootObject>'));

    $none = CloudFrontConfig::withDomains($domains, [], null);
    expect(CloudFrontConfig::aliases($none))->toBe([])
        ->and($none)->toContain('<CloudFrontDefaultCertificate>true</CloudFrontDefaultCertificate>');

    expect(CloudFrontConfig::disabled($config))->toContain('<Enabled>false</Enabled>');
});

test('every kind of build script is valid shell and carries no secret', function (string $framework, string $provider, string $expect) {
    $app = new ServerlessApp(['name' => 'Shop', 'slug' => 'shop', 'framework' => $framework, 'provider' => $provider, 'spa' => false,
        'env' => [['key' => 'STRIPE_KEY', 'value' => 'sk_live_supersecret']]]);
    $step = match (true) {
        $provider === 'cloudflare' => CloudflareWorkers::deployStep($app),
        $framework === 'nextjs' => AwsLambda::DEPLOY_STEP,
        default => AwsStatic::DEPLOY_STEP,
    };
    $script = BuildScript::for($app, new ServerlessDeployment(['number' => 3]), new BuildPlan(deploy: $step));

    expect($script)->toContain($expect)->not->toContain('sk_live_supersecret');
    $file = tempnam(sys_get_temp_dir(), 'sl-script');
    file_put_contents($file, $script);
    $check = Process::run(['sh', '-n', $file]);
    unlink($file);
    expect($check->successful())->toBeTrue($check->errorOutput());
})->with([
    'Next.js on Workers' => ['nextjs', 'cloudflare', 'npx opennextjs-cloudflare build'],
    'static on Cloudflare' => ['static', 'cloudflare', 'deploy --config /work/out/wrangler.jsonc'],
    'Next.js on Lambda' => ['nextjs', 'aws', 'NEXT_PRIVATE_STANDALONE=true'],
    'static on S3' => ['static', 'aws', 'upload.mjs site'],
]);

test('a domain no zone in the Cloudflare account covers is turned down, not kept', function () {
    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create();
    $integration = Integration::query()->create([
        'workspace_id' => $workspace->id, 'provider' => 'cloudflare', 'label' => 'CF', 'credentials' => ['token' => 'cf-token-1234567890abcdefghij'],
        'fingerprint' => Str::random(32), 'meta' => ['account_id' => 'acc1'], 'status' => 'connected',
    ]);
    $app = ServerlessApp::query()->create([
        'workspace_id' => $workspace->id, 'name' => 'Site', 'slug' => 'site', 'framework' => 'static', 'provider' => 'cloudflare',
        'integration_id' => $integration->id, 'builder_machine_id' => $machine->id, 'repo' => 'https://github.com/acme/site', 'branch' => 'main',
    ]);
    Http::fake(['api.cloudflare.com/client/v4/zones*' => Http::response(['success' => true, 'result' => []])]);

    $this->actingAs($workspace->owner)->post($workspace->url().'/serverless/'.$app->id.'/domains', ['hostname' => 'shop.elsewhere.com'])
        ->assertSessionHasErrors(['hostname' => 'None of this Cloudflare account’s zones covers shop.elsewhere.com. Add its zone to the account first, or use a name in a zone that’s there.']);
    expect(ServerlessDomain::query()->count())->toBe(0);
});

test('AWS requests carry one content type, the one that was signed', function () {
    Http::fake(['cloudfront.amazonaws.com/*' => slaXml('<OriginAccessControl><Id>E1</Id></OriginAccessControl>', 201)]);

    (new AwsApi(SLA_KEY, SLA_SECRET))->cloudfront('POST', '/2020-05-31/origin-access-control', CloudFrontConfig::originAccessControl('x'));

    Http::assertSent(function (HttpRequest $r) {
        $signed = (string) str($r->header('Authorization')[0])->after('SignedHeaders=')->before(',');

        return $r->header('Content-Type') === ['application/xml'] && str_contains($signed, 'content-type');
    });
});
