<?php

namespace App\Models;

use App\Support\Serverless\Targets\AwsLambda;
use App\Support\Serverless\Targets\AwsStatic;
use App\Support\Serverless\Targets\CloudflareWorkers;
use App\Support\Serverless\Targets\Target;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A repository built on one of the workspace's machines and deployed to
 * Cloudflare Workers, AWS Lambda, or S3 and CloudFront. What ServerOS made
 * at the provider is kept in `resources`, so later deploys, rollbacks and
 * domains change the same things.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property string $slug
 * @property string $framework nextjs or static
 * @property string $provider cloudflare or aws
 * @property int|null $integration_id
 * @property string|null $region
 * @property int|null $builder_machine_id
 * @property string $repo
 * @property string $branch
 * @property string|null $base_dir
 * @property string|null $install_command
 * @property string|null $build_command
 * @property string|null $output_dir
 * @property string $node_version
 * @property bool $spa
 * @property bool $deploy_on_push
 * @property list<array{key: string, value: string}>|null $env
 * @property array<string, mixed>|null $resources
 * @property string|null $url
 * @property int|null $live_deployment_id
 * @property string $state new, live, failed or removing
 * @property string|null $error
 * @property int|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Workspace $workspace
 * @property-read Integration|null $integration
 * @property-read Machine|null $builder
 * @property-read ServerlessDeployment|null $liveDeployment
 */
#[Hidden(['env'])]
class ServerlessApp extends Model
{
    public const string NEXTJS = 'nextjs';

    public const string STATIC = 'static';

    public const array FRAMEWORKS = [self::NEXTJS, self::STATIC];

    public const string CLOUDFLARE = 'cloudflare';

    public const string AWS = 'aws';

    public const array PROVIDERS = [self::CLOUDFLARE, self::AWS];

    public const array NODE_VERSIONS = ['20', '22', '24'];

    public const string NEW = 'new';

    public const string LIVE = 'live';

    public const string FAILED = 'failed';

    public const string REMOVING = 'removing';

    protected $guarded = [];

    protected $attributes = [
        'node_version' => '22',
        'state' => self::NEW,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'spa' => 'boolean',
            'deploy_on_push' => 'boolean',
            'env' => 'encrypted:array',
            'resources' => 'array',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<Integration, $this> */
    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    /** @return BelongsTo<Machine, $this> */
    public function builder(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'builder_machine_id');
    }

    /** @return HasMany<ServerlessDeployment, $this> */
    public function deployments(): HasMany
    {
        return $this->hasMany(ServerlessDeployment::class);
    }

    /** @return HasMany<ServerlessDomain, $this> */
    public function domains(): HasMany
    {
        return $this->hasMany(ServerlessDomain::class);
    }

    /** @return BelongsTo<ServerlessDeployment, $this> */
    public function liveDeployment(): BelongsTo
    {
        return $this->belongsTo(ServerlessDeployment::class, 'live_deployment_id');
    }

    public function target(): Target
    {
        return match (true) {
            $this->provider === self::CLOUDFLARE => app(CloudflareWorkers::class),
            $this->framework === self::NEXTJS => app(AwsLambda::class),
            default => app(AwsStatic::class),
        };
    }

    /** Where it runs, in a few words: "Next.js on AWS Lambda". */
    public function kindLabel(): string
    {
        return self::labelFor($this->framework, $this->provider);
    }

    public static function labelFor(string $framework, string $provider): string
    {
        return (string) __(match ($framework.'/'.$provider) {
            'nextjs/cloudflare' => 'Next.js on Cloudflare Workers',
            'nextjs/aws' => 'Next.js on AWS Lambda',
            'static/cloudflare' => 'Static site on Cloudflare',
            default => 'Static site on S3 and CloudFront',
        });
    }

    /**
     * Certificates the app no longer uses, waiting to be deleted once
     * CloudFront lets go of them.
     *
     * @return list<string>
     */
    public function staleCertificates(): array
    {
        $list = $this->resources['stale_certificates'] ?? [];

        return is_array($list) ? array_values(array_filter($list, fn ($arn) => is_string($arn) && $arn !== '')) : [];
    }

    public function resource(string $key): ?string
    {
        $value = $this->resources[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param  array<string, string|list<string>|null>  $values  null forgets the key */
    public function remember(array $values): void
    {
        $this->forceFill(['resources' => array_filter([...($this->resources ?? []), ...$values], fn ($v) => $v !== null)])->save();
    }

    /** @return array<string, string> the app's settings, by name */
    public function settings(): array
    {
        $out = [];
        foreach ($this->env ?? [] as $row) {
            if ($row['key'] !== '') {
                $out[$row['key']] = $row['value'];
            }
        }

        return $out;
    }

    /** The newest deploy that hasn't finished, if any. */
    public function running(): ?ServerlessDeployment
    {
        return $this->deployments()->whereIn('state', ServerlessDeployment::RUNNING)->latest('id')->first();
    }
}
