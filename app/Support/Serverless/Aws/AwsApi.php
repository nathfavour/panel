<?php

namespace App\Support\Serverless\Aws;

use App\Models\Integration;
use App\Support\Integrations\Aws\AwsClient;
use App\Support\Integrations\Aws\AwsSigner;
use App\Support\Serverless\ServerlessFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * The AWS APIs a serverless app needs, signed with Signature Version 4: S3
 * (REST, XML), Lambda (REST, JSON), CloudFront (REST, XML, global), IAM
 * (Query, global), ACM (JSON 1.1). CloudFront certificates have to be in
 * us-east-1, so ACM is always asked there.
 *
 * Every address can be pointed at a local stand-in (config serverless.endpoints)
 * for tests; S3 is then addressed path-style.
 */
final class AwsApi
{
    public const string CERT_REGION = 'us-east-1';

    private const int TRIES = 3;

    private const int TIMEOUT = 30;

    private const array THROTTLED = ['Throttling', 'ThrottlingException', 'TooManyRequestsException', 'RequestLimitExceeded', 'SlowDown', 'PriorRequestNotComplete'];

    public function __construct(
        private readonly string $keyId,
        private readonly string $secret,
    ) {}

    public static function for(Integration $integration): self
    {
        return new self($integration->credential('access_key_id'), $integration->credential('secret_access_key'));
    }

    public function keyId(): string
    {
        return $this->keyId;
    }

    // ---------------------------------------------------------------- S3

    /** The address of a bucket (and key) as the panel reaches it. */
    public static function s3Url(string $region, string $bucket, string $key = '', bool $builder = false): string
    {
        $override = self::override($builder ? 'aws_builder' : 'aws') ?? ($builder ? self::override('aws') : null);
        $path = $key === '' ? '' : implode('/', array_map('rawurlencode', explode('/', $key)));

        return $override !== null
            ? $override.'/'.$bucket.'/'.$path
            : 'https://'.$bucket.'.s3.'.$region.'.amazonaws.com/'.$path;
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, string>  $headers
     */
    public function s3(string $region, string $method, string $bucket, string $key = '', array $query = [], ?string $body = null, array $headers = []): Response
    {
        if ($body !== null) {
            $headers['Content-MD5'] = base64_encode(md5($body, true));
        }

        return $this->send('s3', $region, $method, self::s3Url($region, $bucket, $key), $query, $body ?? '', $headers);
    }

    /** Makes a bucket in the region, or does nothing when this account already has it. */
    public function createBucket(string $region, string $bucket): void
    {
        $body = $region === 'us-east-1' ? null
            : '<CreateBucketConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><LocationConstraint>'.$region.'</LocationConstraint></CreateBucketConfiguration>';
        try {
            $this->s3($region, 'PUT', $bucket, body: $body, headers: $body === null ? [] : ['Content-Type' => 'application/xml']);
        } catch (ServerlessFailed $e) {
            if (! $e->is('BucketAlreadyOwnedByYou')) {
                throw $e;
            }
        }
    }

    public function putBucketPolicy(string $region, string $bucket, string $policy): void
    {
        $this->s3($region, 'PUT', $bucket, query: ['policy' => ''], body: $policy, headers: ['Content-Type' => 'application/json']);
    }

    /** @return array{keys: list<string>, next: string|null} */
    public function listObjects(string $region, string $bucket, string $prefix, ?string $token = null): array
    {
        $query = ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => '1000'];
        if ($token !== null) {
            $query['continuation-token'] = $token;
        }
        // Read with SimpleXML: <Contents> repeats without a list element around it.
        $xml = @simplexml_load_string($this->s3($region, 'GET', $bucket, query: $query)->body(), options: LIBXML_NONET);
        if ($xml === false) {
            return ['keys' => [], 'next' => null];
        }
        $keys = [];
        foreach ($xml->Contents as $item) {
            $key = (string) $item->Key;
            if ($key !== '') {
                $keys[] = $key;
            }
        }
        $next = (string) $xml->NextContinuationToken;

        return ['keys' => $keys, 'next' => $next !== '' && (string) $xml->IsTruncated === 'true' ? $next : null];
    }

    /** @param  list<string>  $keys  up to a thousand */
    public function deleteObjects(string $region, string $bucket, array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $xml = '<Delete xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Quiet>true</Quiet>';
        foreach ($keys as $key) {
            $xml .= '<Object><Key>'.self::x($key).'</Key></Object>';
        }
        $xml .= '</Delete>';
        $this->s3($region, 'POST', $bucket, query: ['delete' => ''], body: $xml, headers: ['Content-Type' => 'application/xml']);
    }

    /** Empties a bucket and removes it. Missing already is fine. */
    public function destroyBucket(string $region, string $bucket): void
    {
        try {
            $token = null;
            do {
                $page = $this->listObjects($region, $bucket, '', $token);
                $this->deleteObjects($region, $bucket, $page['keys']);
                $token = $page['next'];
            } while ($token !== null);
            $this->s3($region, 'DELETE', $bucket);
        } catch (ServerlessFailed $e) {
            if (! $e->is('NoSuchBucket')) {
                throw $e;
            }
        }
    }

    // ---------------------------------------------------------------- Lambda

    /**
     * @param  array<string, mixed>|null  $json
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    public function lambda(string $region, string $method, string $path, ?array $json = null, array $query = []): array
    {
        $base = self::override('aws') ?? 'https://lambda.'.$region.'.amazonaws.com';
        $body = $json === null ? '' : (string) json_encode($json === [] ? (object) [] : $json, JSON_UNESCAPED_SLASHES);
        $response = $this->send('lambda', $region, $method, $base.$path, $query, $body, $json === null ? [] : ['Content-Type' => 'application/json']);
        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, mixed>|null the function's configuration, or null when there's none of that name */
    public function lambdaFunction(string $region, string $name): ?array
    {
        try {
            return $this->lambda($region, 'GET', '/2015-03-31/functions/'.rawurlencode($name).'/configuration');
        } catch (ServerlessFailed $e) {
            if ($e->is('ResourceNotFoundException')) {
                return null;
            }
            throw $e;
        }
    }

    // ---------------------------------------------------------------- CloudFront

    /**
     * @param  array<string, string>  $headers
     * @return array{body: array<string, mixed>, etag: string|null, xml: string}
     */
    public function cloudfront(string $method, string $path, ?string $xml = null, array $headers = []): array
    {
        $base = self::override('cloudfront') ?? 'https://cloudfront.amazonaws.com';
        if ($xml !== null) {
            $headers['Content-Type'] = 'application/xml';
        }
        $query = [];
        if (str_contains($path, '?')) {
            [$path, $rest] = explode('?', $path, 2);
            parse_str($rest, $query);
        }
        /** @var array<string, string> $query */
        $response = $this->send('cloudfront', self::CERT_REGION, $method, $base.$path, $query, $xml ?? '', $headers);
        $etag = $response->header('ETag');

        return ['body' => AwsClient::xml($response->body()), 'etag' => $etag === '' ? null : $etag, 'xml' => $response->body()];
    }

    // ---------------------------------------------------------------- IAM

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function iam(string $action, array $params = []): array
    {
        $base = self::override('aws') ?? 'https://iam.amazonaws.com';
        $fields = AwsClient::flatten(['Action' => $action, 'Version' => '2010-05-08', ...$params]);
        $body = implode('&', array_map(fn (string $k, string $v) => AwsSigner::encode($k).'='.AwsSigner::encode($v), array_keys($fields), $fields));
        $response = $this->send('iam', self::CERT_REGION, 'POST', $base.'/', [], $body, ['Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8']);

        return AwsClient::xml($response->body());
    }

    // ---------------------------------------------------------------- ACM

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function acm(string $action, array $body): array
    {
        $base = self::override('aws') ?? 'https://acm.'.self::CERT_REGION.'.amazonaws.com';
        $response = $this->send('acm', self::CERT_REGION, 'POST', $base.'/', [], (string) json_encode($body, JSON_UNESCAPED_SLASHES), [
            'Content-Type' => 'application/x-amz-json-1.1',
            'X-Amz-Target' => 'CertificateManager.'.$action,
        ]);
        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }

    // ---------------------------------------------------------------- signing and sending

    /**
     * @param  array<string, string>  $query
     * @param  array<string, string>  $headers
     */
    private function send(string $service, string $region, string $method, string $url, array $query, string $body, array $headers): Response
    {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        $port = $parts['port'] ?? null;
        $path = (string) ($parts['path'] ?? '/');
        $queryString = self::query($query);

        for ($try = 1; ; $try++) {
            $at = now();
            $signed = [
                'host' => $host.($port !== null ? ':'.$port : ''),
                'x-amz-date' => AwsSigner::amzDate($at),
                'x-amz-content-sha256' => hash('sha256', $body),
            ];
            foreach ($headers as $name => $value) {
                $lower = strtolower($name);
                if ($lower === 'content-type' || str_starts_with($lower, 'x-amz-')) {
                    $signed[$lower] = $value;
                }
            }
            $authorization = (new AwsSigner($this->keyId, $this->secret))->authorization($method, $path === '' ? '/' : $path, $queryString, $signed, $body, $region, $service, $at);
            // The content type goes once, with the body: sent twice, it no longer matches what was signed.
            $type = $signed['content-type'] ?? null;
            $send = array_filter([...$headers, ...$signed, 'Authorization' => $authorization], fn (string $name) => ! in_array(strtolower($name), ['host', 'content-type'], true), ARRAY_FILTER_USE_KEY);

            try {
                $request = Http::withHeaders($send)->timeout(self::TIMEOUT)->connectTimeout(10);
                if ($body !== '' || $type !== null) {
                    $request = $request->withBody($body, $type ?? 'application/octet-stream');
                }
                $response = $request->send($method, $url.($queryString === '' ? '' : '?'.$queryString));
            } catch (ConnectionException) {
                if ($try < self::TRIES) {
                    Sleep::for(500 * $try)->milliseconds();

                    continue;
                }
                throw new ServerlessFailed(__('AWS couldn’t be reached. Try again in a few minutes.'));
            }

            if ($response->successful()) {
                return $response;
            }
            $code = AwsClient::errorCode($response) ?? self::xmlCode($response);
            $busy = $response->status() === 429 || $response->status() >= 500 || in_array($code, self::THROTTLED, true);
            if ($busy && $try < self::TRIES) {
                Sleep::for(1000 * $try)->milliseconds();

                continue;
            }

            throw self::failure($response, $code);
        }
    }

    private static function failure(Response $response, ?string $code): ServerlessFailed
    {
        $json = $response->json();
        $said = is_array($json) ? ($json['message'] ?? $json['Message'] ?? null) : null;
        if (! is_string($said)) {
            $xml = AwsClient::xml($response->body());
            $error = $xml['Error'] ?? $xml['Errors']['Error'] ?? $xml;
            $said = is_array($error) && is_string($error['Message'] ?? null) ? $error['Message'] : null;
        }
        $status = $response->status();

        $message = match (true) {
            in_array($code, ['InvalidClientTokenId', 'UnrecognizedClientException', 'InvalidAccessKeyId', 'AuthFailure'], true) => __('AWS doesn’t know this access key. Check it’s still active in IAM.'),
            $code === 'SignatureDoesNotMatch' => __('AWS says the secret access key doesn’t match the access key ID.'),
            in_array($code, ['AccessDenied', 'AccessDeniedException', 'UnauthorizedOperation'], true) => preg_match('/perform: ([a-z0-9-]+:[A-Za-z0-9]+)/', (string) $said, $m) === 1
                ? __('This access key isn’t allowed to use :action. Add it to the key’s IAM policy (the serverless policy is on the app’s Settings tab).', ['action' => $m[1]])
                : __('This access key isn’t allowed to do that: :said', ['said' => rtrim((string) $said, '.').'.']),
            is_string($said) && $said !== '' => __('AWS said: :said', ['said' => rtrim($said, '.').'.']),
            default => __('AWS turned the request down (:status:code).', ['status' => $status, 'code' => $code === null ? '' : ', '.$code]),
        };

        return new ServerlessFailed((string) $message, $code, $status);
    }

    private static function xmlCode(Response $response): ?string
    {
        $xml = AwsClient::xml($response->body());
        $code = $xml['Code'] ?? $xml['Error']['Code'] ?? null;

        return is_string($code) && $code !== '' ? $code : null;
    }

    /** @param  array<string, string>  $query */
    private static function query(array $query): string
    {
        ksort($query);
        $pairs = [];
        foreach ($query as $key => $value) {
            $pairs[] = AwsSigner::encode((string) $key).'='.AwsSigner::encode($value);
        }

        return implode('&', $pairs);
    }

    private static function override(string $key): ?string
    {
        $value = config('serverless.endpoints.'.$key);

        return is_string($value) && $value !== '' ? rtrim($value, '/') : null;
    }

    /** Text for an XML element. */
    public static function x(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
