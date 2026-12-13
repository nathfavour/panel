<?php

namespace App\Support\Serverless\Targets;

use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;
use App\Support\Serverless\Aws\AwsApi;
use App\Support\Serverless\Aws\CloudFrontConfig;
use App\Support\Serverless\BuildPlan;
use App\Support\Serverless\ServerlessFailed;

/**
 * A static site in a private S3 bucket behind CloudFront. Every deploy is a
 * folder of its own in the bucket (releases/<number>/site/), and CloudFront
 * serves whichever folder is live, so a rollback only points it at an
 * earlier folder and clears its cache.
 */
final class AwsStatic extends AwsTarget
{
    /** The build's last step: upload what it made, and say what in result.json. */
    public const string DEPLOY_STEP = <<<'SH'
OUTPUT=$(find_output)
[ -n "$OUTPUT" ] || fail "There's no index.html in dist, build, out, _site or public. Set the output folder in the app's settings."
[ -d "$OUTPUT" ] || fail "The output folder $OUTPUT isn't there after the build."
say "Uploading $OUTPUT to S3"
PREFIX=$(node -e 'process.stdout.write(JSON.parse(process.env.SERVEROS_S3_POST).prefix)')
node /tmp/serveros/upload.mjs site "$OUTPUT" "$PREFIX"
if [ -f "$OUTPUT/404.html" ]; then HAS404=true; else HAS404=false; fi
result "{\"provider\":\"aws\",\"kind\":\"static\",\"prefix\":\"$PREFIX\",\"has_404\":$HAS404}"
SH;

    public function taken(ServerlessApp $app): ?string
    {
        // Its bucket's name has a random end, and its distribution is new.
        return null;
    }

    public function prepare(ServerlessApp $app, ServerlessDeployment $deployment): BuildPlan
    {
        $api = $this->api($app);
        $bucket = $this->bucket($app, $api);
        $prefix = self::folder($deployment).'/';

        return new BuildPlan(
            deploy: self::DEPLOY_STEP,
            secrets: $this->uploadForm($app, $bucket, $prefix),
            notes: [__('Uploading to s3://:bucket/:prefix', ['bucket' => $bucket, 'prefix' => $prefix])],
        );
    }

    public function activate(ServerlessApp $app, ServerlessDeployment $deployment, array $output, bool $live = true): void
    {
        $api = $this->api($app);
        $folder = self::folder($deployment);
        $has404 = ($output['has_404'] ?? false) === true;
        $deployment->forceFill(['version' => $folder])->save();
        if (! $live) {
            return;
        }

        $id = $app->resource('distribution_id');
        if ($id === null) {
            $this->makeDistribution($app, $api, $folder, $has404);
            $deployment->note(__('Made CloudFront distribution :domain. A new one takes a few minutes to answer everywhere.', ['domain' => (string) $app->resource('distribution_domain')]));

            return;
        }
        // Every deploy, so a bucket policy that failed once is put right by the next deploy.
        $this->allowDistribution($app, $api);

        $this->updateDistribution($api, $id, fn (string $config) => CloudFrontConfig::withOriginPath($config, '/'.$folder, $app->spa, $has404));
        $this->invalidate($api, $id, 'serveros-'.$app->id.'-'.$deployment->number);
        $deployment->note(__('CloudFront now serves :folder and its cache is cleared. It can take a few minutes to switch everywhere.', ['folder' => $folder]));
    }

    public function rollback(ServerlessApp $app, ServerlessDeployment $to): void
    {
        $id = $app->resource('distribution_id');
        if ($id === null || $to->version === null) {
            throw new ServerlessFailed(__('Deploy #:number has no folder to go back to.', ['number' => $to->number]));
        }
        $api = $this->api($app);
        $this->updateDistribution($api, $id, fn (string $config) => CloudFrontConfig::withOriginPath($config, '/'.$to->version, $app->spa, ($to->output['has_404'] ?? false) === true));
        $this->invalidate($api, $id, 'serveros-'.$app->id.'-back-'.$to->number.'-'.now()->getTimestamp());
    }

    public function destroy(ServerlessApp $app): bool
    {
        $api = $this->api($app);
        if (! $this->destroyDistribution($app, $api)) {
            return false;
        }
        $oac = $app->resource('oac_id');
        if ($oac !== null) {
            try {
                $current = $api->cloudfront('GET', '/2020-05-31/origin-access-control/'.$oac);
                $api->cloudfront('DELETE', '/2020-05-31/origin-access-control/'.$oac, headers: ['If-Match' => (string) $current['etag']]);
            } catch (ServerlessFailed $e) {
                if (! $e->is('NoSuchOriginAccessControl')) {
                    throw $e;
                }
            }
            $app->remember(['oac_id' => null]);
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

    private function makeDistribution(ServerlessApp $app, AwsApi $api, string $folder, bool $has404): void
    {
        $bucket = (string) $app->resource('bucket');
        $oac = $app->resource('oac_id');
        if ($oac === null) {
            $made = $api->cloudfront('POST', '/2020-05-31/origin-access-control', CloudFrontConfig::originAccessControl(substr('serveros-'.$app->slug.'-'.$app->id, 0, 64)));
            $oac = is_string($made['body']['Id'] ?? null) ? $made['body']['Id'] : throw new ServerlessFailed(__('CloudFront didn’t say which origin access control it made.'));
            $app->remember(['oac_id' => $oac]);
        }
        $this->createDistribution($app, $api, CloudFrontConfig::staticSite(
            'serveros-'.$app->id.'-'.now()->getTimestamp(),
            'ServerOS: '.$app->name,
            $bucket,
            $this->region($app),
            '/'.$folder,
            $oac,
            $app->spa,
            $has404,
        ));
        $this->allowDistribution($app, $api);
    }

    /** Only this app's distribution may read its bucket. */
    private function allowDistribution(ServerlessApp $app, AwsApi $api): void
    {
        $bucket = (string) $app->resource('bucket');
        $arn = $app->resource('distribution_arn');
        $api->putBucketPolicy($this->region($app), $bucket, (string) json_encode([
            'Version' => '2012-10-17',
            'Statement' => [[
                'Sid' => 'ServerOSCloudFront',
                'Effect' => 'Allow',
                'Principal' => ['Service' => 'cloudfront.amazonaws.com'],
                'Action' => 's3:GetObject',
                'Resource' => 'arn:aws:s3:::'.$bucket.'/*',
                'Condition' => ['StringEquals' => ['AWS:SourceArn' => $arn]],
            ]],
        ], JSON_UNESCAPED_SLASHES));
    }

    private static function folder(ServerlessDeployment $deployment): string
    {
        return 'releases/'.$deployment->number.'/site';
    }
}
