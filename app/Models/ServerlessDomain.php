<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A custom domain on a serverless app. On Cloudflare it's a Workers custom
 * domain, live as soon as it's added. On AWS it waits for its certificate
 * (pending until ACM has checked the DNS record) and then goes on the
 * CloudFront distribution.
 *
 * @property int $id
 * @property int $serverless_app_id
 * @property string $hostname
 * @property string $state pending, active or failed
 * @property string|null $external_id
 * @property list<array{type: string, name: string, value: string, purpose: string}>|null $records
 * @property string|null $error
 * @property CarbonImmutable|null $checked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ServerlessApp $app
 */
class ServerlessDomain extends Model
{
    public const string PENDING = 'pending';

    public const string ACTIVE = 'active';

    public const string FAILED = 'failed';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'records' => 'array',
            'checked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ServerlessApp, $this> */
    public function app(): BelongsTo
    {
        return $this->belongsTo(ServerlessApp::class, 'serverless_app_id');
    }
}
