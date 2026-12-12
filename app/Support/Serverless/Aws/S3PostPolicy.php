<?php

namespace App\Support\Serverless\Aws;

use App\Support\Integrations\Aws\AwsSigner;
use DateTimeInterface;

/**
 * A browser-style S3 upload form (a POST policy) that only lets its holder
 * put files under one folder of one bucket, for a few hours. A build gets
 * this instead of the account's keys, so the machine that builds never
 * holds anything that could read, list or delete what's in AWS.
 */
final class S3PostPolicy
{
    private const int LARGEST_FILE = 5 * 1024 * 1024 * 1024;

    /**
     * @return array{url: string, prefix: string, fields: array<string, string>}
     */
    public static function make(string $keyId, string $secret, string $region, string $bucket, string $prefix, DateTimeInterface $at, int $hours = 2): array
    {
        $date = AwsSigner::amzDate($at);
        $credential = $keyId.'/'.AwsSigner::scope($at, $region, 's3');
        $policy = base64_encode((string) json_encode([
            'expiration' => gmdate('Y-m-d\TH:i:s\Z', $at->getTimestamp() + $hours * 3600),
            'conditions' => [
                ['bucket' => $bucket],
                ['starts-with', '$key', $prefix],
                ['starts-with', '$Content-Type', ''],
                ['starts-with', '$Cache-Control', ''],
                ['x-amz-algorithm' => 'AWS4-HMAC-SHA256'],
                ['x-amz-credential' => $credential],
                ['x-amz-date' => $date],
                ['content-length-range', 0, self::LARGEST_FILE],
            ],
        ], JSON_UNESCAPED_SLASHES));
        $signature = hash_hmac('sha256', $policy, AwsSigner::signingKey($secret, $at, $region, 's3'));

        return [
            'url' => AwsApi::s3Url($region, $bucket, builder: true),
            'prefix' => $prefix,
            'fields' => [
                'x-amz-algorithm' => 'AWS4-HMAC-SHA256',
                'x-amz-credential' => $credential,
                'x-amz-date' => $date,
                'policy' => $policy,
                'x-amz-signature' => $signature,
            ],
        ];
    }
}
