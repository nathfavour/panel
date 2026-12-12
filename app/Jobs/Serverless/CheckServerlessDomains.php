<?php

namespace App\Jobs\Serverless;

use App\Models\ServerlessApp;
use App\Models\ServerlessDomain;
use App\Support\Serverless\ServerlessFailed;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Moves pending custom domains on: once ACM has issued a certificate, it
 * goes on the app's CloudFront distribution. Scheduled every few minutes,
 * and run straight away when someone presses Check on the domain.
 */
class CheckServerlessDomains implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    // ACM gives up on a certificate it can't validate after 72 hours.
    private const int GIVE_UP_HOURS = 73;

    public function __construct(public ?int $appId = null) {}

    public function handle(): void
    {
        $apps = ServerlessApp::query()
            ->when($this->appId !== null, fn ($q) => $q->whereKey($this->appId))
            ->where(fn ($q) => $q->whereHas('domains', fn ($d) => $d->where('state', ServerlessDomain::PENDING))
                ->orWhere('resources', 'like', '%old_certificate_arn%'))
            ->get();
        foreach ($apps as $app) {
            $domain = $app->domains()->where('state', ServerlessDomain::PENDING)->orderBy('id')->first() ?? $app->domains()->first();
            if ($domain === null) {
                continue;
            }
            try {
                $app->target()->checkDomain($app, $domain);
            } catch (ServerlessFailed $e) {
                $app->domains()->where('state', ServerlessDomain::PENDING)->update(['error' => $e->getMessage(), 'checked_at' => now()]);
            }
            $app->domains()->where('state', ServerlessDomain::PENDING)->where('created_at', '<', now()->subHours(self::GIVE_UP_HOURS))
                ->update(['state' => ServerlessDomain::FAILED, 'error' => __('The certificate wasn’t validated within 72 hours. Check the DNS records, then remove the domain and add it again.')]);
        }
    }
}
