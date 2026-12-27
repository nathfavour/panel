<?php

use App\Mcp\ToolError;
use App\Mcp\Tools\Deploy\ListTemplates;
use App\Mcp\Tools\Deploy\RefResolver;
use App\Models\AppInstall;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Monitors\HostResolver;
use App\Support\ServiceTemplates\RepositoryDetector;
use App\Support\ServiceTemplates\ServiceTemplate;
use App\Support\ServiceTemplates\ServiceTemplateCatalog;
use App\Support\ServiceTemplates\TemplateDeployment;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Request as GatewayRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

/** @return array{0: Workspace, 1: Machine, 2: string} */
function templateMachine(): array
{
    config()->set('daemon.commands_enabled', true);
    config()->set('daemon.gateway_internal_url', 'http://127.0.0.1:8090');
    config()->set('daemon.gateway_secret', 'test-gateway-secret');
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);

    $workspace = Workspace::factory()->create();
    $machine = Machine::factory()->for($workspace)->create(['ip_address' => '203.0.113.7']);
    $machine->forceFill(['uid' => (string) Str::uuid(), 'last_seen_at' => now()])->save();

    return [$workspace, $machine, $workspace->url().'/machines/'.$machine->id.'/deploy'];
}

/** @return array<string, mixed> */
function sentJob(): array
{
    $command = collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->first(fn (GatewayRequest $request) => str_ends_with($request->url(), '/commands'));

    expect($command)->not->toBeNull();

    return json_decode($command->body(), true)['command']['job'];
}

test('the catalog has four hundred and fifty-eight valid templates and every compose variable is provided', function () {
    $templates = app(ServiceTemplateCatalog::class)->all();

    expect($templates)->toHaveCount(458);

    foreach ($templates as $template) {
        expect(in_array($template->category, ServiceTemplate::CATEGORIES, true))->toBeTrue();

        // Railpack works the build out, and an image has nothing to build.
        if ($template->railpack() || $template->isImage()) {
            expect($template->dockerfile)->toBeNull()->and($template->files)->toBe([]);

            continue;
        }

        if ($template->composeFromRepo()) {
            expect($template->isApp())->toBeTrue()->and($template->dockerfile)->toBeNull();

            continue;
        }
        if ($template->isApp()) {
            expect($template->dockerfile)->not->toBeNull();

            if ($template->dockerfile !== 'Dockerfile') {
                expect($template->files)->toHaveKey($template->dockerfile);
            }

            continue;
        }

        preg_match_all('/\$\{([A-Z0-9_]+)(?::?-[^}]*)?\}/', $template->files['compose.yaml'], $m);
        // Compose fills the project name in, so a template can key its names off it.
        $provided = [...array_column($template->env, 'key'), 'PORT', 'DOCKER_BRIDGE', 'COMPOSE_PROJECT_NAME'];

        expect($template->files['compose.yaml'])->not->toContain('172.17.0.1', "{$template->slug} hardcodes Docker's bridge");

        expect(array_diff(array_unique($m[1]), $provided))
            ->toBe([], "{$template->slug} uses variables it never sets");
    }
});

test('a database template deploys its compose file with a generated password', function () {
    [$workspace, $machine, $url] = templateMachine();

    $response = $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'postgres',
        'service' => 'main-db',
        'port' => 5433,
    ])->assertAccepted();

    $job = sentJob();

    expect($job['repo'])->toBe('')
        ->and($job['compose_file'])->toBe('compose.yaml')
        ->and($job['files'])->toHaveKey('compose.yaml')
        ->and($job['commit'])->toMatch('/^[a-f0-9]{40}$/')
        ->and($job['port'])->toBe(5433)
        ->and($job['env']['PORT'])->toBe('5433')
        ->and($job['env']['POSTGRES_USER'])->toBe('app')
        ->and(strlen($job['env']['POSTGRES_PASSWORD']))->toBe(24)
        ->and($job['health'])->toBeNull()
        ->and($job['domains'])->toBe([]);

    expect($response->json('generated.0.key'))->toBe('POSTGRES_PASSWORD')
        ->and($response->json('generated.0.value'))->toBe($job['env']['POSTGRES_PASSWORD']);
});

test('Kylrix deploys a pinned image with generated secrets and a public URL', function () {
    [$workspace, , $url] = templateMachine();

    $response = $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'kylrix',
        'service' => 'kylrix',
        'domain' => 'kylrix.example.com',
        'port' => 5003,
    ])->assertAccepted();

    $job = sentJob();

    expect($job['files']['compose.yaml'])
        ->toContain('image: ghcr.io/kylrix/kylrix:0ce045c63705d9ae9c55ba96f847f95bd7cb4420')
        ->toContain('127.0.0.1:${PORT}:3000')
        ->toContain('data:/app/data')
        ->not->toContain(':latest')
        ->and($job['env']['APP_URL'])->toBe('https://kylrix.example.com')
        ->and($job['env']['AUTH_EMAIL_PASSWORD_SIGNUP'])->toBe('true')
        ->and($job['health']['path'])->toBe('/api/health')
        ->and($job['domains'])->toBe(['kylrix.example.com']);

    $generated = collect($response->json('generated'))->keyBy('key');
    expect($generated->keys()->sort()->values()->all())
        ->toBe(['ATTACHMENT_URL_SIGNING_SECRET', 'BETTER_AUTH_SECRET', 'KYLRIX_INTERNAL_JOBS_SECRET', 'KYLRIX_MEK']);

    foreach ($generated as $key => $secret) {
        expect(strlen($secret['value']))->toBe(32)
            ->and($job['env'][$key])->toBe($secret['value']);
    }
});

test('Kylrix lets email/password sign-ups be turned off after the first account', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'kylrix',
        'service' => 'kylrix',
        'env' => ['AUTH_EMAIL_PASSWORD_SIGNUP' => 'false'],
    ])->assertAccepted();

    expect(sentJob()['env']['AUTH_EMAIL_PASSWORD_SIGNUP'])->toBe('false');
});

test('a database template runs another tag of its image when one is asked for, and is the same deploy as before without one', function () {
    $template = app(ServiceTemplateCatalog::class)->find('postgres');
    $machine = Machine::factory()->create();
    $plain = new TemplateDeployment($template, $machine, ['service' => 'db']);
    $tagged = new TemplateDeployment($template, $machine, ['service' => 'db', 'tag' => '16-alpine']);
    $sent = fn (TemplateDeployment $d) => json_decode(json_encode($d->job()), true);

    expect($plain->commit())->toBe(sha1("postgres\n".json_encode($template->files)))
        ->and($sent($plain)['files']['compose.yaml'])->toBe($template->files['compose.yaml'])
        ->and($tagged->commit())->not->toBe($plain->commit())
        ->and($sent($tagged)['files']['compose.yaml'])->toContain("image: postgres:16-alpine\n")->toContain("- data:/var/lib/postgresql/data\n")
        // What a deploy ran on is read back from it, so a copy of it runs the same.
        ->and(TemplateDeployment::tagOf($template, $sent($tagged)))->toBe('16-alpine')
        ->and(TemplateDeployment::tagOf($template, $sent($plain)))->toBeNull()
        // PostgreSQL 18 keeps its data a folder up.
        ->and($sent(new TemplateDeployment($template, $machine, ['service' => 'db', 'tag' => '18']))['files']['compose.yaml'])
        ->toContain("image: postgres:18\n")->toContain("- data:/var/lib/postgresql\n")->not->toContain('/var/lib/postgresql/data')
        // Not a tag Docker takes.
        ->and($sent(new TemplateDeployment($template, $machine, ['service' => 'db', 'tag' => '16 && rm']))['files']['compose.yaml'])->toBe($template->files['compose.yaml']);
});

test('Mongonaut deploys with its own MongoDB and generated secrets', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'mongonaut',
        'service' => 'mongo-ui',
        'domain' => 'db.example.com',
        'port' => 8081,
    ])->assertAccepted();

    $job = sentJob();

    expect($job['env']['APP_URL'])->toBe('https://db.example.com')
        ->and($job['env']['AUTH_SECRET'])->toHaveLength(48)
        ->and($job['env']['MONGO_PASSWORD'])->toHaveLength(24)
        ->and($job['health']['path'])->toBe('/api/ready')
        ->and($job['files']['compose.yaml'])->toContain('ghcr.io/withzu/mongonaut:1', '127.0.0.1:${PORT}:8081');
});

test('Mongonaut encodes the database password before it goes into the connection URL', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'mongonaut',
        'service' => 'mongo-ui',
        'port' => 8081,
        'env' => ['MONGO_PASSWORD' => 'pass/w@rd#1'],
    ])->assertAccepted();

    $job = sentJob();

    expect($job['env']['MONGO_PASSWORD'])->toBe('pass/w@rd#1')
        ->and($job['files']['compose.yaml'])->toContain('encodeURIComponent(process.env.MONGO_PASSWORD)')
        ->and($job['files']['compose.yaml'])->not->toContain(':${MONGO_PASSWORD}@');
});

test('OrangePost offers Cloudflare setup and deploys a persistent local SMTP installation', function () {
    [$workspace, , $url] = templateMachine();
    $template = app(ServiceTemplateCatalog::class)->find('orangepost');

    expect($template->toPageProps()['cloudflareUrl'])
        ->toBe('https://deploy.workers.cloudflare.com/?url=https://github.com/0xpratzyy/orangepost/tree/60ce0d9d5a2f8b56d92c9594efed2cffd8364480')
        ->and($template->toPageProps()['cloudflareNotes'])->toContain('OrangePost', 'D1')
        ->and(implode(' ', $template->toPageProps()['setupWarnings']))->toContain('No published image', '1 to 2 GB', 'public HTTPS domain', 'email links will not work')
        ->and(app(ServiceTemplateCatalog::class)->search('orangepost')[0]['slug'])->toBe('orangepost');

    $response = $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'orangepost',
        'service' => 'email',
        'domain' => 'email.example.com',
        'port' => 8788,
        'env' => ['SMTP_HOST' => 'smtp.example.com', 'SMTP_USER' => 'mailer', 'SMTP_PASSWORD' => 'smtp-secret'],
    ])->assertAccepted();

    $job = sentJob();

    expect($job['env']['ADMIN_TOKEN'])->toHaveLength(64)
        ->and($job['env']['PUBLIC_URL'])->toBe('https://email.example.com')
        ->and($job['env']['SMTP_HOST'])->toBe('smtp.example.com')
        ->and($job['env']['SMTP_PASSWORD'])->toBe('smtp-secret')
        ->and($job['env']['SMTP_REQUIRE_TLS'])->toBe('true')
        ->and($job['env']['PORT'])->toBe('8788')
        ->and($job['health']['path'])->toBe('/health')
        ->and($job['files']['compose.yaml'])->toContain('build: .', 'data:/data', '127.0.0.1:${PORT}:8787')
        ->and($job['files']['Dockerfile'])->toContain('60ce0d9d5a2f8b56d92c9594efed2cffd8364480', 'USER node')
        ->and($job['files'])->toHaveKeys(['runtime/server.mjs', 'runtime/database.mjs', 'runtime/queue.mjs', 'runtime/smtp.mjs', 'runtime/package-lock.json'])
        ->and($response->json('generated.0.value'))->toBe($job['env']['ADMIN_TOKEN']);
});

test('OrangePost requires an SMTP host before queuing a local installation', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'orangepost', 'service' => 'email',
    ])->assertUnprocessable()->assertJsonValidationErrors(['env.SMTP_HOST']);

    Http::assertNothingSent();
});

test('Stalwart 1 keeps its config and publishes the domain as its public URL', function () {
    [$workspace, $machine, $url] = templateMachine();
    $machine->forceFill(['daemon_version' => '0.1.1-pre.52'])->save();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'stalwart',
        'service' => 'mail',
        'domain' => 'mail.acme.io',
        'port' => 8080,
        'https' => false,
    ])->assertAccepted();

    $job = sentJob();
    $compose = $job['files']['compose.yaml'];

    expect($job['env']['STALWART_PUBLIC_URL'])->toBe('https://mail.acme.io')
        ->and($compose)->toContain('image: stalwartlabs/stalwart:v1')
        ->and($compose)->toContain('init: true')
        ->and($compose)->toContain('STALWART_PUBLIC_URL: ${STALWART_PUBLIC_URL}')
        ->and($compose)->toContain('stalwart-etc:/etc/stalwart')
        ->and($compose)->toContain('stalwart-data:/var/lib/stalwart')
        ->and($compose)->toContain('127.0.0.1:${PORT}:8080')
        ->and($compose)->not->toContain('/opt/stalwart')
        ->and($compose)->not->toContain('"443:443"');
});

test('Stalwart without a domain does not pass an empty public URL', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'stalwart',
        'service' => 'mail',
        'port' => 8080,
    ])->assertAccepted();

    $job = sentJob();

    expect($job['env'])->not->toHaveKey('STALWART_PUBLIC_URL')
        ->and($job['files']['compose.yaml'])->not->toContain('STALWART_PUBLIC_URL')
        ->and($job['files']['compose.yaml'])->toContain('stalwart-etc:/etc/stalwart');
});

test('a typed Stalwart public URL is kept', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'stalwart',
        'service' => 'mail',
        'domain' => 'mail.acme.io',
        'port' => 8080,
        'env' => ['STALWART_PUBLIC_URL' => 'https://mail.acme.io:8443'],
    ])->assertAccepted();

    expect(sentJob()['env']['STALWART_PUBLIC_URL'])->toBe('https://mail.acme.io:8443');
});

test('ChainOS takes its https domain as its address, and the tunnel address when it has none', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'chainos',
        'service' => 'flows',
        'domain' => 'flows.acme.io',
    ])->assertAccepted();

    $job = sentJob();
    $compose = $job['files']['compose.yaml'];

    expect($job['env']['APP_URL'])->toBe('https://flows.acme.io')
        ->and($job['env']['PORT'])->toBe('5690')
        ->and($job['health']['path'])->toBe('/api/auth/ok')
        ->and($compose)->toContain('image: ghcr.io/ahm0xc/chainos:latest')
        ->and($compose)->toContain('BETTER_AUTH_URL: ${APP_URL}')
        ->and($compose)->toContain('export BETTER_AUTH_URL="http://127.0.0.1:${PORT}"')
        ->and($compose)->toContain('127.0.0.1:${PORT}:5690')
        ->and($compose)->toContain('data:/data');
});

test('OpenBao keeps its data in raft on the 2.7 image, since OpenBao 2.7.0 has no file storage', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'openbao',
        'service' => 'openbao',
        'port' => 8200,
    ])->assertAccepted();

    $job = sentJob();
    $compose = $job['files']['compose.yaml'];
    $config = $job['files']['openbao.hcl'];

    expect($compose)->toContain('image: openbao/openbao:2.7')
        ->and($compose)->not->toContain(':latest')
        // The image makes /openbao/file and lets OpenBao write to it, so the volume stays there.
        ->and($compose)->toContain('data:/openbao/file')
        ->and($config)->toContain('storage "raft"')
        ->and($config)->toContain('path    = "/openbao/file/raft"')
        ->and($config)->toContain('node_id = "openbao"')
        ->and($config)->toContain('cluster_addr  = "http://127.0.0.1:8201"')
        ->and($config)->not->toContain('storage "file"');
});

test('Next-Identity Server runs its migrations before a pinned release, on https at its domain, with secrets it generates', function () {
    [$workspace, , $url] = templateMachine();

    $response = $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'next-identity-server',
        'service' => 'auth',
        'domain' => 'auth.example.com',
        'port' => 3000,
        'env' => [
            'EMAIL_FROM' => 'Auth <no-reply@example.com>',
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_USER' => 'mailer',
            'SMTP_PASSWORD' => 'smtp-secret',
        ],
    ])->assertAccepted();

    $job = sentJob();
    $compose = $job['files']['compose.yaml'];

    expect($compose)->toContain('image: ghcr.io/sajanv88/auth-server:v1.12.0')
        ->and($compose)->not->toContain(':latest')
        ->and($compose)->toContain('node packages/db/dist/migrate.mjs && exec node apps/auth-server/server.js')
        ->and($compose)->toContain('DATABASE_URL: postgres://auth@db:5432/auth')
        ->and($compose)->toContain('PGPASSWORD: ${DB_PASSWORD}')
        ->and($compose)->toContain('EMAIL_PROVIDER: smtp')
        ->and($compose)->toContain('127.0.0.1:${PORT}:3000')
        ->and($job['env']['APP_URL'])->toBe('https://auth.example.com')
        ->and($job['env']['SMTP_PORT'])->toBe('587')
        ->and($job['env']['AUTH_SECRET'])->toHaveLength(48)
        ->and($job['env']['DB_PASSWORD'])->toHaveLength(24)
        ->and($job['health']['path'])->toBe('/api/ready')
        ->and($job['domains'])->toBe(['auth.example.com'])
        ->and(collect($response->json('generated'))->pluck('value', 'key')->all())->toBe([
            'AUTH_SECRET' => $job['env']['AUTH_SECRET'],
            'DB_PASSWORD' => $job['env']['DB_PASSWORD'],
        ]);
});

test('Next-Identity Server takes a database password with URL characters, since it stays out of the URL', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'next-identity-server',
        'service' => 'auth',
        'domain' => 'auth.example.com',
        'port' => 3000,
        'env' => [
            'EMAIL_FROM' => 'Auth <no-reply@example.com>',
            'SMTP_HOST' => 'smtp.example.com',
            'SMTP_USER' => 'mailer',
            'SMTP_PASSWORD' => 'smtp-secret',
            'DB_PASSWORD' => 'p#ss/w@rd:x?y%z',
        ],
    ])->assertAccepted();

    $job = sentJob();

    expect($job['env']['DB_PASSWORD'])->toBe('p#ss/w@rd:x?y%z')
        ->and($job['files']['compose.yaml'])->not->toContain(':${DB_PASSWORD}@');
});

test('Next-Identity Server needs its SMTP settings, since it only sends email over SMTP', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'next-identity-server', 'service' => 'auth',
    ])->assertUnprocessable()->assertJsonValidationErrors(['env.EMAIL_FROM', 'env.SMTP_HOST', 'env.SMTP_USER', 'env.SMTP_PASSWORD']);

    Http::assertNothingSent();
});

test('Supabase gets its anon and service role keys signed with the JWT secret it generates', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, ['template' => 'supabase', 'service' => 'supabase'])->assertAccepted();

    $env = sentJob()['env'];
    $claims = function (string $jwt) use ($env): array {
        [$header, $payload, $signature] = explode('.', $jwt);
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "{$header}.{$payload}", $env['JWT_SECRET'], true)), '+/', '-_'), '=');
        expect(hash_equals($expected, $signature))->toBeTrue();

        return json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    };

    expect(strlen($env['JWT_SECRET']))->toBeGreaterThanOrEqual(32)
        ->and($claims($env['ANON_KEY']))->toMatchArray(['role' => 'anon', 'iss' => 'supabase'])
        ->and($claims($env['SERVICE_ROLE_KEY']))->toMatchArray(['role' => 'service_role'])
        ->and($claims($env['ANON_KEY'])['exp'])->toBeGreaterThan(now()->addYears(9)->timestamp);
});

test('Supabase passes Google, GitHub and Discord sign-in settings to the auth service, off when left blank', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'supabase',
        'service' => 'supabase',
        'env' => ['GITHUB_ENABLED' => 'true', 'GITHUB_CLIENT_ID' => 'gh-id', 'GITHUB_SECRET' => 'gh-secret'],
    ])->assertAccepted();

    $job = sentJob();
    $auth = Yaml::parse($job['files']['compose.yaml'])['services']['auth']['environment'];

    foreach (['GOOGLE', 'GITHUB', 'DISCORD'] as $provider) {
        // Defaults in the compose file, so an env file from before these settings still starts.
        expect($auth["GOTRUE_EXTERNAL_{$provider}_ENABLED"])->toBe("\${{$provider}_ENABLED:-false}")
            ->and($auth["GOTRUE_EXTERNAL_{$provider}_CLIENT_ID"])->toBe("\${{$provider}_CLIENT_ID:-}")
            ->and($auth["GOTRUE_EXTERNAL_{$provider}_SECRET"])->toBe("\${{$provider}_SECRET:-}")
            ->and($auth["GOTRUE_EXTERNAL_{$provider}_REDIRECT_URI"])->toBe('${SUPABASE_PUBLIC_URL}/auth/v1/callback');
    }

    expect($job['env'])->toMatchArray([
        'GITHUB_ENABLED' => 'true', 'GITHUB_CLIENT_ID' => 'gh-id', 'GITHUB_SECRET' => 'gh-secret',
        'GOOGLE_ENABLED' => 'false', 'GOOGLE_CLIENT_ID' => '', 'GOOGLE_SECRET' => '',
        'DISCORD_ENABLED' => 'false', 'DISCORD_CLIENT_ID' => '', 'DISCORD_SECRET' => '',
    ]);
});

test('Appwrite gets its console and API on the domain, with its own keys and health check', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'appwrite',
        'service' => 'appwrite',
        'domain' => 'appwrite.example.com',
    ])->assertAccepted();

    $job = sentJob();

    $compose = $job['files']['compose.yaml'];

    expect($job['compose_file'])->toBe('compose.yaml')
        ->and($job['domains'])->toBe(['appwrite.example.com'])
        ->and($job['health']['path'])->toBe('/v1/health/version')
        ->and($job['env']['_APP_DOMAIN'])->toBe('appwrite.example.com')
        ->and(strlen($job['env']['_APP_OPENSSL_KEY_V1']))->toBe(32)
        ->and(strlen($job['env']['_APP_EXECUTOR_SECRET']))->toBe(48)
        ->and($job['env']['_APP_DB_PASS'])->not->toBe($job['env']['_APP_DB_ROOT_PASS'])
        ->and($compose)->toContain('traefik.http.routers.appwrite_console')
        ->and($compose)->toContain('127.0.0.1:${PORT}:80')
        // The executor looks its own container up by hostname, so the name has to
        // match it. The port, not the project name, keeps it under 63 bytes.
        ->and($compose)->toContain("container_name: exc1-\${PORT}\n    hostname: exc1-\${PORT}")
        // Every fixed name is keyed off the project, so a second stack on the machine is separate.
        ->and($compose)->toContain('traefik.constraint-label-stack=${COMPOSE_PROJECT_NAME}')
        ->and($compose)->toContain('traefik.docker.network=${COMPOSE_PROJECT_NAME}_appwrite')
        ->and($compose)->toContain('name: ${COMPOSE_PROJECT_NAME}_runtimes')
        ->and($compose)->toContain('name: ${COMPOSE_PROJECT_NAME}_builds')
        ->and($compose)->not->toContain('traefik.constraint-label-stack=appwrite')
        // Abuse protection is Appwrite's rate limiting on auth, so it stays on.
        ->and($compose)->toContain('_APP_OPTIONS_ABUSE: enabled')
        // The panel's wildcard reaches one level under the domain, so functions
        // and sites sit at <id>.<domain> and not a level deeper.
        ->and($compose)->toContain('_APP_DOMAIN_FUNCTIONS: ${_APP_DOMAIN}')
        ->and($compose)->toContain('Host(`*.${_APP_DOMAIN}`)')
        // Build sidecars run on the runtimes network, so both the API and the
        // orchestrator they upload their artifacts to have to answer there.
        ->and(substr_count($compose, '      - runtimes'))->toBeGreaterThanOrEqual(2);
});

test('an install from the app installer is recorded with its app, for the admin Stats', function () {
    [$workspace, $machine, $url] = templateMachine();

    $response = $this->actingAs($workspace->owner)->postJson($url, ['template' => 'postgres', 'service' => 'main-db'])->assertAccepted();

    $install = AppInstall::query()->sole();
    expect($install->template)->toBe('postgres')
        ->and($install->workspace_id)->toBe($workspace->id)
        ->and($install->machine_id)->toBe($machine->id)
        ->and($install->daemon_job_id)->toBe($response->json('jobId'))
        ->and($install->source)->toBe('panel');
});

test('stacks publish to apps on the machine at its own Docker bridge, and the notes say where', function () {
    [$workspace, $machine, $url] = templateMachine();
    $machine->forceFill(['facts' => ['interfaces' => [
        ['name' => 'eth0', 'addresses' => ['203.0.113.7']],
        ['name' => 'docker0', 'addresses' => ['172.18.0.1/16', 'fe80::1']],
    ]]])->save();

    $response = $this->actingAs($workspace->owner)->postJson($url, ['template' => 'postgres', 'service' => 'main-db'])->assertAccepted();

    expect(sentJob()['files']['compose.yaml'])->toContain('"${DOCKER_BRIDGE}:${PORT}:5432"')
        ->and(sentJob()['env']['DOCKER_BRIDGE'])->toBe('172.18.0.1')
        ->and($response->json('notes'))->toContain('connect through 172.18.0.1 instead of 127.0.0.1');

    $this->actingAs($workspace->owner)->get($workspace->url().'/machines/'.$machine->id)
        ->assertInertia(fn ($page) => $page->missing('templates')->loadDeferredProps(fn ($page) => $page->where('templates', fn ($templates) => str_contains(
            (string) collect($templates)->firstWhere('slug', 'postgres')['notes'], '172.18.0.1'
        ))));

    $machine->forceFill(['facts' => []])->save();
    Http::fake(['127.0.0.1:8090/*' => Http::response(['queued' => true], 202)]);
    $this->actingAs($workspace->owner)->postJson($url, ['template' => 'postgres', 'service' => 'other-db'])->assertAccepted();
    expect(json_decode(collect(Http::recorded())->last()[0]->body(), true)['command']['job']['env']['DOCKER_BRIDGE'])->toBe('172.17.0.1');
});

test('on a local test node a web service opens through its Caddy, with no tunnel', function () {
    [$workspace, $machine, $url] = templateMachine();
    config()->set('daemon.local_node_port', '8088');
    $machine->update(['ip_address' => '127.0.0.1']);

    $this->actingAs($workspace->owner)->postJson($url, ['template' => 'wordpress', 'service' => 'blog'])
        ->assertAccepted()
        ->assertJson([
            'url' => 'http://8080.localhost:8088',
            'tunnel' => null,
        ]);

    expect(sentJob()['env']['WP_URL'])->toBe('http://8080.localhost:8088');
});

test('a real machine on 127.0.0.1 gets no local address unless the local node port is set', function () {
    config()->set('daemon.local_node_port', null);
    $machine = Machine::factory()->create(['ip_address' => '127.0.0.1']);

    expect($machine->localAddress(3000))->toBeNull();

    config()->set('daemon.local_node_port', '8088');
    expect($machine->localAddress(3000))->toBe('http://3000.localhost:8088');

    $machine->ip_address = '203.0.113.7';
    expect($machine->localAddress(3000))->toBeNull();
});

test('WordPress installs itself with an admin account at its domain', function () {
    [$workspace, , $url] = templateMachine();

    $response = $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'wordpress',
        'service' => 'blog',
        'domain' => 'blog.example.com',
        'env' => ['WP_TITLE' => 'Field notes'],
    ])->assertAccepted();

    $job = sentJob();

    expect($job['domains'])->toBe(['blog.example.com'])
        ->and($job['env']['WP_URL'])->toBe('https://blog.example.com')
        ->and($job['env']['WP_TITLE'])->toBe('Field notes')
        ->and($job['env']['WP_ADMIN_USER'])->toBe('admin')
        ->and(strlen($job['env']['WP_ADMIN_PASSWORD']))->toBe(20)
        ->and($job['files']['compose.yaml'])->toContain('wp_install(');

    expect(array_column($response->json('generated'), 'key'))->toContain('WP_ADMIN_PASSWORD', 'DB_PASSWORD');
});

test('an app template builds the repository with our Dockerfile behind a domain', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'laravel',
        'service' => 'shop',
        'repo' => 'https://github.com/example/shop.git',
        'commit' => str_repeat('b', 40),
        'domain' => 'shop.example.com',
        'env' => ['DB_CONNECTION' => 'pgsql'],
        'extra_env' => "MAIL_MAILER=log\n# comments are skipped",
    ])->assertAccepted();

    $job = sentJob();

    expect($job['repo'])->toBe('https://github.com/example/shop.git')
        ->and($job['dockerfile'])->toBe('.serveros/Dockerfile')
        ->and($job['files'])->toHaveKey('.serveros/Dockerfile')
        ->and($job['port'])->toBe(8080)
        ->and($job['health']['path'])->toBe('/up')
        ->and($job['domains'])->toBe(['shop.example.com'])
        ->and($job['env']['APP_URL'])->toBe('https://shop.example.com')
        ->and($job['env']['APP_KEY'])->toStartWith('base64:')
        ->and($job['env']['DB_CONNECTION'])->toBe('pgsql')
        ->and($job['env']['MAIL_MAILER'])->toBe('log');
});

test('a Discord bot builds from its repository with the token, and no web page or domain to check', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'discord-js',
        'service' => 'bot',
        'repo' => 'https://github.com/example/bot.git',
        'commit' => str_repeat('e', 40),
        'domain' => 'bot.example.com',
        'env' => ['DISCORD_TOKEN' => 'secret-token'],
    ])->assertAccepted();

    $job = sentJob();

    expect($job['dockerfile'])->toBe('.serveros/Dockerfile')
        ->and($job['health'])->toBeNull()
        ->and($job['domains'])->toBe([])
        ->and($job['env']['DISCORD_TOKEN'])->toBe('secret-token')
        ->and($job['env']['START_COMMAND'])->toBe('npm start');
});

test('a Discord bot needs its token', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'discord-py',
        'service' => 'bot',
        'repo' => 'https://github.com/example/bot.git',
        'commit' => str_repeat('e', 40),
    ])->assertUnprocessable()->assertJsonValidationErrors('env.DISCORD_TOKEN');
});

test('public build variables reach the build, secrets stay at runtime only', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'nextjs',
        'service' => 'web',
        'repo' => 'https://github.com/example/web.git',
        'commit' => str_repeat('d', 40),
        'extra_env' => "NEXT_PUBLIC_API_URL=https://api.example.com\nNEXT_PUBLIC_NAME=Say \"hi\"\nDATABASE_URL=postgres://secret@db/app",
    ])->assertAccepted();

    $job = sentJob();
    $build = $job['files']['.env.production.local'] ?? '';

    expect($build)->toContain('NEXT_PUBLIC_API_URL="https://api.example.com"')
        ->toContain('NEXT_PUBLIC_NAME="Say \\"hi\\""')
        ->not->toContain('DATABASE_URL')
        ->and($job['env']['DATABASE_URL'])->toBe('postgres://secret@db/app');
});

test('an app template without a commit deploys the default branch’s latest, a branch takes its own, and it says which', function () {
    [$workspace, , $url] = templateMachine();
    config()->set('services.github.token', null);
    Http::fake([
        'api.github.com/repos/example/shop' => Http::response(['default_branch' => 'main']),
        'api.github.com/repos/example/shop/commits/main' => Http::response(['sha' => str_repeat('d', 40)]),
        'api.github.com/repos/example/shop/commits/develop' => Http::response(['sha' => str_repeat('e', 40)]),
    ]);
    $payload = ['template' => 'laravel', 'service' => 'shop', 'repo' => 'https://github.com/example/shop.git'];

    $this->actingAs($workspace->owner)->postJson($url, $payload)->assertAccepted()->assertJsonPath('commit', str_repeat('d', 40));
    expect(sentJob()['commit'])->toBe(str_repeat('d', 40));

    $this->actingAs($workspace->owner)->postJson($url, [...$payload, 'service' => 'shop-develop', 'commit' => 'develop'])
        ->assertAccepted()->assertJsonPath('commit', str_repeat('e', 40));
    expect(collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($request) => str_ends_with($request->url(), '/commands'))->last()['command']['job']['commit'])
        ->toBe(str_repeat('e', 40));
});

test('refs from other Git hosts stop at 8 MB, whatever the status', function () {
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.215.14'];
        }
    });
    // Like curl, the cap aborts the download once the response has started.
    $status = 200;
    Http::fake(function ($request, array $options) use (&$status) {
        try {
            $options['progress'](9 * 1024 * 1024, 1024, 0, 0);
        } catch (Throwable $e) {
            return Create::rejectionFor(new ResponseException('aborted', $request->toPsrRequest(), new Psr7Response($status), $e));
        }

        return Http::response('');
    });

    foreach ([200, 404] as $status) {
        expect(fn () => app(RefResolver::class)->resolve('https://git.example.org/acme/app.git', 'main'))
            ->toThrow(ToolError::class, 'too many branches and tags');
    }
});

test('app templates need a repository, and game servers need the EULA accepted', function () {
    [$workspace, , $url] = templateMachine();
    $owner = $workspace->owner;

    $this->actingAs($owner)->postJson($url, ['template' => 'laravel', 'service' => 'shop'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['repo'])
        ->assertJsonMissingValidationErrors(['commit']);

    $this->actingAs($owner)->postJson($url, ['template' => 'minecraft-java', 'service' => 'survival'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['env.EULA']);

    $this->actingAs($owner)->postJson($url, ['template' => 'nope', 'service' => 'x'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['template']);

    $this->actingAs($owner)->postJson($url, ['template' => 'node', 'service' => 'x', 'repo' => 'https://github.com/a/b.git', 'commit' => str_repeat('c', 40), 'extra_env' => 'not a pair'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['extra_env']);

    Http::assertNotSent(fn (GatewayRequest $request) => str_ends_with($request->url(), '/commands'));

    $this->actingAs($owner)->postJson($url, ['template' => 'minecraft-java', 'service' => 'survival', 'env' => ['EULA' => 'true']])
        ->assertAccepted();

    expect(sentJob()['env']['EULA'])->toBe('TRUE');
});

test('viewers cannot deploy templates', function () {
    [$workspace, , $url] = templateMachine();
    $viewer = User::factory()->create();
    $workspace->members()->attach($viewer, ['role' => 'viewer']);

    $this->actingAs($viewer)->postJson($url, ['template' => 'redis', 'service' => 'cache'])
        ->assertForbidden();
});

test('without a domain a web service has no public URL, only its local address and a tunnel', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, ['template' => 'umami', 'service' => 'stats'])
        ->assertAccepted()
        ->assertJson([
            'url' => null,
            'localUrl' => 'http://127.0.0.1:3000',
            'tunnel' => 'ssh -N -L 3000:127.0.0.1:3000 root@203.0.113.7',
        ]);
});

test('a machine without Docker is told how to install it instead of queueing a deploy that fails', function () {
    [$workspace, $machine, $url] = templateMachine();
    $machine->forceFill(['inventory' => ['services' => [['key' => 'systemd:nginx.service']]], 'facts' => ['os' => 'Ubuntu']])->save();

    $this->actingAs($workspace->owner)->postJson($url, ['template' => 'redis', 'service' => 'cache'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.form.0', fn (string $message) => str_contains($message, 'get.docker.com'));

    $machine->forceFill(['facts' => ['os' => 'Ubuntu', 'docker_version' => '27.3.1']])->save();
    $this->actingAs($workspace->owner)->postJson($url, ['template' => 'redis', 'service' => 'cache'])->assertAccepted();
});

test('a pasted URL in the domain box becomes its host', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'nextjs',
        'service' => 'web',
        'repo' => 'https://github.com/example/web.git',
        'commit' => str_repeat('e', 40),
        'domain' => 'https://Unemployment66.com/',
    ])->assertAccepted();

    expect(sentJob()['domains'])->toBe(['unemployment66.com']);
});

test('a template with a slow first start gives its health check longer', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'open-webui',
        'service' => 'chat',
    ])->assertAccepted();

    expect(sentJob()['health'])->toMatchArray(['path' => '/health', 'retries' => 20]);
});

test('the deploy dialog learns which names and ports are taken, so a second database gets its own', function () {
    [$workspace, $machine, $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, ['template' => 'postgres', 'service' => 'postgres'])->assertAccepted();
    $machine->forceFill(['inventory' => [
        'services' => [
            ['key' => 'docker:abc', 'name' => 'serveros-postgres-postgres-1', 'details' => ['compose_project' => 'serveros-postgres']],
            ['key' => 'docker:def', 'name' => '/serveros-shop-0123456789ab', 'details' => []],
            ['key' => 'systemd:nginx.service', 'name' => 'nginx'],
        ],
        'listeners' => [['address' => '0.0.0.0', 'port' => 80, 'proto' => 'tcp'], ['address' => '127.0.0.1', 'port' => 5432, 'proto' => 'tcp']],
    ]])->save();

    $this->actingAs($workspace->owner)->getJson($url.'/taken')
        ->assertOk()
        ->assertExactJson(['services' => ['postgres', 'shop'], 'ports' => [80, 5432], 'proxy' => null, 'canChooseProxy' => false, 'canUseExternalProxy' => false, 'canChooseHttps' => false, 'freeAddress' => '203-0-113-7.sslip.io',
            'canDeployBuild' => false, 'canInspect' => false, 'docker' => ['installed' => true, 'canInstall' => false], 'domains' => [], 'machines' => [
                ['id' => $machine->id, 'name' => $machine->name, 'provider' => $machine->provider, 'online' => true, 'canDeployBuild' => false],
            ]]);

    $this->actingAs(User::factory()->create())->getJson($url.'/taken')->assertForbidden();
});

test('the deploy dialog can install a template that ships its own Compose file, sending the fields it leaves empty as null', function () {
    [$workspace, , $url] = templateMachine();

    // What DeployServiceDialog posts for Excalidraw: every field the
    // template doesn't use comes through as null, not missing.
    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'excalidraw',
        'service' => 'excalidraw',
        'port' => 8085,
        'repo' => null,
        'commit' => null,
        'health_path' => null,
        'compose_file' => null,
        'domain' => null,
        'proxy' => null,
    ])->assertAccepted();

    expect(sentJob()['compose_file'])->toBe('compose.yaml');
});

test('a template that doesn\'t run a Compose file from the repository still turns down a compose_file', function () {
    [$workspace, , $url] = templateMachine();

    $this->actingAs($workspace->owner)->postJson($url, [
        'template' => 'excalidraw',
        'service' => 'excalidraw',
        'compose_file' => 'docker/compose.yaml',
    ])->assertUnprocessable()->assertJsonValidationErrors('compose_file');
});

test('Laravel Rust and Laravel Go apps are told apart from plain Rust and Go', function () {
    $detector = app(RepositoryDetector::class);

    $rust = $detector->match(['Cargo.toml', 'package.json'], [
        'Cargo.toml' => "[package]\nname = \"example-app\"\n\n[dependencies]\nlaravel-rust = { version = \"0.1\", features = [\"database-postgres\"] }\ntokio = \"1\"\n",
    ]);
    $go = $detector->match(['go.mod', 'package.json'], [
        'go.mod' => "module app\n\ngo 1.27\n\nrequire go.laravel.com v0.1.1\n",
    ]);

    expect($rust)->toMatchArray(['template' => 'laravel-rust', 'framework' => 'Laravel Rust', 'type' => RepositoryDetector::TYPE_WEB])
        ->and($go)->toMatchArray(['template' => 'laravel-go', 'framework' => 'Laravel Go', 'type' => RepositoryDetector::TYPE_WEB])
        ->and($detector->match(['Cargo.toml'], ['Cargo.toml' => "[dependencies]\naxum = \"0.8\"\n"])['template'])->toBe('rust')
        ->and($detector->match(['go.mod'], ['go.mod' => "module shop\n\ngo 1.23\n"])['template'])->toBe('go');

    foreach (['laravel-rust', 'laravel-go'] as $slug) {
        $template = app(ServiceTemplateCatalog::class)->find($slug);

        expect($template->port)->toBe(8000)
            ->and($template->health)->toBe('/up')
            ->and(array_column($template->env, 'key'))->toContain('APP_KEY', 'APP_URL', 'DATABASE_URL')
            ->and($template->files['.serveros/Dockerfile'])->toContain('SERVER_HOST=0.0.0.0', 'migrate --force');
    }
});

test('Cloudflare setup copy belongs to its template and is optional for other apps', function () {
    $data = require resource_path('service-templates/orangepost.php');
    $data['name'] = 'Another app';
    $data['cloudflare_notes'] = 'Deploy Another app with its own bindings.';
    $data['setup_warnings'] = ['This app needs its own public domain.'];
    $template = ServiceTemplate::fromArray('another-app', $data);
    expect($template->toPageProps())
        ->cloudflareNotes->toBe('Deploy Another app with its own bindings.')
        ->setupWarnings->toBe(['This app needs its own public domain.']);
    expect(ListTemplates::full($template))
        ->cloudflareNotes->toBe($template->cloudflareNotes)
        ->setupWarnings->toBe($template->setupWarnings);
    unset($data['cloudflare_notes'], $data['setup_warnings']);
    expect(ServiceTemplate::fromArray('plain-app', $data)->toPageProps())
        ->cloudflareNotes->toBeNull()->setupWarnings->toBe([]);
});

test('both OrangePost deployment destinations use the same immutable upstream revision', function () {
    $data = require resource_path('service-templates/orangepost.php');
    preg_match('#orangepost/tar.gz/([a-f0-9]{40})#', $data['files']['Dockerfile'], $revision);
    expect($data['cloudflare_url'])->toEndWith('/tree/'.$revision[1]);
});
