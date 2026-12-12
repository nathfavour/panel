<?php

namespace App\Support\Serverless\Targets;

use App\Models\Integration;
use App\Models\ServerlessApp;
use App\Models\ServerlessDomain;
use App\Support\Integrations\Aws\AwsRegions;
use App\Support\Serverless\Aws\AwsApi;
use App\Support\Serverless\Aws\CloudFrontConfig;
use App\Support\Serverless\Aws\S3PostPolicy;
use App\Support\Serverless\ServerlessFailed;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * What both AWS targets share: the app's bucket (the build uploads into a
 * folder of its own, with an upload form that can do nothing else), its
 * CloudFront distribution, custom domains on one ACM certificate, and
 * taking it all away again.
 *
 * Custom domains: CloudFront takes one certificate per distribution, so a
 * new domain gets a new certificate for every domain the app has. The
 * domains it already had keep working on the old one until the new one is
 * issued and swapped in; the old one is deleted once CloudFront lets go.
 */
abstract class AwsTarget implements Target
{
    /** The IAM policy a key needs for serverless apps, on top of the connect form's. */
    public const array ACTIONS = [
        's3:CreateBucket', 's3:PutBucketPolicy', 's3:ListBucket', 's3:PutObject', 's3:GetObject', 's3:DeleteObject', 's3:DeleteBucket',
        'cloudfront:CreateDistribution', 'cloudfront:GetDistribution', 'cloudfront:GetDistributionConfig', 'cloudfront:UpdateDistribution',
        'cloudfront:DeleteDistribution', 'cloudfront:CreateInvalidation', 'cloudfront:CreateOriginAccessControl', 'cloudfront:GetOriginAccessControl',
        'cloudfront:DeleteOriginAccessControl', 'cloudfront:CreateFunction', 'cloudfront:DescribeFunction', 'cloudfront:PublishFunction',
        'lambda:CreateFunction', 'lambda:GetFunction', 'lambda:GetFunctionConfiguration', 'lambda:UpdateFunctionCode', 'lambda:UpdateFunctionConfiguration',
        'lambda:PublishVersion', 'lambda:CreateAlias', 'lambda:UpdateAlias', 'lambda:GetAlias', 'lambda:CreateFunctionUrlConfig',
        'lambda:GetFunctionUrlConfig', 'lambda:AddPermission', 'lambda:DeleteFunction',
        'iam:GetRole', 'iam:CreateRole', 'iam:AttachRolePolicy', 'iam:PassRole',
        'acm:RequestCertificate', 'acm:DescribeCertificate', 'acm:DeleteCertificate',
    ];

    public static function policy(): string
    {
        return (string) json_encode([
            'Version' => '2012-10-17',
            'Statement' => [['Sid' => 'ServerOSServerless', 'Effect' => 'Allow', 'Action' => self::ACTIONS, 'Resource' => '*']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public function addDomain(ServerlessApp $app, ServerlessDomain $domain): void
    {
        $domain->forceFill(['state' => ServerlessDomain::PENDING, 'error' => null])->save();
        $this->requestCertificate($app, $this->domainNames($app));
        // ACM fills in the validation record a few seconds after the request.
        for ($try = 0; $try < 5; $try++) {
            $this->checkDomains($app->refresh());
            if (($domain->refresh()->records ?? []) !== [] || $domain->state !== ServerlessDomain::PENDING) {
                return;
            }
            Sleep::for(2)->seconds();
        }
    }

    public function checkDomains(ServerlessApp $app): void
    {
        $api = $this->api($app);
        $this->deleteStaleCertificates($app, $api);
        $arn = $app->resource('pending_certificate_arn');
        if ($arn === null) {
            return;
        }
        $certificate = (array) ($api->acm('DescribeCertificate', ['CertificateArn' => $arn])['Certificate'] ?? []);
        $status = (string) ($certificate['Status'] ?? 'PENDING_VALIDATION');
        $validation = [];
        foreach ((array) ($certificate['DomainValidationOptions'] ?? []) as $option) {
            $record = is_array($option) ? ($option['ResourceRecord'] ?? null) : null;
            if (is_array($record) && is_string($record['Name'] ?? null) && is_string($record['Value'] ?? null)) {
                $validation[strtolower((string) ($option['DomainName'] ?? ''))] = ['type' => (string) ($record['Type'] ?? 'CNAME'), 'name' => rtrim($record['Name'], '.'), 'value' => rtrim($record['Value'], '.'), 'purpose' => 'validation'];
            }
        }
        $target = $app->resource('distribution_domain');
        foreach ($app->domains()->get() as $each) {
            $records = $each->records ?? [];
            if (isset($validation[$each->hostname]) || $records === []) {
                $records = array_values(array_filter([
                    $validation[$each->hostname] ?? null,
                    $target === null ? null : ['type' => 'CNAME', 'name' => $each->hostname, 'value' => $target, 'purpose' => 'traffic'],
                ]));
            }
            $each->forceFill(['records' => $records, 'checked_at' => now()])->save();
        }

        if (in_array($status, ['FAILED', 'VALIDATION_TIMED_OUT', 'REVOKED', 'EXPIRED'], true)) {
            $reason = (string) ($certificate['FailureReason'] ?? $status);
            $app->domains()->where('state', ServerlessDomain::PENDING)->update(['state' => ServerlessDomain::FAILED, 'error' => __('ACM couldn’t issue the certificate (:reason). Check the validation record, then remove the domain and add it again.', ['reason' => $reason])]);
            $this->retire($app, $arn);
            $app->remember(['pending_certificate_arn' => null]);

            return;
        }
        if ($status !== 'ISSUED' || $app->resource('distribution_id') === null) {
            // Issued before the first deploy: it goes on the distribution when that's made.
            return;
        }

        // Proving the name is what makes it this app's: one already live on another app is turned down here.
        foreach ($app->domains()->where('state', ServerlessDomain::PENDING)->get() as $pending) {
            if (ServerlessDomain::query()->where('hostname', $pending->hostname)->where('state', ServerlessDomain::ACTIVE)->where('serverless_app_id', '!=', $app->id)->exists()) {
                $pending->forceFill(['state' => ServerlessDomain::FAILED, 'error' => __(':domain is live on another app already. Remove it there first.', ['domain' => $pending->hostname])])->save();
            }
        }
        $names = $this->domainNames($app);
        $this->updateDistribution($api, (string) $app->resource('distribution_id'), fn (string $config) => CloudFrontConfig::withDomains($config, $names, $arn));
        $previous = $app->resource('certificate_arn');
        if ($previous !== null && $previous !== $arn) {
            $this->retire($app, $previous);
        }
        $app->remember(['certificate_arn' => $arn, 'pending_certificate_arn' => null]);
        $app->domains()->where('state', ServerlessDomain::PENDING)->update(['state' => ServerlessDomain::ACTIVE, 'error' => null]);
    }

    public function removeDomain(ServerlessApp $app, ServerlessDomain $domain): void
    {
        $left = $app->domains()->whereKeyNot($domain->id)->where('state', '!=', ServerlessDomain::FAILED)->orderBy('id')->get();
        $active = self::hostnames($left->where('state', ServerlessDomain::ACTIVE));
        $api = $this->api($app);

        if ($app->resource('distribution_id') !== null) {
            // The certificate in use covers the names that stay, so it stays until a new one is issued.
            $certificate = $active === [] ? null : $app->resource('certificate_arn');
            $this->updateDistribution($api, (string) $app->resource('distribution_id'), fn (string $config) => CloudFrontConfig::withDomains($config, $active, $certificate));
            if ($active === [] && ($current = $app->resource('certificate_arn')) !== null) {
                $this->retire($app, $current);
                $app->remember(['certificate_arn' => null]);
            }
        }

        // A request that still waits on the removed name is replaced by one for the names that are left.
        $pending = $app->resource('pending_certificate_arn');
        if ($pending !== null) {
            $this->retire($app, $pending);
            $app->remember(['pending_certificate_arn' => null]);
            if ($left->contains(fn (ServerlessDomain $d) => $d->state === ServerlessDomain::PENDING)) {
                $this->requestCertificate($app, self::hostnames($left));
            }
        }
    }

    // ---------------------------------------------------------------- shared steps

    protected function integration(ServerlessApp $app): Integration
    {
        $integration = $app->integration;
        if ($integration === null || $integration->provider !== 'aws') {
            throw new ServerlessFailed(__('The AWS account this app deploys to isn’t connected any more. Connect it again under Integrations, then pick it in the app’s settings.'));
        }

        return $integration;
    }

    protected function api(ServerlessApp $app): AwsApi
    {
        return AwsApi::for($this->integration($app));
    }

    protected function region(ServerlessApp $app): string
    {
        $region = $app->region ?? $this->integration($app)->meta['region'] ?? 'us-east-1';

        return is_string($region) && AwsRegions::valid($region) ? $region : 'us-east-1';
    }

    /** The app's bucket, made the first time. */
    protected function bucket(ServerlessApp $app, AwsApi $api): string
    {
        $bucket = $app->resource('bucket');
        if ($bucket === null) {
            $bucket = 'serveros-'.substr($app->slug, 0, 40).'-'.strtolower(Str::random(6));
            $api->createBucket($this->region($app), $bucket);
            $account = $this->integration($app)->meta['account'] ?? null;
            $app->remember(['bucket' => $bucket, 'region' => $this->region($app), 'aws_account' => is_string($account) ? $account : null]);
        }

        return $bucket;
    }

    /**
     * An upload form for one deploy's folder, made with the account's key.
     *
     * @return array<string, string>
     */
    protected function uploadForm(ServerlessApp $app, string $bucket, string $prefix): array
    {
        $integration = $this->integration($app);

        return ['SERVEROS_S3_POST' => (string) json_encode(S3PostPolicy::make(
            $integration->credential('access_key_id'),
            $integration->credential('secret_access_key'),
            $this->region($app),
            $bucket,
            $prefix,
            now(),
        ), JSON_UNESCAPED_SLASHES)];
    }

    /** Makes a distribution and remembers it, with any certificate already issued. */
    protected function createDistribution(ServerlessApp $app, AwsApi $api, string $config): void
    {
        $made = $api->cloudfront('POST', '/2020-05-31/distribution', $config);
        $distribution = $made['body'];
        $id = is_string($distribution['Id'] ?? null) ? $distribution['Id'] : '';
        $domain = is_string($distribution['DomainName'] ?? null) ? $distribution['DomainName'] : '';
        if ($id === '' || $domain === '') {
            throw new ServerlessFailed(__('CloudFront made the distribution but didn’t say its address.'));
        }
        $app->remember(['distribution_id' => $id, 'distribution_domain' => $domain, 'distribution_arn' => is_string($distribution['ARN'] ?? null) ? $distribution['ARN'] : null]);
        $app->forceFill(['url' => 'https://'.$domain])->save();

        if ($app->resource('pending_certificate_arn') !== null) {
            $this->checkDomains($app->refresh());
        }
    }

    /**
     * Reads a distribution's config, changes it and writes it back, trying
     * again when something else changed it in between.
     *
     * @param  callable(string): string  $change
     */
    protected function updateDistribution(AwsApi $api, string $id, callable $change): void
    {
        for ($try = 1; ; $try++) {
            $current = $api->cloudfront('GET', '/2020-05-31/distribution/'.$id.'/config');
            try {
                $api->cloudfront('PUT', '/2020-05-31/distribution/'.$id.'/config', $change($current['xml']), ['If-Match' => (string) $current['etag']]);

                return;
            } catch (ServerlessFailed $e) {
                if ($try >= 3 || ! $e->is('PreconditionFailed', 'InvalidIfMatchVersion')) {
                    throw $e;
                }
            }
        }
    }

    protected function invalidate(AwsApi $api, string $id, string $reference): void
    {
        $api->cloudfront('POST', '/2020-05-31/distribution/'.$id.'/invalidation', CloudFrontConfig::invalidation(['/*'], $reference));
    }

    /**
     * Turns the distribution off, then deletes it once CloudFront has
     * finished turning it off. True once it's gone.
     */
    protected function destroyDistribution(ServerlessApp $app, AwsApi $api): bool
    {
        $id = $app->resource('distribution_id');
        if ($id === null) {
            return true;
        }
        try {
            $current = $api->cloudfront('GET', '/2020-05-31/distribution/'.$id.'/config');
            if (str_contains($current['xml'], '<Enabled>true</Enabled>')) {
                $api->cloudfront('PUT', '/2020-05-31/distribution/'.$id.'/config', CloudFrontConfig::disabled($current['xml']), ['If-Match' => (string) $current['etag']]);

                return false;
            }
            $state = $api->cloudfront('GET', '/2020-05-31/distribution/'.$id);
            if (($state['body']['Status'] ?? null) !== 'Deployed') {
                return false;
            }
            $api->cloudfront('DELETE', '/2020-05-31/distribution/'.$id, headers: ['If-Match' => (string) $state['etag']]);
        } catch (ServerlessFailed $e) {
            if (! $e->is('NoSuchDistribution')) {
                throw $e;
            }
        }
        $app->remember(['distribution_id' => null]);

        return true;
    }

    protected function destroyCertificates(ServerlessApp $app, AwsApi $api): void
    {
        foreach (['certificate_arn', 'pending_certificate_arn'] as $key) {
            if (($arn = $app->resource($key)) !== null) {
                $this->retire($app, $arn);
                $app->remember([$key => null]);
            }
        }
        $this->deleteStaleCertificates($app, $api);
    }

    /** Polls until a step at the provider is done, for at most `$seconds`. */
    protected function waitFor(callable $done, int $seconds, string $what): void
    {
        $until = now()->addSeconds($seconds);
        while (! $done()) {
            if (now()->greaterThan($until)) {
                throw new ServerlessFailed(__('AWS was still busy with :what after :seconds seconds. Deploy again in a minute.', ['what' => $what, 'seconds' => $seconds]));
            }
            Sleep::for(2)->seconds();
        }
    }

    /** @return list<string> every domain the app has that hasn't failed, oldest first */
    private function domainNames(ServerlessApp $app): array
    {
        return self::hostnames($app->domains()->where('state', '!=', ServerlessDomain::FAILED)->orderBy('id')->get());
    }

    /**
     * @param  iterable<ServerlessDomain>  $domains
     * @return list<string>
     */
    private static function hostnames(iterable $domains): array
    {
        $out = [];
        foreach ($domains as $domain) {
            $out[] = $domain->hostname;
        }

        return $out;
    }

    /**
     * Asks ACM for a certificate covering these names, as the app's pending one.
     *
     * @param  list<string>  $names
     */
    private function requestCertificate(ServerlessApp $app, array $names): void
    {
        if ($names === []) {
            return;
        }
        $made = $this->api($app)->acm('RequestCertificate', [
            'DomainName' => $names[0],
            ...(count($names) > 1 ? ['SubjectAlternativeNames' => array_slice($names, 1)] : []),
            'ValidationMethod' => 'DNS',
            'IdempotencyToken' => substr(hash('sha256', $app->id.'|'.implode(',', $names)), 0, 32),
            'Tags' => [['Key' => 'serveros:app', 'Value' => $app->slug]],
        ]);
        $arn = is_string($made['CertificateArn'] ?? null) ? $made['CertificateArn'] : throw new ServerlessFailed(__('ACM didn’t say which certificate it made.'));
        $previous = $app->resource('pending_certificate_arn');
        if ($previous !== null && $previous !== $arn) {
            $this->retire($app, $previous);
        }
        $app->remember(['pending_certificate_arn' => $arn]);
    }

    /** Puts a certificate on the list to delete once nothing uses it. */
    private function retire(ServerlessApp $app, string $arn): void
    {
        $app->remember(['stale_certificates' => array_values(array_unique([...$app->staleCertificates(), $arn]))]);
    }

    /** Deletes the certificates the app no longer uses; one CloudFront still holds waits for the next check. */
    private function deleteStaleCertificates(ServerlessApp $app, AwsApi $api): void
    {
        $left = [];
        foreach ($app->staleCertificates() as $arn) {
            try {
                $api->acm('DeleteCertificate', ['CertificateArn' => $arn]);
            } catch (ServerlessFailed $e) {
                if ($e->is('ResourceInUseException')) {
                    $left[] = $arn;
                } elseif (! $e->is('ResourceNotFoundException')) {
                    throw $e;
                }
            }
        }
        $app->remember(['stale_certificates' => $left === [] ? null : $left]);
    }
}
