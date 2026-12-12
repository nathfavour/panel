<?php

use App\Jobs\Serverless\CheckServerlessDomains;
use App\Models\ChatPost;
use App\Support\Edition;
use App\Support\InstallPing;
use App\Support\SchedulerHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn () => Cache::forever(SchedulerHeartbeat::KEY, now()->timestamp))->everyMinute()->name('scheduler-heartbeat');

Schedule::command('backups:run-due')->hourly()->withoutOverlapping();
Schedule::command('projects:tick')->everyMinute()->withoutOverlapping(5);
Schedule::command('logs:prune')->hourly()->withoutOverlapping();
Schedule::command('traffic:roll-up')->everyTenMinutes()->withoutOverlapping(10);
Schedule::command('logs:flush-buffers')->everyMinute()->withoutOverlapping(5);
Schedule::command('view-as:close-stale')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('imports:tidy')->everyFiveMinutes()->withoutOverlapping();
// Serverless apps' custom domains on AWS: a certificate ACM has issued goes on CloudFront.
Schedule::job(new CheckServerlessDomains)->everyTwoMinutes()->name('serverless-domains')->withoutOverlapping(10);
Schedule::command('monitors:run')->everyThirtySeconds()->withoutOverlapping(5)->runInBackground();
Schedule::command('monitors:run --prune')->dailyAt('03:17')->withoutOverlapping();
Schedule::command('model:prune', ['--model' => [ChatPost::class]])->dailyAt('03:29')->withoutOverlapping();
Schedule::command('machines:watch')->everyMinute()->withoutOverlapping(5);
Schedule::command('integrations:incidents')->everyMinute()->withoutOverlapping(5);
Schedule::command('integrations:metrics')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('maintenance:tick')->everyMinute()->withoutOverlapping(5);
Schedule::command('updates:check-due')->hourlyAt(23)->withoutOverlapping(30);
Schedule::command('updates:tick')->everyMinute()->withoutOverlapping(5);
// The CVE watcher: free feeds (OSV, CISA KEV, NVD, EPSS) against every connected machine's waiting updates, emails and the Discord feed.
Schedule::command('images:check')->everyFifteenMinutes()->withoutOverlapping(30)->runInBackground();
Schedule::command('security:cves')->everyFifteenMinutes()->withoutOverlapping(30)->runInBackground();
Schedule::command('domains:check')->everyMinute()->withoutOverlapping(5);
Schedule::command('email-domains:recheck')->dailyAt('04:19')->withoutOverlapping();
Schedule::command('workflows:tick')->everyThirtySeconds()->withoutOverlapping(5);
Schedule::command('agents:dispatch')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('workflows:tick --prune')->dailyAt('03:23')->withoutOverlapping();
Schedule::command('summaries:send')->weeklyOn(1, '07:41')->withoutOverlapping();
Schedule::command('plans:expire-manual')->hourly()->withoutOverlapping();
Schedule::command('plans:end-grace')->hourly()->withoutOverlapping();
Schedule::command('deploy-sources:prune')->hourly()->withoutOverlapping();
Schedule::command('deploys:release-waiting')->everyMinute()->withoutOverlapping(5);
Schedule::command('apps:run-schedules')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('apps:autoscale')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('apps:cloud-cleanup')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('ssh-access:end')->everyMinute()->withoutOverlapping(5);

if (Edition::selfHosted()) {
    Schedule::command('daemon:sync-releases')->hourlyAt(29)->withoutOverlapping();
    Schedule::command('panel:check-updates')->hourlyAt(41)->withoutOverlapping();
    Schedule::command('panel:check-health')->hourlyAt(47)->withoutOverlapping();
}

if (InstallPing::enabled()) {
    Schedule::command('install:ping')->dailyAt(InstallPing::dailyAt())->withoutOverlapping(30);
}
