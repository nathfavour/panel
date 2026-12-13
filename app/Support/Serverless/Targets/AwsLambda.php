<?php

namespace App\Support\Serverless\Targets;

use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;
use App\Support\Serverless\Aws\AwsApi;
use App\Support\Serverless\Aws\CloudFrontConfig;
use App\Support\Serverless\BuildPlan;
use App\Support\Serverless\ServerlessFailed;
use Illuminate\Support\Sleep;

/**
 * Next.js as a standalone server in AWS Lambda, behind CloudFront. The build
 * zips the standalone output with a small handler (resources/serverless/
 * lambda.mjs) and uploads it; the panel puts it in the function, publishes
 * a version and points the "live" alias at it. The function URL and
 * CloudFront point at the alias, so a rollback moves only the alias.
 */
final class AwsLambda extends AwsTarget
{
    /** The build's last step: upload what it made, and say what in result.json. */
    public const string DEPLOY_STEP = <<<'SH'
STANDALONE=.next/standalone
# A monorepo's standalone output nests the app under its path from the root.
APP_PATH=$(node -e 'const p=require("path");process.stdout.write(p.relative("/work/repo",process.cwd()))')
SERVER_DIR=$STANDALONE
if [ -n "$APP_PATH" ] && [ -f "$STANDALONE/$APP_PATH/server.js" ]; then SERVER_DIR="$STANDALONE/$APP_PATH"; fi
[ -f "$SERVER_DIR/server.js" ] || fail "Next.js didn't make a standalone server ($SERVER_DIR/server.js). Check the build log above, or add output: 'standalone' to next.config."
say "Packing the standalone server for Lambda"
[ -d public ] && cp -R public "$SERVER_DIR/public"
mkdir -p "$SERVER_DIR/.next" && cp -R .next/static "$SERVER_DIR/.next/static"
cp /tmp/serveros/lambda.mjs "$SERVER_DIR/serveros-lambda.mjs"
if [ "$SERVER_DIR" != "$STANDALONE" ]; then
  printf 'export * from "./%s/serveros-lambda.mjs";\n' "$APP_PATH" > "$STANDALONE/serveros-lambda.mjs"
fi
node /tmp/serveros/zip.mjs "$STANDALONE" /work/out/server.zip
PREFIX=$(node -e 'process.stdout.write(JSON.parse(process.env.SERVEROS_S3_POST).prefix)')
say "Uploading the function to S3"
node /tmp/serveros/upload.mjs file /work/out/server.zip "${PREFIX}server.zip"
ARCH=$(uname -m)
NODE_MAJOR=$(node -p 'process.versions.node.split(".")[0]')
result "{\"provider\":\"aws\",\"kind\":\"lambda\",\"key\":\"${PREFIX}server.zip\",\"arch\":\"$ARCH\",\"node\":\"$NODE_MAJOR\",\"size\":$(wc -c < /work/out/server.zip)}"
SH;

    public const string ALIAS = 'live';

    public const string ROLE = 'serveros-serverless-lambda';

    public const string HOST_FUNCTION = 'serveros-forwarded-host';

    private const string HOST_FUNCTION_CODE = <<<'JS'
function handler(event) {
    var request = event.request;
    if (request.headers.host) {
        request.headers['x-forwarded-host'] = { value: request.headers.host.value };
    }
    return request;
}
JS;

    public function taken(ServerlessApp $app): ?string
    {
        $name = substr('serveros-'.$app->slug, 0, 64);

        return $this->api($app)->lambdaFunction($this->region($app), $name) === null ? null
            : (string) __('This AWS account already has a Lambda function called :name in :region. Pick another name, so it isn’t replaced.', ['name' => $name, 'region' => $this->region($app)]);
    }

    public function prepare(ServerlessApp $app, ServerlessDeployment $deployment): BuildPlan
    {
        $api = $this->api($app);
        $bucket = $this->bucket($app, $api);
        $prefix = 'releases/'.$deployment->number.'/';

        return new BuildPlan(
            deploy: self::DEPLOY_STEP,
            secrets: $this->uploadForm($app, $bucket, $prefix),
            notes: [__('Uploading to s3://:bucket/:prefix', ['bucket' => $bucket, 'prefix' => $prefix])],
        );
    }

    public function activate(ServerlessApp $app, ServerlessDeployment $deployment, array $output, bool $live = true): void
    {
        $key = is_string($output['key'] ?? null) ? $output['key'] : throw new ServerlessFailed(__('The build didn’t say where it uploaded the function.'));
        $api = $this->api($app);
        $region = $this->region($app);
        $bucket = (string) $app->resource('bucket');
        $name = $app->resource('function_name') ?? substr('serveros-'.$app->slug, 0, 64);
        $arch = in_array($output['arch'] ?? null, ['aarch64', 'arm64'], true) ? 'arm64' : 'x86_64';
        $env = ['Variables' => (object) [...$app->settings(), 'NODE_ENV' => 'production']];
        // The Node.js this build installed for (not the app's setting now, which may have changed since), so native modules load.
        $node = is_string($output['node'] ?? null) && in_array($output['node'], ServerlessApp::NODE_VERSIONS, true) ? $output['node'] : $app->node_version;
        $runtime = 'nodejs'.$node.'.x';
        $path = '/2015-03-31/functions/'.rawurlencode($name);

        $current = $api->lambdaFunction($region, $name);
        if ($current === null) {
            $role = $this->role($app, $api);
            $deployment->note(__('Making Lambda function :name', ['name' => $name]));
            $this->retryWhileRoleSettles(fn () => $api->lambda($region, 'POST', '/2015-03-31/functions', [
                'FunctionName' => $name,
                'Runtime' => $runtime,
                'Handler' => 'serveros-lambda.handler',
                'Role' => $role,
                'Code' => ['S3Bucket' => $bucket, 'S3Key' => $key],
                'MemorySize' => 1024,
                'Timeout' => 30,
                'Architectures' => [$arch],
                'Environment' => $env,
                'Description' => 'ServerOS: '.mb_substr($app->name, 0, 200),
                'Tags' => ['serveros:app' => $app->slug],
            ]));
            $app->remember(['function_name' => $name]);
        } else {
            $this->settled($api, $region, $name);
            $api->lambda($region, 'PUT', $path.'/configuration', ['Environment' => $env, 'Runtime' => $runtime]);
            $this->settled($api, $region, $name);
            $api->lambda($region, 'PUT', $path.'/code', ['S3Bucket' => $bucket, 'S3Key' => $key, 'Architectures' => [$arch]]);
        }
        $this->settled($api, $region, $name);

        $version = (string) ($api->lambda($region, 'POST', $path.'/versions', [
            'Description' => 'ServerOS deploy #'.$deployment->number.($deployment->commit ? ' ('.substr($deployment->commit, 0, 7).')' : ''),
        ])['Version'] ?? '');
        if ($version === '' || $version === '$LATEST') {
            throw new ServerlessFailed(__('Lambda didn’t publish a version.'));
        }
        $deployment->forceFill(['version' => $version])->save();
        $deployment->note(__('Published Lambda version :version', ['version' => $version]));
        if (! $live) {
            return;
        }

        $this->pointAlias($api, $region, $name, $version);
        $url = $this->functionUrl($app, $api, $region, $name);

        if ($app->resource('distribution_id') === null) {
            $host = (string) parse_url($url, PHP_URL_HOST);
            $this->createDistribution($app, $api, CloudFrontConfig::lambdaApp(
                'serveros-'.$app->id.'-'.now()->getTimestamp(),
                'ServerOS: '.$app->name,
                $host,
                $this->hostFunction($app, $api),
            ));
            $deployment->note(__('Made CloudFront distribution :domain. A new one takes a few minutes to answer everywhere; the function URL works now: :url', ['domain' => (string) $app->resource('distribution_domain'), 'url' => $url]));
        } else {
            $deployment->note(__('The live alias now points at version :version.', ['version' => $version]));
        }
    }

    public function rollback(ServerlessApp $app, ServerlessDeployment $to): void
    {
        $name = $app->resource('function_name');
        if ($name === null || $to->version === null) {
            throw new ServerlessFailed(__('Deploy #:number has no Lambda version to go back to.', ['number' => $to->number]));
        }
        $this->pointAlias($this->api($app), $this->region($app), $name, $to->version);
    }

    public function destroy(ServerlessApp $app): bool
    {
        $api = $this->api($app);
        if (! $this->destroyDistribution($app, $api)) {
            return false;
        }
        $name = $app->resource('function_name');
        if ($name !== null) {
            try {
                $api->lambda($this->region($app), 'DELETE', '/2015-03-31/functions/'.rawurlencode($name));
            } catch (ServerlessFailed $e) {
                if (! $e->is('ResourceNotFoundException')) {
                    throw $e;
                }
            }
            $app->remember(['function_name' => null, 'function_url' => null]);
        }
        $this->destroyCertificates($app, $api);
        // A certificate CloudFront still holds is deleted on a later pass; the app stays until it's gone.
        if ($app->refresh()->staleCertificates() !== []) {
            return false;
        }
        if (($bucket = $app->resource('bucket')) !== null) {
            $api->destroyBucket($this->region($app), $bucket);
            $app->remember(['bucket' => null]);
        }

        return true;
    }

    private function pointAlias(AwsApi $api, string $region, string $name, string $version): void
    {
        $path = '/2015-03-31/functions/'.rawurlencode($name).'/aliases';
        try {
            $api->lambda($region, 'PUT', $path.'/'.self::ALIAS, ['FunctionVersion' => $version]);
        } catch (ServerlessFailed $e) {
            if (! $e->is('ResourceNotFoundException')) {
                throw $e;
            }
            $api->lambda($region, 'POST', $path, ['Name' => self::ALIAS, 'FunctionVersion' => $version, 'Description' => 'What ServerOS serves']);
        }
    }

    /** The public function URL on the live alias, made (with who may call it) the first time. */
    private function functionUrl(ServerlessApp $app, AwsApi $api, string $region, string $name): string
    {
        if (($known = $app->resource('function_url')) !== null) {
            return $known;
        }
        $path = '/2021-10-31/functions/'.rawurlencode($name).'/url';
        $query = ['Qualifier' => self::ALIAS];
        try {
            $url = $api->lambda($region, 'GET', $path, query: $query)['FunctionUrl'] ?? null;
        } catch (ServerlessFailed $e) {
            if (! $e->is('ResourceNotFoundException')) {
                throw $e;
            }
            $url = $api->lambda($region, 'POST', $path, ['AuthType' => 'NONE', 'InvokeMode' => 'BUFFERED'], $query)['FunctionUrl'] ?? null;
        }
        if (! is_string($url) || $url === '') {
            throw new ServerlessFailed(__('Lambda didn’t give the function a URL.'));
        }
        $policy = '/2015-03-31/functions/'.rawurlencode($name).'/policy';
        foreach ([
            ['StatementId' => 'serveros-public-url', 'Action' => 'lambda:InvokeFunctionUrl', 'Principal' => '*', 'FunctionUrlAuthType' => 'NONE'],
            ['StatementId' => 'serveros-public-invoke', 'Action' => 'lambda:InvokeFunction', 'Principal' => '*', 'InvokedViaFunctionUrl' => true],
        ] as $statement) {
            try {
                $api->lambda($region, 'POST', $policy, $statement, $query);
            } catch (ServerlessFailed $e) {
                if (! $e->is('ResourceConflictException')) {
                    throw $e;
                }
            }
        }
        $app->remember(['function_url' => $url]);

        return $url;
    }

    /** The role every ServerOS function in the account runs as: it may only write its logs. */
    private function role(ServerlessApp $app, AwsApi $api): string
    {
        if (($known = $app->resource('role_arn')) !== null) {
            return $known;
        }
        try {
            $arn = $api->iam('GetRole', ['RoleName' => self::ROLE])['GetRoleResult']['Role']['Arn'] ?? null;
        } catch (ServerlessFailed $e) {
            if (! $e->is('NoSuchEntity')) {
                throw $e;
            }
            $arn = $api->iam('CreateRole', [
                'RoleName' => self::ROLE,
                'Description' => 'ServerOS: what serverless apps run as. It may only write their logs.',
                'AssumeRolePolicyDocument' => (string) json_encode([
                    'Version' => '2012-10-17',
                    'Statement' => [['Effect' => 'Allow', 'Principal' => ['Service' => 'lambda.amazonaws.com'], 'Action' => 'sts:AssumeRole']],
                ], JSON_UNESCAPED_SLASHES),
            ])['CreateRoleResult']['Role']['Arn'] ?? null;
            $api->iam('AttachRolePolicy', ['RoleName' => self::ROLE, 'PolicyArn' => 'arn:aws:iam::aws:policy/service-role/AWSLambdaBasicExecutionRole']);
        }
        if (! is_string($arn) || $arn === '') {
            throw new ServerlessFailed(__('IAM didn’t say the role’s ARN.'));
        }
        $app->remember(['role_arn' => $arn]);

        return $arn;
    }

    /** The CloudFront Function that hands the visitor's host to Next.js, shared by every app in the account. */
    private function hostFunction(ServerlessApp $app, AwsApi $api): string
    {
        $path = '/2020-05-31/function/'.self::HOST_FUNCTION;
        try {
            $arn = $api->cloudfront('GET', $path.'/describe?Stage=LIVE')['body']['FunctionMetadata']['FunctionARN'] ?? null;
        } catch (ServerlessFailed $e) {
            if (! $e->is('NoSuchFunctionExists')) {
                throw $e;
            }
            try {
                $etag = $api->cloudfront('GET', $path.'/describe?Stage=DEVELOPMENT')['etag'];
            } catch (ServerlessFailed $e) {
                if (! $e->is('NoSuchFunctionExists')) {
                    throw $e;
                }
                $etag = $api->cloudfront('POST', '/2020-05-31/function', CloudFrontConfig::function(self::HOST_FUNCTION, self::HOST_FUNCTION_CODE))['etag'];
            }
            $arn = $api->cloudfront('POST', $path.'/publish', headers: ['If-Match' => (string) $etag])['body']['FunctionMetadata']['FunctionARN'] ?? null;
        }
        if (! is_string($arn) || $arn === '') {
            throw new ServerlessFailed(__('CloudFront didn’t publish the host function.'));
        }
        $app->remember(['host_function_arn' => $arn]);

        return $arn;
    }

    /** Waits until Lambda has finished the last change to the function. */
    private function settled(AwsApi $api, string $region, string $name): void
    {
        $this->waitFor(function () use ($api, $region, $name) {
            $config = $api->lambdaFunction($region, $name) ?? [];
            if (($config['LastUpdateStatus'] ?? null) === 'Failed' || ($config['State'] ?? null) === 'Failed') {
                throw new ServerlessFailed(__('Lambda couldn’t update the function: :reason', ['reason' => (string) ($config['LastUpdateStatusReason'] ?? $config['StateReason'] ?? 'no reason given')]));
            }

            return ($config['State'] ?? 'Active') === 'Active' && ($config['LastUpdateStatus'] ?? 'Successful') !== 'InProgress';
        }, 120, __('updating the function'));
    }

    /** A new role takes a few seconds before Lambda can use it. */
    private function retryWhileRoleSettles(callable $make): void
    {
        for ($try = 1; ; $try++) {
            try {
                $make();

                return;
            } catch (ServerlessFailed $e) {
                if ($try >= 8 || ! ($e->is('InvalidParameterValueException') && str_contains($e->getMessage(), 'role'))) {
                    throw $e;
                }
                Sleep::for(3)->seconds();
            }
        }
    }
}
