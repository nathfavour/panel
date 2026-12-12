<?php

namespace App\Support\Serverless;

use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;

/**
 * The shell a serverless build runs on the machine, in a fresh container
 * from the app's Node.js image, in the app's folder of the checkout: it
 * installs with the repository's own package manager, builds, and runs the
 * target's deploy step. Nothing secret is written here: tokens, upload
 * forms and the app's own settings reach it as the job's settings, which
 * the machine keeps out of the log. Plain values (the Worker's name, the
 * output folder) are exported here instead, so the log can show them.
 */
final class BuildScript
{
    /** Where the build hands back what it made (the daemon reads result.json from here). */
    public const string OUT = '/work/out';

    public static function for(ServerlessApp $app, ServerlessDeployment $deployment, BuildPlan $plan): string
    {
        $exports = [];
        foreach ([...self::env($app, $deployment), ...$plan->env] as $name => $value) {
            $exports[] = 'export '.$name.'='.escapeshellarg($value);
        }
        $lines = [
            '# ServerOS serverless build: '.ServerlessApp::labelFor($app->framework, $app->provider).', deploy #'.$deployment->number,
            'set -eu',
            ...$exports,
            self::prelude(),
            self::helper('upload.mjs'),
            self::helper('zip.mjs'),
            self::helper('lambda.mjs'),
            'say "Node.js $(node --version) in $(pwd)"',
        ];

        if ($app->install_command !== null && trim($app->install_command) !== '') {
            $lines[] = 'say "Installing dependencies"';
            $lines[] = $app->install_command;
        } else {
            $lines[] = 'if [ -f package.json ] || [ -f "$LOCK_DIR/package.json" ]; then install_dependencies; else say "No package.json, so nothing to install"; fi';
        }

        $lines[] = self::build($app);
        $lines[] = $plan->deploy;
        $lines[] = 'say "Build and upload finished"';

        return implode("\n", $lines)."\n";
    }

    /**
     * Settings every build gets that aren't secret.
     *
     * @return array<string, string>
     */
    public static function env(ServerlessApp $app, ServerlessDeployment $deployment): array
    {
        return [
            'SERVEROS_APP' => $app->slug,
            'SERVEROS_DEPLOY' => (string) $deployment->number,
            'SERVEROS_OUTPUT_DIR' => (string) $app->output_dir,
            'SERVEROS_SPA' => $app->spa ? '1' : '0',
            'NEXT_TELEMETRY_DISABLED' => '1',
            'ASTRO_TELEMETRY_DISABLED' => '1',
            'NUXT_TELEMETRY_DISABLED' => '1',
            'npm_config_cache' => '/cache/npm',
            'npm_config_update_notifier' => 'false',
            'YARN_CACHE_FOLDER' => '/cache/yarn',
            'BUN_INSTALL_CACHE_DIR' => '/cache/bun',
            'COREPACK_ENABLE_DOWNLOAD_PROMPT' => '0',
        ];
    }

    private static function build(ServerlessApp $app): string
    {
        $custom = $app->build_command !== null && trim($app->build_command) !== '' ? $app->build_command : null;

        // OpenNext runs the app's own build itself.
        if ($app->framework === ServerlessApp::NEXTJS && $app->provider === ServerlessApp::CLOUDFLARE) {
            return '';
        }

        $run = $custom ?? 'run_script build';
        if ($app->framework === ServerlessApp::NEXTJS) {
            return implode("\n", [
                'say "Building Next.js as a standalone server"',
                'restore_next_cache',
                // Next.js makes .next/standalone with this set, whatever next.config says.
                'export NEXT_PRIVATE_STANDALONE=true',
                $run,
                'save_next_cache',
            ]);
        }

        return $custom !== null
            ? "say \"Building\"\n".$custom
            : 'if has_script build; then say "Building"; run_script build; else say "No build script, so the files are deployed as they are"; fi';
    }

    private static function helper(string $name): string
    {
        $source = (string) file_get_contents(resource_path('serverless/'.$name));

        return "mkdir -p /tmp/serveros\ncat > /tmp/serveros/{$name} <<'SERVEROS_EOF'\n".rtrim($source)."\nSERVEROS_EOF";
    }

    private static function prelude(): string
    {
        return <<<'SH'
say() { printf '\n==> %s\n' "$*"; }
fail() { printf '\n==> %s\n' "$*" >&2; exit 1; }
mkdir -p /cache /work/out

# The package manager is the one the lockfile is for, found here or in the
# repository's root (an app in a monorepo).
LOCK_DIR=$(pwd)
for dir in "$(pwd)" /work/repo; do
  if [ -f "$dir/pnpm-lock.yaml" ] || [ -f "$dir/yarn.lock" ] || [ -f "$dir/bun.lockb" ] || [ -f "$dir/bun.lock" ] || [ -f "$dir/package-lock.json" ]; then LOCK_DIR=$dir; break; fi
done
PM=npm
if [ -f "$LOCK_DIR/pnpm-lock.yaml" ]; then PM=pnpm
elif [ -f "$LOCK_DIR/yarn.lock" ]; then PM=yarn
elif [ -f "$LOCK_DIR/bun.lockb" ] || [ -f "$LOCK_DIR/bun.lock" ]; then PM=bun
fi
case "$PM" in
  pnpm|yarn) corepack enable >/dev/null 2>&1 || npm install -g "$PM" >/dev/null 2>&1 ;;
  bun) command -v bun >/dev/null 2>&1 || npm install -g bun >/dev/null 2>&1 ;;
esac

install_dependencies() {
  say "Installing dependencies with $PM"
  ( cd "$LOCK_DIR"
    case "$PM" in
      pnpm) pnpm config set store-dir /cache/pnpm >/dev/null; pnpm install --frozen-lockfile ;;
      yarn) if yarn --version | grep -q '^1\.'; then yarn install --frozen-lockfile; else yarn install --immutable; fi ;;
      bun) bun install --frozen-lockfile ;;
      *) if [ -f package-lock.json ]; then npm ci --no-audit --no-fund; else npm install --no-audit --no-fund; fi ;;
    esac )
}

has_script() { [ -f package.json ] && node -e 'process.exit(require("./package.json").scripts?.[process.argv[1]] ? 0 : 1)' "$1"; }

run_script() {
  case "$PM" in
    yarn) yarn "$@" ;;
    *) "$PM" run "$@" ;;
  esac
}

# Adds packages for the build only: nothing is committed anywhere.
add_dev() {
  case "$PM" in
    pnpm) pnpm add -D "$@" ;;
    yarn) yarn add -D "$@" ;;
    bun) bun add -d "$@" ;;
    *) npm install --no-save --no-audit --no-fund "$@" ;;
  esac
}

restore_next_cache() { if [ -d /cache/next ]; then mkdir -p .next && rm -rf .next/cache && cp -a /cache/next .next/cache 2>/dev/null || true; fi; }
save_next_cache() { if [ -d .next/cache ]; then rm -rf /cache/next && cp -a .next/cache /cache/next 2>/dev/null || true; fi; }

# The folder a static site's build wrote: the one set on the app, or the
# first of the usual ones with an index.html in it.
find_output() {
  if [ -n "${SERVEROS_OUTPUT_DIR:-}" ]; then echo "$SERVEROS_OUTPUT_DIR"; return; fi
  for dir in dist build out _site .output/public public; do
    if [ -f "$dir/index.html" ]; then echo "$dir"; return; fi
  done
  if [ -f index.html ]; then echo .; return; fi
  echo ""
}

# result.json for the panel, from a JSON object given as the only argument.
result() { printf '%s\n' "$1" > /work/out/result.json; }
SH;
    }
}
