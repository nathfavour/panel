<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One deploy of a serverless app: the build on a machine (its job's log),
 * then what the panel did at the provider. A rollback is a deploy of its own
 * that put an earlier version back.
 *
 * @property int $id
 * @property int $serverless_app_id
 * @property int $number
 * @property string $state queued, building, activating, succeeded, failed or cancelled
 * @property string $trigger manual, push or rollback
 * @property string|null $branch
 * @property string|null $commit
 * @property string|null $message
 * @property string|null $daemon_job_id
 * @property int|null $machine_id
 * @property string|null $version
 * @property array<string, mixed>|null $output
 * @property list<string>|null $log
 * @property string|null $error
 * @property int|null $rollback_of
 * @property int|null $user_id
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ServerlessApp $app
 * @property-read DaemonJob|null $job
 * @property-read Machine|null $machine
 * @property-read User|null $user
 */
class ServerlessDeployment extends Model
{
    public const string QUEUED = 'queued';

    public const string BUILDING = 'building';

    public const string ACTIVATING = 'activating';

    public const string SUCCEEDED = 'succeeded';

    public const string FAILED = 'failed';

    public const string CANCELLED = 'cancelled';

    public const array RUNNING = [self::QUEUED, self::BUILDING, self::ACTIVATING];

    public const string MANUAL = 'manual';

    public const string PUSH = 'push';

    public const string ROLLBACK = 'rollback';

    private const int LOG_LINES = 200;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'output' => 'array',
            'log' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ServerlessApp, $this> */
    public function app(): BelongsTo
    {
        return $this->belongsTo(ServerlessApp::class, 'serverless_app_id');
    }

    /** @return BelongsTo<DaemonJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(DaemonJob::class, 'daemon_job_id');
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function finished(): bool
    {
        return ! in_array($this->state, self::RUNNING, true);
    }

    /** Adds a line to what the panel did, and saves. */
    public function note(string $line): void
    {
        $log = [...($this->log ?? []), $line];
        $this->forceFill(['log' => array_slice($log, -self::LOG_LINES)])->save();
    }

    public function fail(string $error): void
    {
        $this->forceFill(['state' => self::FAILED, 'error' => mb_substr($error, 0, 2000), 'finished_at' => now()])->save();
    }
}
