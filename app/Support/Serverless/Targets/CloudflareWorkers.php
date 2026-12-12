<?php

namespace App\Support\Serverless\Targets;

use App\Models\Integration;
use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;
use App\Models\ServerlessDomain;
use App\Support\Integrations\Cloudflare\CloudflareClient;
use App\Support\Integrations\Cloudflare\CloudflareProvider;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Serverless\BuildPlan;
use App\Support\Serverless\ServerlessFailed;

/**
 * Next.js (through OpenNext's Cloudflare adapter) and static sites (a Worker
 * with only static assets) on Cloudflare Workers. The build runs wrangler,
 * which uploads a new version and makes it live; the panel then only notes
 * the version. Rolling back points the Worker's deployment at an earlier
 * version, and custom domains are Workers custom domains (Cloudflare makes
 * the DNS record and the certificate).
 */
final class CloudflareWorkers implements Target
{
    public function taken(ServerlessApp $app): ?string
    {
        $integration = $this->integration($app);
        try {
            $this->client($integration)->get($this->scriptPath($app, $integration).'/settings');
        } catch (IntegrationFailed $e) {
            if ($e->reason === IntegrationFailed::NOT_FOUND) {
                return null;
            }
            throw new ServerlessFailed($e->getMessage());
        }

        return __('This Cloudflare account already has a Worker called :name. Pick another name, so it isn’t replaced.', ['name' => $app->slug]);
    }

    public function prepare(ServerlessApp $app, ServerlessDeployment $deployment): BuildPlan
    {
        $integration = $this->integration($app);
        $accountId = $this->accountId($integration);
        $app->remember(['account_id' => $accountId, 'script' => $app->slug]);

        $secrets = ['CLOUDFLARE_API_TOKEN' => $integration->credential('token')];
        $env = [
            'CLOUDFLARE_ACCOUNT_ID' => $accountId,
            'SERVEROS_SCRIPT' => $app->slug,
            'WRANGLER_SEND_METRICS' => 'false',
            'WRANGLER_OUTPUT_FILE_PATH' => '/work/out/wrangler.ndjson',
            'SERVEROS_COMPATIBILITY_DATE' => (string) config('serverless.compatibility_date'),
        ];
        $builder = config('serverless.endpoints.cloudflare_builder') ?: config('serverless.endpoints.cloudflare');
        if (is_string($builder) && $builder !== '') {
            $env['CLOUDFLARE_API_BASE_URL'] = $builder;
        }

        return new BuildPlan(
            deploy: self::deployStep($app),
            secrets: $secrets,
            env: $env,
        );
    }

    public function activate(ServerlessApp $app, ServerlessDeployment $deployment, array $output, bool $live = true): void
    {
        $version = is_string($output['version_id'] ?? null) ? $output['version_id'] : null;
        if ($version === null) {
            throw new ServerlessFailed(__('wrangler finished without saying which version it uploaded, so ServerOS can’t tell what’s live.'));
        }
        $url = is_string($output['url'] ?? null) && str_starts_with($output['url'], 'https://') ? $output['url'] : $this->workersDevUrl($app);
        $deployment->forceFill(['version' => $version])->save();
        // wrangler made it live as it uploaded; a newer deploy that went live first goes back on top.
        $newer = $app->liveDeployment;
        if (! $live && $newer !== null && $newer->version !== null) {
            $this->rollback($app, $newer);
            $deployment->note(__('Cloudflare has version :version. Deploy #:number stays live.', ['version' => $version, 'number' => $newer->number]));

            return;
        }
        $deployment->note(__('Cloudflare made version :version live.', ['version' => $version]));
        if ($url !== null) {
            $app->forceFill(['url' => $url])->save();
        }
    }

    public function rollback(ServerlessApp $app, ServerlessDeployment $to): void
    {
        $integration = $this->integration($app);
        if ($to->version === null) {
            throw new ServerlessFailed(__('Deploy #:number has no Worker version to go back to.', ['number' => $to->number]));
        }
        $this->call(fn () => $this->client($integration)->post($this->scriptPath($app, $integration).'/deployments', [
            'strategy' => 'percentage',
            'versions' => [['version_id' => $to->version, 'percentage' => 100]],
            'annotations' => ['workers/message' => 'ServerOS: back to deploy #'.$to->number],
        ]));
    }

    public function addDomain(ServerlessApp $app, ServerlessDomain $domain): void
    {
        $integration = $this->integration($app);
        $zone = $this->zoneFor($integration, $domain->hostname);
        if ($zone === null) {
            $domain->forceFill(['state' => ServerlessDomain::FAILED, 'error' => __('None of this Cloudflare account’s zones covers :host. Add its zone to the account first, or use a name in a zone that’s there.', ['host' => $domain->hostname])])->save();

            return;
        }
        $made = $this->call(fn () => $this->client($integration)->put('accounts/'.$this->accountId($integration).'/workers/domains', [
            'environment' => 'production',
            'hostname' => $domain->hostname,
            'service' => $app->slug,
            'zone_id' => $zone,
        ]));
        $domain->forceFill([
            'state' => ServerlessDomain::ACTIVE,
            'external_id' => is_string($made['result']['id'] ?? null) ? $made['result']['id'] : null,
            'records' => [],
            'error' => null,
            'checked_at' => now(),
        ])->save();
    }

    public function checkDomains(ServerlessApp $app): void
    {
        // Workers custom domains are live once added; Cloudflare issues the certificate itself.
    }

    public function removeDomain(ServerlessApp $app, ServerlessDomain $domain): void
    {
        if ($domain->external_id === null) {
            return;
        }
        $integration = $this->integration($app);
        try {
            $this->client($integration)->delete('accounts/'.$this->accountId($integration).'/workers/domains/'.$domain->external_id);
        } catch (IntegrationFailed $e) {
            if ($e->reason !== IntegrationFailed::NOT_FOUND) {
                throw new ServerlessFailed($e->getMessage());
            }
        }
    }

    public function destroy(ServerlessApp $app): bool
    {
        if ($app->resource('script') === null) {
            return true;
        }
        $integration = $this->integration($app);
        try {
            $this->client($integration)->delete($this->scriptPath($app, $integration).'?force=true');
        } catch (IntegrationFailed $e) {
            if ($e->reason !== IntegrationFailed::NOT_FOUND) {
                throw new ServerlessFailed($e->getMessage());
            }
        }

        return true;
    }

    /**
     * The versions Cloudflare still has for the Worker, newest first.
     *
     * @return list<array{id: string, number: int|null, created_on: string|null}>
     */
    public function versions(ServerlessApp $app): array
    {
        $integration = $this->integration($app);
        $body = $this->call(fn () => $this->client($integration)->get($this->scriptPath($app, $integration).'/versions'));
        $out = [];
        foreach ((array) ($body['result']['items'] ?? $body['result'] ?? []) as $version) {
            if (is_array($version) && is_string($version['id'] ?? null)) {
                $out[] = [
                    'id' => $version['id'],
                    'number' => is_int($version['number'] ?? null) ? $version['number'] : null,
                    'created_on' => is_string($version['metadata']['created_on'] ?? null) ? $version['metadata']['created_on'] : null,
                ];
            }
        }

        return $out;
    }

    private function integration(ServerlessApp $app): Integration
    {
        $integration = $app->integration;
        if ($integration === null || $integration->provider !== 'cloudflare') {
            throw new ServerlessFailed(__('The Cloudflare account this app deploys to isn’t connected any more. Connect it again under Integrations, then pick it in the app’s settings.'));
        }

        return $integration;
    }

    private function accountId(Integration $integration): string
    {
        $id = $this->call(fn () => app(CloudflareProvider::class)->accountId($integration));
        if (! is_string($id)) {
            throw new ServerlessFailed(__('This Cloudflare token can’t see any account to put Workers in. Give it Account › Workers Scripts › Edit.'));
        }

        return $id;
    }

    private function client(Integration $integration): CloudflareClient
    {
        return app(CloudflareProvider::class)->client($integration);
    }

    private function scriptPath(ServerlessApp $app, Integration $integration): string
    {
        return 'accounts/'.$this->accountId($integration).'/workers/scripts/'.rawurlencode($app->resource('script') ?? $app->slug);
    }

    private function workersDevUrl(ServerlessApp $app): ?string
    {
        $integration = $this->integration($app);
        try {
            $subdomain = $this->client($integration)->get('accounts/'.$this->accountId($integration).'/workers/subdomain')['result']['subdomain'] ?? null;
        } catch (IntegrationFailed) {
            return null;
        }

        return is_string($subdomain) && $subdomain !== '' ? 'https://'.$app->slug.'.'.$subdomain.'.workers.dev' : null;
    }

    /** The id of the account's zone that covers a host name, if any. */
    private function zoneFor(Integration $integration, string $hostname): ?string
    {
        $labels = explode('.', strtolower($hostname));
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $name = implode('.', array_slice($labels, $i));
            $zones = $this->call(fn () => $this->client($integration)->get('zones', ['name' => $name]))['result'] ?? [];
            foreach ((array) $zones as $zone) {
                if (is_array($zone) && is_string($zone['id'] ?? null) && strtolower((string) ($zone['name'] ?? '')) === $name) {
                    return $zone['id'];
                }
            }
        }

        return null;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function call(callable $call): mixed
    {
        try {
            return $call();
        } catch (IntegrationFailed $e) {
            throw new ServerlessFailed($e->getMessage(), $e->reason, $e->status);
        }
    }

    /** The build's last step: wrangler uploads the new version and makes it live. */
    public static function deployStep(ServerlessApp $app): string
    {
        return $app->framework === ServerlessApp::NEXTJS ? self::nextScript($app) : self::staticScript();
    }

    private static function nextScript(ServerlessApp $app): string
    {
        $adapter = (string) config('serverless.tools.opennext_cloudflare');
        $wrangler = (string) config('serverless.tools.wrangler');
        $vars = self::varFlags($app);
        // OpenNext runs the app's build script itself; a build command of the app's own runs first instead.
        $custom = $app->build_command !== null && trim($app->build_command) !== '' ? trim($app->build_command) : null;
        $build = $custom === null
            ? "say \"Building with OpenNext\"\nnpx opennextjs-cloudflare build"
            : "say \"Building\"\n{$custom}\nsay \"Building with OpenNext\"\nnpx opennextjs-cloudflare build --skipNextBuild";

        return <<<SH
say "Adding OpenNext's Cloudflare adapter"
add_dev '{$adapter}' '{$wrangler}'
if [ ! -f open-next.config.ts ] && [ ! -f open-next.config.mjs ] && [ ! -f open-next.config.js ]; then
  cat > open-next.config.ts <<'SERVEROS_EOF'
import { defineCloudflareConfig } from "@opennextjs/cloudflare";
export default defineCloudflareConfig();
SERVEROS_EOF
fi
if [ ! -f wrangler.jsonc ] && [ ! -f wrangler.json ] && [ ! -f wrangler.toml ]; then
  cat > wrangler.jsonc <<SERVEROS_EOF
{
  "name": "\$SERVEROS_SCRIPT",
  "main": ".open-next/worker.js",
  "compatibility_date": "\$SERVEROS_COMPATIBILITY_DATE",
  "compatibility_flags": ["nodejs_compat", "global_fetch_strictly_public"],
  "assets": { "directory": ".open-next/assets", "binding": "ASSETS" },
  "services": [{ "binding": "WORKER_SELF_REFERENCE", "service": "\$SERVEROS_SCRIPT" }],
  "workers_dev": true
}
SERVEROS_EOF
fi
{$build}
say "Deploying to Cloudflare Workers"
npx wrangler deploy --name "\$SERVEROS_SCRIPT"{$vars}
SH."\n".self::resultFunction();
    }

    private static function staticScript(): string
    {
        $wrangler = (string) config('serverless.tools.wrangler');

        return <<<SH
OUTPUT=\$(find_output)
[ -n "\$OUTPUT" ] || fail "There's no index.html in dist, build, out, _site or public. Set the output folder in the app's settings."
[ -d "\$OUTPUT" ] || fail "The output folder \$OUTPUT isn't there after the build."
say "Deploying \$OUTPUT to Cloudflare"
if [ "\${SERVEROS_SPA:-0}" = 1 ]; then NOT_FOUND=single-page-application; else NOT_FOUND=404-page; fi
cat > /work/out/wrangler.jsonc <<SERVEROS_EOF
{
  "name": "\$SERVEROS_SCRIPT",
  "compatibility_date": "\$SERVEROS_COMPATIBILITY_DATE",
  "assets": { "directory": "\$(cd "\$OUTPUT" && pwd)", "not_found_handling": "\$NOT_FOUND", "html_handling": "auto-trailing-slash" },
  "workers_dev": true
}
SERVEROS_EOF
npx --yes '{$wrangler}' deploy --config /work/out/wrangler.jsonc
SH."\n".self::resultFunction();
    }

    /** wrangler's own record of the deploy, turned into result.json. */
    private static function resultFunction(): string
    {
        return <<<'SH'
node -e '
const fs = require("fs");
const lines = fs.existsSync("/work/out/wrangler.ndjson") ? fs.readFileSync("/work/out/wrangler.ndjson", "utf8").split("\n").filter(Boolean) : [];
const deploys = lines.map((l) => { try { return JSON.parse(l); } catch { return null; } }).filter((e) => e && e.type === "deploy");
const last = deploys[deploys.length - 1] || {};
fs.writeFileSync("/work/out/result.json", JSON.stringify({ provider: "cloudflare", version_id: last.version_id || null, url: (last.targets || []).find((t) => t.startsWith("https://")) || null }));
console.log(last.version_id ? "Version " + last.version_id : "wrangler did not report a version");
'
SH;
    }

    /** --var flags for the app's settings: read from the build's own environment, so no value is in this script. */
    private static function varFlags(ServerlessApp $app): string
    {
        $flags = '';
        foreach (array_keys($app->settings()) as $name) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1) {
                $flags .= ' --var "'.$name.':$'.$name.'"';
            }
        }

        return $flags;
    }
}
