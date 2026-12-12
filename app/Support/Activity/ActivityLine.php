<?php

namespace App\Support\Activity;

use App\Models\Activity;
use App\Support\Audit\AuditContext;
use App\Support\Deploys\AppNodes;
use App\Support\Deploys\DeployHooks;
use App\Support\Deploys\DeployOnPush;
use App\Support\Monitors\MonitorAlerts;
use Closure;
use Illuminate\Support\Carbon;

final class ActivityLine
{
    /** @return array{verb: string, subject: string|null, after: string|null, detail: string|null, mono: bool, tone: string, leads: bool} */
    public static function describe(Activity $a, bool $details): array
    {
        $meta = $a->meta ?? [];
        $out = ['verb' => $a->action, 'subject' => $a->subject, 'after' => null, 'detail' => null, 'mono' => false, 'tone' => 'neutral', 'leads' => false];
        $t = fn (string $text, array $values = []): string => is_string($line = __($text, $values)) ? $line : $text;
        $set = function (string $verb, ?string $after = null, string $tone = 'neutral') use (&$out, $t): void {
            $out['verb'] = $t($verb);
            $out['after'] = $after === null ? null : $t($after);
            $out['tone'] = $tone;
        };
        // An app's copies on other machines too, by name.
        $elsewhere = fn (array $meta): string => is_array($meta['nodes'] ?? null) && $meta['nodes'] !== []
            ? ', '.$t('also on :machines', ['machines' => implode(', ', array_map('strval', $meta['nodes']))])
            : '';

        match ($a->action) {
            'service.deploy' => $set(($meta['retry'] ?? false) ? 'deployed again' : (($meta['no_cache'] ?? false) ? 'rebuilt from scratch' : 'deployed'), isset($meta['upload'])
                ? $t('from :file', ['file' => $meta['upload']])
                : self::pushCause($meta['trigger'] ?? null, $t)),
            'service.rollback' => $set('rolled back', trim((isset($meta['commit']) && $meta['commit'] !== '' ? $t('to :commit', ['commit' => $meta['commit']]) : '').(($meta['data'] ?? false) ? $t(', with its data') : '')) ?: null, 'warn'),
            'service.start' => $set('started'),
            'service.stop' => $set('stopped', null, 'warn'),
            'service.restart' => $set('restarted'),
            'service.reload' => $set('reloaded'),
            'service.adopt' => $set('adopted'),
            'service.repair' => $set('repaired'),
            'service.image_update' => $set('updated the image of', isset($meta['image']) ? $t('(:image)', ['image' => (string) $meta['image']]) : null),
            'service.clone' => $set('cloned', isset($meta['as']) ? $t(($meta['data'] ?? false) ? 'as :name, with its data' : 'as :name', ['name' => $meta['as']]) : null),
            'service.hide' => $set('hid', 'from the panel'),
            'service.unhide' => $set('showed', 'in the panel again'),
            'service.logs_delete' => $set($a->subject ? 'deleted log lines from' : 'deleted log lines', trim(implode(', ', array_filter([
                $t((int) ($meta['count'] ?? 0) === 1 ? ':count line' : ':count lines', ['count' => number_format((int) ($meta['count'] ?? 0))]),
                isset($meta['selected']) ? $t('picked one by one') : null,
                isset($meta['service']) ? (string) $meta['service'] : null,
                match ($meta['level'] ?? null) {
                    'error' => $t('errors'), 'warn' => $t('warnings and errors'), default => null
                },
                isset($meta['range']) ? $t('the last :range', ['range' => (string) $meta['range']]) : null,
                ($meta['search'] ?? false) ? $t('matching a search') : null,
            ]))) ?: null, 'warn'),
            'service.logs_mute' => $set('stopped keeping logs from'),
            'service.logs_unmute' => $set('started keeping logs from'),
            'service.rename' => $set('renamed a service to', isset($meta['from']) ? $t('(was :name)', ['name' => $meta['from']]) : null),
            'service.remove' => $set('removed', ($meta['deleted_data'] ?? false) ? 'and deleted its data' : null, 'bad'),
            'console.command' => match ($meta['write'] ?? null) {
                true => $set('ran a query that can change data in', null, 'warn'),
                // Read-only mode guards against mistakes; the query box can still lift it.
                false => $set('ran a query in', '(read-only mode)'),
                default => $set('ran a command in'),
            },
            'file.write' => $set('saved'),
            'file.delete' => $set('deleted', null, 'warn'),
            'machine.connect' => $set('connected'),
            'machine.update' => $set(match (true) {
                isset($meta['packages']) => $t($meta['packages'] === 1 ? 'installed :count update on' : 'installed :count updates on', ['count' => $meta['packages']]),
                (bool) ($meta['security_only'] ?? false) => 'installed security updates on',
                default => 'installed updates on',
            }, isset($meta['protected']) ? $t('including updates that may restart :services', ['services' => implode(', ', array_slice(array_map('strval', (array) $meta['protected']), 0, 6))]) : null, isset($meta['protected']) ? 'warn' : 'neutral'),
            'machine.protect_services' => $set('changed the protected services on', ($meta['services'] ?? []) === [] ? $t('none now') : implode(', ', array_slice(array_map('strval', (array) $meta['services']), 0, 6))),
            'machine.packages_add' => $set($t('installed :packages on', ['packages' => implode(', ', array_slice(array_map('strval', (array) ($meta['packages'] ?? [])), 0, 6))]), null, 'warn'),
            'machine.reboot' => $set('restarted', null, 'warn'),
            'machine.docker_install' => $set('installed Docker on'),
            'machine.docker_prune' => $set('cleaned up Docker on', trim(implode(', ', array_filter([
                (int) ($meta['images'] ?? 0) > 0 ? $t((int) $meta['images'] === 1 ? '1 image' : ':count images', ['count' => (string) $meta['images']]) : null,
                (int) ($meta['volumes'] ?? 0) > 0 ? $t((int) $meta['volumes'] === 1 ? '1 volume' : ':count volumes', ['count' => (string) $meta['volumes']]) : null,
                ($meta['build_cache'] ?? false) ? $t('the build cache') : null,
            ]))) ?: null, 'warn'),
            'machine.restart_services' => $set($t('restarted :services on', ['services' => implode(', ', array_slice(array_map('strval', (array) ($meta['services'] ?? [])), 0, 6))]), null, 'warn'),
            'machine.firewall' => $set($t(($meta['action'] ?? null) === 'open' ? 'opened port :port on' : 'closed port :port on', ['port' => $meta['port'] ?? '']), null, ($meta['action'] ?? null) === 'open' ? 'warn' : 'neutral'),
            'machine.traffic' => $set(($meta['enabled'] ?? null) === true ? 'started counting site traffic on' : 'stopped counting site traffic on'),
            'machine.traffic_timing' => $set($t('added response times to :site’s access log on', ['site' => (string) ($meta['site'] ?? '')]), null, 'warn'),
            'machine.traffic_logging' => ($meta['action'] ?? null) === 'remove'
                ? $set($t('took ServerOS’s log out of :site’s config on', ['site' => (string) ($meta['site'] ?? '')]), null, 'warn')
                : $set($t('started logging :site on', ['site' => (string) ($meta['site'] ?? '')]), null, 'warn'),
            'machine.traffic_file' => ($meta['action'] ?? null) === 'remove'
                ? $set($t('stopped counting the log file :name on', ['name' => (string) ($meta['name'] ?? '')]))
                : $set($t('started counting the log file :name on', ['name' => (string) ($meta['name'] ?? '')])),
            'machine.tunnel' => $set(($meta['action'] ?? null) === 'up' ? 'put a Cloudflare Tunnel on' : 'took the Cloudflare Tunnel off', null, 'warn'),
            'machine.tailnet_join' => $set('started putting', isset($meta['tailnet']) ? $t('on the :tailnet tailnet', ['tailnet' => (string) $meta['tailnet']]) : $t('on the tailnet')),
            'machine.tailnet_key' => $set('made a one-off Tailscale key for', isset($meta['tailnet']) ? $t('to join :tailnet by hand', ['tailnet' => (string) $meta['tailnet']]) : null),
            'machine.tailnet_leave' => $set('took', isset($meta['tailnet']) ? $t('off the :tailnet tailnet', ['tailnet' => (string) $meta['tailnet']]) : $t('off the tailnet'), 'warn'),
            'machine.ssh_access.give' => $set('gave SSH access to', trim(implode(', ', array_filter([
                isset($meta['login']) ? $t('as :login', ['login' => (string) $meta['login']]) : null,
                isset($meta['expires']) ? $t('until :date', ['date' => (string) $meta['expires']]) : null,
                ($meta['waiting_key'] ?? false) ? $t('waiting for their key') : null,
            ]))) ?: null, 'warn'),
            'machine.ssh_access.request' => $set('asked for SSH access to', isset($meta['login']) ? $t('as :login', ['login' => (string) $meta['login']]) : null),
            'machine.ssh_access.key' => $set('added their SSH key to'),
            'machine.ssh_access.withdraw' => $set('withdrew their request for SSH access to'),
            'machine.ssh_access.approve' => $set('approved SSH access for', isset($meta['login']) ? $t('as :login', ['login' => (string) $meta['login']]) : null, 'warn'),
            'machine.ssh_access.decline' => $set('turned down SSH access for'),
            'machine.ssh_access.retry' => $set('tried again to give SSH access to'),
            'machine.ssh_access.revoke' => $set('removed SSH access for'),
            'machine.ssh_access.revoke_all' => $set('removed everyone’s SSH access to', isset($meta['count']) ? $t((int) $meta['count'] === 1 ? '(1 person)' : '(:count people)', ['count' => (string) $meta['count']]) : null, 'warn'),
            'machine.ssh_access.failed' => $set('didn’t get SSH access', null, 'bad'),
            'machine.ssh_access.end' => $set('lost SSH access'),
            'machine.remove' => $set('removed the machine', null, 'bad'),
            'machine.readme_write' => $set('asked ServerOS to write the readme again for'),
            'machine.server_create' => $set('made the server', trim(implode(' ', array_filter([
                isset($meta['provider']) ? $t('at :provider', ['provider' => (string) $meta['provider']]) : null,
                isset($meta['type'], $meta['location']) ? $t('(:type in :location)', ['type' => (string) $meta['type'], 'location' => (string) $meta['location']]) : null,
            ]))) ?: null),
            'machine.server_resize' => $set('started resizing', isset($meta['to']) ? $t(isset($meta['from']) ? 'from :from to :to' : 'to :to', ['from' => (string) ($meta['from'] ?? ''), 'to' => (string) $meta['to']]) : null, 'warn'),
            'machine.server_reboot' => $set('restarted', isset($meta['provider']) ? $t('through :provider', ['provider' => (string) $meta['provider']]) : null, 'warn'),
            'machine.server_power_cycle' => $set('power cycled', isset($meta['provider']) ? $t('through :provider', ['provider' => (string) $meta['provider']]) : null, 'warn'),
            'machine.server_delete' => $set('deleted the server of', isset($meta['provider']) ? $t(($meta['kept'] ?? false) ? 'at :provider, and kept the machine' : 'at :provider, and removed the machine', ['provider' => (string) $meta['provider']]) : null, 'bad'),
            'machine.snapshot_create' => $set('took a snapshot of', isset($meta['name']) ? $t('(:name)', ['name' => (string) $meta['name']]) : null),
            'machine.snapshot_delete' => $set('deleted a snapshot of', isset($meta['name']) ? $t('(:name)', ['name' => (string) $meta['name']]) : null, 'warn'),
            'machine.data_clear' => $set(match (array_keys(array_intersect_key($meta, array_flip(['logs', 'metrics', 'services'])))) {
                ['logs'] => isset($meta['skipped_services'])
                    ? $t((int) $meta['skipped_services'] === 1 ? 'deleted logs from 1 skipped service on' : 'deleted logs from :count skipped services on', ['count' => (string) $meta['skipped_services']])
                    : 'cleared logs on',
                ['metrics'] => 'cleared usage history on',
                ['services'] => 'cleared discovered services on',
                default => 'cleared collected data on',
            }, implode(', ', array_filter([
                isset($meta['logs']) ? $t((int) $meta['logs'] === 1 ? ':count log line' : ':count log lines', ['count' => self::compact((int) $meta['logs'])]) : null,
                isset($meta['metrics']) ? $t((int) $meta['metrics'] === 1 ? ':count usage reading' : ':count usage readings', ['count' => self::compact((int) $meta['metrics'])]) : null,
                isset($meta['services']) ? $t((int) $meta['services'] === 1 ? ':count discovered service' : ':count discovered services', ['count' => self::compact((int) $meta['services'])]) : null,
            ])) ?: null, 'warn'),
            'machine.move_in' => $set('moved in', isset($meta['from']) ? $t('from :name', ['name' => $meta['from']]) : null),
            'machine.move_out' => $set('moved out', isset($meta['to']) ? $t('to :name', ['name' => $meta['to']]) : null, 'warn'),
            'machine.log_skip' => $set(
                ($meta['services'] ?? 0) + ($meta['patterns'] ?? 0) === 0 ? 'stopped skipping logs on' : 'changed which logs never leave',
                ($meta['services'] ?? 0) + ($meta['patterns'] ?? 0) === 0 ? null : $t(':services services and :patterns patterns skipped', ['services' => (string) ($meta['services'] ?? 0), 'patterns' => (string) ($meta['patterns'] ?? 0)]),
            ),
            'machine.log_ip_masking' => $set(match ($meta['to'] ?? 'off') {
                'partial' => 'started masking IP addresses (partly) in logs from',
                'hash' => 'started masking IP addresses (hashed) in logs from',
                default => 'stopped masking IP addresses in logs from',
            }),
            'machine.policy' => $set('changed the policy of', isset($meta['to']) ? $t('to :name', ['name' => $meta['to']]) : null),
            'machine.daemon_update' => $set('approved a daemon update on', isset($meta['to']) ? $t('to :name', ['name' => $meta['to']]) : null),
            'machine.daemon_updated' => $set('is on a new daemon', isset($meta['to']) ? $t(':from to :to', ['from' => $meta['from'] ?? '', 'to' => $meta['to']]) : null, 'good'),
            'daemon.update_waiting' => $set('is waiting for approval', isset($meta['machines']) ? $t((int) $meta['machines'] === 1 ? 'on 1 machine' : 'on :count machines', ['count' => (string) $meta['machines']]) : null),
            'machine.metadata' => $set('changed the details of', isset($meta['fields']) ? implode(', ', array_map(fn ($f) => $t($f), (array) $meta['fields'])) : null),
            'machines.metadata' => $set('changed the details of', $t((int) ($meta['machines'] ?? 0) === 1 ? '1 machine' : ':count machines', ['count' => (string) ($meta['machines'] ?? 0)])),
            'machine.rename' => $set('renamed', isset($meta['from']) ? $t('from :name', ['name' => $meta['from']]) : null),
            'machine.environment' => $set('moved', isset($meta['to']) ? $t('to :name', ['name' => $t(ucfirst($meta['to']))]) : null),
            'machine.offline' => $set('stopped reporting', null, 'bad'),
            'machine.online' => $set('is reporting again', isset($meta['seconds']) ? $t('after :duration', ['duration' => MonitorAlerts::duration((int) $meta['seconds'])]) : null, 'good'),
            'machine.disk_full' => $set('is running out of disk', isset($meta['percent']) ? $t(':percent% full', ['percent' => $meta['percent']]) : null, 'warn'),
            'service.down' => $set('stopped unexpectedly', null, 'bad'),
            'service.up' => $set('is running again', isset($meta['seconds']) ? $t('after :duration', ['duration' => MonitorAlerts::duration((int) $meta['seconds'])]) : null, 'good'),
            'service.crash_loop' => $set('keeps restarting', isset($meta['restarts']) ? $t(':count restarts', ['count' => $meta['restarts']]) : null, 'bad'),
            'monitor.add' => $set('added the monitor'),
            'monitor.update' => $set('changed the monitor'),
            'monitor.pause' => $set('paused the monitor'),
            'status_page.fleet' => $set(($meta['enabled'] ?? false) ? 'updated the fleet status page' : 'turned off the fleet status page'),
            'issues.dismiss' => $set('marked as read', 'in Needs attention'),
            'monitor.resume' => $set('resumed the monitor'),
            'monitor.remove' => $set('deleted the monitor', null, 'bad'),
            'monitor.down' => $set('went down', null, 'bad'),
            'monitor.up' => $set('is back up', isset($meta['seconds']) ? $t('after :duration', ['duration' => MonitorAlerts::duration((int) $meta['seconds'])]) : null, 'good'),
            'backup.run' => $set('backed up'),
            'backup.failed' => $set('couldn’t be backed up', null, 'bad'),
            'backup.restore' => ($meta['undo'] ?? false)
                ? $set('undid the restore of', null, 'warn')
                : $set('restored', isset($meta['from']) ? $t('from the backup of :name', ['name' => $meta['from']]) : null, 'warn'),
            'backup.restore_failed' => $set('couldn’t be restored', null, 'bad'),
            'backups.schedule' => $set('set backups for', self::keeping($t, $meta, match ($meta['schedule'] ?? null) {
                'off' => $t('to manual only'),
                null => null,
                default => $t(isset($meta['destination']) ? 'to :schedule to :destination' : 'to :schedule', ['schedule' => $t($meta['schedule']), 'destination' => $meta['destination'] ?? '']),
            })),
            'backup_destination.add' => $set('added the backup destination'),
            'backup_destination.remove' => $set('removed the backup destination', null, 'bad'),
            'status_page.publish' => $set('published the status page'),
            'status_page.unpublish' => $set('took down the status page', null, 'warn'),
            'status_page.update' => $set('changed the status page'),
            'status_page.incident_open' => $set('posted an incident:', null, 'warn'),
            'status_page.incident_update' => $set('posted an update on', null),
            'status_page.incident_resolve' => $set('resolved the incident', null),
            'status_page.incident_delete' => $set('deleted the incident', null, 'warn'),
            'plan.set_by_serveros' => $set($a->subject ? 'moved the workspace to' : 'took the workspace off its plan', $a->subject ? trim(($meta['interval'] ?? '').(isset($meta['until']) ? $t(', until :until', ['until' => $meta['until']]) : '')) ?: null : null),
            'plan.manual_ended' => $set('ended', 'when its time ran out', 'warn'),
            'plan.payment_failed' => $set('couldn’t renew', isset($meta['until']) ? $t('because the payment didn’t go through; it ends on :until unless it’s paid', ['until' => $meta['until']]) : 'because the payment didn’t go through', 'warn'),
            'plan.ended' => $set('ended', match ($meta['reason'] ?? null) {
                'unpaid' => 'because the renewal was never paid',
                'cancelled', 'expired' => 'because the subscription was cancelled',
                default => null,
            }, 'bad'),
            'plan.trial_extended' => $set('extended the trial', isset($meta['days'], $meta['until']) ? $t('by :days days, to :until', ['days' => $meta['days'], 'until' => $meta['until']]) : null, 'good'),
            'member.invite' => $set('invited', isset($meta['role']) ? $t('as :role', ['role' => $t($meta['role'])]) : null),
            'member.uninvite' => $set('cancelled the invite for'),
            'member.role' => ($meta['via'] ?? null) === 'sso_sync'
                ? $set($t('got the :role role from their SSO groups', ['role' => $t((string) ($meta['role'] ?? ''))]), isset($meta['from']) ? $t('(was :role)', ['role' => $t($meta['from'])]) : null)
                : $set('gave', isset($meta['role']) ? $t('the :role role', ['role' => $t($meta['role'])]) : 'a new role'),
            'role.create' => $set('added the role'),
            'role.update' => $set('changed the role'),
            'role.delete' => $set('deleted the role', null, 'warn'),
            'security.two_factor_on' => $set('required two-factor sign-in for everyone', null, 'good'),
            'security.two_factor_off' => $set('stopped requiring two-factor sign-in', null, 'warn'),
            'activity.export' => $set('exported the activity log', ($meta['filtered'] ?? false) ? 'with filters' : null),
            'workspace.rename' => $set('renamed the workspace to', isset($meta['from']) ? $t('(was :name)', ['name' => $meta['from']]) : null),
            'workspace.logo' => $set('changed the workspace logo'),
            'workspace.logo_remove' => $set('removed the workspace logo'),
            'workspace.theme_publish' => $set('published a new dashboard theme'),
            'workspace.theme_off' => $set('went back to the standard dashboard look'),
            'workspace.theme_image' => $set('uploaded a dashboard theme image'),
            'workspace.theme_image_remove' => $set('deleted a dashboard theme image'),
            'workspace.theme_share' => $set('shared the dashboard theme as'),
            'workspace.theme_unshare' => $set('stopped sharing the dashboard theme'),
            'workspace.theme_import' => $set('added the shared theme'),
            'workspace.log_storage_update' => $set(($meta['added'] ?? false) ? 'added a log database at' : 'changed the log database at', isset($meta['prune']) ? ($meta['prune'] ? 'to delete lines after the plan’s retention' : 'to keep lines until you delete them') : null),
            'workspace.log_storage_enable' => $set('started keeping logs in the database at', null, 'good'),
            'workspace.log_storage_disable' => $set('stopped keeping logs in the database at', 'so new lines go to ServerOS again', 'warn'),
            'workspace.log_storage_remove' => $set('removed the log database at', null, 'warn'),
            'workspace.license_add' => $set('added the ServerOS Business license for', null, 'good'),
            'workspace.license_remove' => $set('removed the ServerOS Business license for', null, 'warn'),
            'workspace.delete' => $set('deleted the workspace', null, 'bad'),
            'panel.update' => $set('started updating ServerOS to', null),
            'panel.backups' => $set('changed the backup schedule of'),
            'panel.updated' => $set('is on', $t(':to, updated from :from', ['to' => $meta['to'] ?? '', 'from' => $meta['from'] ?? '']), 'good'),
            'panel.mail_test' => ($meta['failed'] ?? false) ? $set('couldn’t send a test email to', null, 'bad') : $set('sent a test email to'),
            'panel.update_failed' => $set('couldn’t update', $t('to :version', ['version' => $meta['version'] ?? '']), 'bad'),
            'panel.certificate_expiring' => ($meta['expired'] ?? false)
                ? $set('has an expired HTTPS certificate', null, 'bad')
                : $set('has an HTTPS certificate that expires', $t('in :days days', ['days' => $meta['days'] ?? 0]), 'warn'),
            'machine_group.create' => $set('created the machine group'),
            'machine_group.update' => match (true) {
                isset($meta['from']) => $set('renamed a machine group to', $t('(was :name)', ['name' => $meta['from']])),
                isset($meta['policy']) => $set('changed the policy of the machine group', $t('to :name', ['name' => $meta['policy']])),
                default => $set('changed which machines are in the group'),
            },
            'machine_policy.create' => $set('created the machine policy'),
            'machine_policy.update' => $set('changed the machine policy', isset($meta['machines']) ? $t((int) $meta['machines'] === 1 ? '1 machine follows it' : ':count machines follow it', ['count' => (string) $meta['machines']]) : null),
            'machine_policy.default' => $set('made the default machine policy'),
            'machine_policy.reorder' => $set('changed which machine policy comes first'),
            'import.create' => $set(($meta['source'] ?? null) === 'file' ? 'started an import from the Dokploy export' : 'started an import from Dokploy at'),
            'import.update' => isset($meta['machine'])
                ? $set('chose the machine for the import from', $t('(:name)', ['name' => $meta['machine']]))
                : $set('cleared the machine for the import from'),
            'import.read' => $set(($meta['source'] ?? null) === 'file' ? 'read the import again from the Dokploy export' : 'read the import again from Dokploy at'),
            'import.delete' => $set('discarded the import from', null, 'warn'),
            'import.move' => $set('started moving the services from'),
            'import.service' => $set('started moving', isset($meta['as']) ? $t('from Dokploy, as :name in :project', ['name' => $meta['as'], 'project' => $meta['project'] ?? '']) : null),
            'import.failed' => $set('couldn’t move', $t('from Dokploy'), 'bad'),
            'import.copy' => $set('started copying the databases’ data from'),
            'import.data' => $set('copied the data of', $t('from Dokploy').(is_string($meta['note'] ?? null) ? ' ('.$meta['note'].')' : '')),
            'tag.create' => $set('created the tag'),
            'tag.update' => isset($meta['from'])
                ? $set('renamed a tag to', $t('(was :name)', ['name' => $meta['from']]))
                : $set('changed the tag'),
            'tag.merge' => $set('merged a tag into', isset($meta['from']) ? $t('(was :name)', ['name' => $meta['from']]) : null),
            'tag.delete' => $set('deleted the tag', null, 'warn'),
            'tags.assign' => $set('changed the tags of', $t(($meta['type'] ?? '') === 'project'
                ? ((int) ($meta['count'] ?? 0) === 1 ? '1 project' : ':count projects')
                : ((int) ($meta['count'] ?? 0) === 1 ? '1 machine' : ':count machines'), ['count' => (string) ($meta['count'] ?? 0)])),
            'machine_policy.delete' => $set('deleted the machine policy', null, 'warn'),
            'machine_group.delete' => $set('deleted the machine group', null, 'warn'),
            'service_group.create' => $set('created the service group'),
            'service_group.update' => isset($meta['from'])
                ? $set('renamed a service group to', $t('(was :name)', ['name' => $meta['from']]))
                : $set('changed which services are in the group'),
            'service_group.delete' => $set('deleted the service group', null, 'warn'),
            'billing.receipts' => $set('changed where billing receipts go'),
            'cloud.order' => $set('ordered the Cloud server', isset($meta['size']) ? $t('(:size)', ['size' => $meta['size']]) : null),
            'cloud.delete' => $set('deleted the Cloud server', null, 'warn'),
            'cloud.suspend' => $set('was stopped for a payment', null, 'bad'),
            'cloud.resume' => $set('was paid for and started again', null, 'good'),
            'cloud.throttle' => $set('used its transfer for the month and was slowed down', null, 'warn'),
            'cloud.end' => $set('was deleted when its cancelled subscription ran out', null, 'warn'),
            'cloud.cancel' => $set('cancelled the Cloud server', isset($meta['until']) ? $t('(runs until :date)', ['date' => $meta['until']]) : null, 'warn'),
            'cloud.keep' => $set('kept the Cloud server running'),
            'project.create' => $set('created the project'),
            'project.delete' => $set('deleted the project', null, 'warn'),
            'project.link' => $set('connected', $t('in a project')),
            'project.resource' => $set('added'),
            'project.add' => $set('added'),
            'project.remove' => $set('took', null, 'warn'),
            'project.rename' => $set('renamed a project to', isset($meta['from']) ? $t('(was :name)', ['name' => $meta['from']]) : null),
            'project.unlink' => $set('disconnected', $t('in a project'), 'warn'),
            'project.environment' => $set('made the environment', isset($meta['from']) ? $t('(a copy of :name)', ['name' => $meta['from']]) : null),
            'project.environment_update' => $set('changed the environment'),
            'project.environment_delete' => $set('deleted the environment', null, 'warn'),
            'project.refresh' => $set('copied data into', isset($meta['from']) ? $t('from :name', ['name' => $meta['from']]) : null),
            'project.promote' => $set('promoted'),
            'project.settings' => $set('changed the settings of'),
            'app.variables' => $set('changed the settings of'),
            'project.previews' => $set(($meta['enabled'] ?? false) ? 'turned on pull request previews for' : 'turned off pull request previews for'),
            'project.preview' => $set('opened a preview for pull request', isset($meta['commit']) ? $t('at :commit', ['commit' => $meta['commit']]) : null),
            'project.preview_update' => $set('updated the preview for pull request', isset($meta['commit']) ? $t('to :commit', ['commit' => $meta['commit']]) : null),
            'project.preview_closed' => $set('removed the preview for pull request', null, 'warn'),
            'project.preview_skipped' => $set('skipped a preview for pull request', $meta['reason'] ?? null, 'warn'),
            'github.code_repository' => $set('chose where the workspace’s code goes:', isset($meta['branch']) ? $t('on :branch', ['branch' => (string) $meta['branch']]) : null),
            'github.machine_readme' => $set('added a machine’s readme to', isset($meta['number']) ? $t('as pull request #:number', ['number' => (string) $meta['number']]) : null),
            'github.code_pull_request' => $set(($meta['updated'] ?? false) ? 'updated the workspace’s code in' : 'sent the workspace’s code to', isset($meta['number']) ? $t('as pull request #:number', ['number' => (string) $meta['number']]) : null),
            'member.join' => ($meta['via'] ?? null) === 'scim'
                ? $set('added', isset($meta['role']) ? $t('to the workspace as :role', ['role' => $t($meta['role'])]) : 'to the workspace', 'good')
                : $set('joined the workspace', match (true) {
                    ($meta['via'] ?? null) === 'google_domain' && isset($meta['role'], $meta['domain']) => $t('as :role, signed in with Google on :domain', ['role' => $t($meta['role']), 'domain' => $meta['domain']]),
                    ($meta['via'] ?? null) === 'sso' && isset($meta['role']) => $t('as :role, signed in with SSO', ['role' => $t($meta['role'])]),
                    isset($meta['role']) => $t('as :role', ['role' => $t($meta['role'])]),
                    default => null,
                }, 'good'),
            'member.request' => $set('asked to join the workspace', isset($meta['domain']) ? $t('after signing in with Google on :domain', ['domain' => $meta['domain']]) : null),
            'member.request_approve' => $set('let in', isset($meta['role']) ? $t('as :role, who asked to join with Google', ['role' => $t($meta['role'])]) : null, 'good'),
            'member.request_deny' => $set('turned down the request to join from', null, 'warn'),
            'email_domain.add' => $set('added the domain', null),
            'email_domain.verified' => $set('verified the domain', null, 'good'),
            'email_domain.unverified' => $set($a->byPerson() ? 'checked' : 'is no longer verified', $a->byPerson() ? 'and its TXT record is gone, so it’s no longer verified' : 'because its TXT record is gone', 'warn'),
            'email_domain.remove' => $set('removed the domain', null, 'warn'),
            'sign_in.domain_join' => $set(match ($meta['mode'] ?? null) {
                'auto' => 'let anyone on the workspace’s domains join',
                'request' => 'let anyone on the workspace’s domains ask to join',
                default => 'stopped people on the workspace’s domains joining without an invite',
            }, isset($meta['role']) && ($meta['mode'] ?? null) === 'auto' ? $t('as :role', ['role' => $t($meta['role'])]) : null),
            'sign_in.require_google_on' => $set('required Google sign-in on the workspace’s domains', null, 'good'),
            'sign_in.require_google_off' => $set('stopped requiring Google sign-in', null, 'warn'),
            'sso.connection_create' => $set('set up the SSO connection', match ($meta['type'] ?? null) {
                'saml' => 'over SAML', 'oidc' => 'over OpenID Connect', default => null,
            }),
            'sso.connection_update' => $set('changed the SSO connection'),
            'sso.connection_delete' => $set('removed the SSO connection', null, 'warn'),
            'sso.connection_enable' => $set('turned on SSO sign-in with', null, 'good'),
            'sso.connection_disable' => $set('turned off SSO sign-in with', null, 'warn'),
            'sso.connection_test' => ($meta['ok'] ?? false)
                ? $set('ran a test sign-in with', 'and it worked', 'good')
                : $set('ran a test sign-in with', 'and it didn’t work', 'warn'),
            'sso.require_on' => $set('required SSO sign-in for members', null, 'good'),
            'sso.require_off' => $set('stopped requiring SSO sign-in', null, 'warn'),
            'sso.role_mapping_add' => $set('mapped the SSO group', isset($meta['role']) ? $t('to the :role role', ['role' => $t($meta['role'])]) : null),
            'sso.role_mapping_update' => $set('changed the role for the SSO group', isset($meta['role']) ? $t('to :role', ['role' => $t($meta['role'])]) : null),
            'sso.role_mapping_remove' => $set('stopped mapping the SSO group', 'to a role', 'warn'),
            'sso.encryption_rotation_start' => $set('started a new encryption certificate for'),
            'sso.encryption_rotation_finish' => $set('retired the old encryption certificate of', null, 'warn'),
            'sso.identity_unlink' => $set('unlinked the SSO sign-in of', isset($meta['connection']) ? $t('from :name', ['name' => $meta['connection']]) : null, 'warn'),
            'sso.identities_reset' => $set('changed the identity provider or certificate behind', $t('so :count people with accounts of their own link again at their next sign-in', ['count' => (string) ($meta['count'] ?? 0)]), 'warn'),
            'sso.identity_link' => $set('linked their ServerOS account to', 'after signing in to it', 'good'),
            'sso.account_reclaimed' => $set('took over an account that had never confirmed their email, by signing in to', null, 'warn'),
            'sso.logout_by_idp' => $set('was signed out by', 'after logging out there'),
            'sso.metadata_certificates_changed' => $set('has new signing certificates', 'from its metadata'),
            'sso.metadata_refresh_failed' => $set('couldn’t have its metadata read again', 'so the saved copy is kept', 'warn'),
            'console.unlock' => $set('unlocked the console'),
            'mcp.connect' => $set('connected', 'through MCP'),
            'job.abandon' => $set($t('gave up on the stuck :kind job for', ['kind' => str_replace('_', ' ', (string) ($meta['kind'] ?? ''))]), null, 'warn'),
            'app.settings' => match (true) {
                ($meta['deploy_on_push'] ?? null) === true => $set('turned on deploying each push for', $t('to :branch', ['branch' => (string) ($meta['push_branch'] ?? 'main')])),
                ($meta['deploy_on_push'] ?? null) === false => $set('turned off deploying each push for', ($meta['reason'] ?? null) === 'upload' ? 'since new code was uploaded' : null, 'warn'),
                isset($meta['push_branch']) => $set('changed the branch that deploys', $t('to :branch', ['branch' => (string) $meta['push_branch']])),
                ($meta['push_only_newest'] ?? null) === true => $set('set only the newest push to build for'),
                ($meta['push_only_newest'] ?? null) === false => $set('set every push to build for'),
                ($meta['snapshot_before'] ?? null) === true => $set('turned on the snapshot before each deploy of'),
                ($meta['snapshot_before'] ?? null) === false => $set('turned off the snapshot before each deploy of', null, 'warn'),
                default => $set('changed which database is snapshotted before deploys of'),
            },
            'app.site' => match (true) {
                ($meta['maintenance'] ?? null) === true => $set('put up the maintenance page for', null, 'warn'),
                ($meta['maintenance'] ?? null) === false => $set('took down the maintenance page for', null, 'good'),
                ($meta['password'] ?? null) === true => $set('put a password on'),
                ($meta['password'] ?? null) === false => $set('took the password off', null, 'warn'),
                isset($meta['password_changed']) => $set('changed the password for'),
                ($meta['www'] ?? null) === true => $set('turned on the www redirect for'),
                ($meta['www'] ?? null) === false => $set('turned off the www redirect for'),
                isset($meta['redirects']) => $set('changed the redirects of'),
                default => $set('changed the maintenance page for'),
            },
            'app.deploy_key' => $set('made a deploy key for', 'to fetch its private repository'),
            'app.build' => $set('changed how it builds and runs', isset($meta['changed']) && is_array($meta['changed']) ? $t('(:what)', ['what' => implode(', ', array_map(fn ($field) => str_replace('_', ' ', (string) $field), $meta['changed']))]) : null),
            'app.hook' => match (true) {
                ($meta['revoked'] ?? false) === true => $set('turned off the deploy hook for', null, 'warn'),
                ($meta['regenerated'] ?? false) === true => $set('made a new deploy hook for', 'so the old address stops working'),
                default => $set('made a deploy hook for'),
            },
            'app.schedules' => $set('changed the scheduled commands of'),
            'serverless.created' => $set('made the serverless app', isset($meta['kind']) ? $t('(:kind)', ['kind' => (string) $meta['kind']]) : null),
            'serverless.deploy' => $set(($meta['trigger'] ?? null) === 'push' ? 'started a deploy from a push of' : 'started a deploy of', isset($meta['deploy']) ? $t('(#:number)', ['number' => (string) $meta['deploy']]) : null),
            'serverless.cancel' => $set('cancelled a deploy of', isset($meta['deploy']) ? $t('(#:number)', ['number' => (string) $meta['deploy']]) : null, 'warn'),
            'serverless.live' => $set('put live', isset($meta['deploy']) ? $t('deploy #:number', ['number' => (string) $meta['deploy']]) : null, 'good'),
            'serverless.rollback' => $set('rolled back', isset($meta['deploy']) ? $t('to deploy #:number', ['number' => (string) $meta['deploy']]) : null, 'warn'),
            'serverless.settings' => $set('changed the settings of the serverless app', isset($meta['changed']) && is_array($meta['changed']) ? $t('(:what)', ['what' => implode(', ', array_map(fn ($field) => str_replace('_', ' ', (string) $field), $meta['changed']))]) : null),
            'serverless.domain' => ($meta['removed'] ?? false) === true
                ? $set($t('took :domain off', ['domain' => (string) ($meta['domain'] ?? '')]), null, 'warn')
                : $set($t('added :domain to', ['domain' => (string) ($meta['domain'] ?? '')])),
            'serverless.remove' => $set('started removing the serverless app', ($meta['at_provider'] ?? true) ? 'and what it made at its provider' : null, 'warn'),
            'serverless.removed' => $set('removed the serverless app', null, 'warn'),
            'app.scaling' => match ($meta['mode'] ?? null) {
                'manual' => $set('scaled', $t('to :count', ['count' => trans_choice(':count copy|:count copies', (int) ($meta['replicas'] ?? 1), ['count' => (int) ($meta['replicas'] ?? 1)])]).$elsewhere($meta)),
                'auto' => $set('turned on auto-scaling for', $t('(:min to :max copies, :target% CPU)', ['min' => (int) ($meta['min'] ?? 1), 'max' => (int) ($meta['max'] ?? 1), 'target' => (int) ($meta['cpu_target'] ?? 0)]).$elsewhere($meta)),
                default => $set('turned off scaling for', null, 'warn'),
            },
            'app.load_balancer' => $set('updated load balancing for', isset($meta['driver']) ? $t('(:driver)', ['driver' => (string) $meta['driver']]) : null),
            'app.elastic_scaling' => $set(($meta['enabled'] ?? false) ? 'turned on cloud workers for' : 'turned off cloud workers for', ($meta['enabled'] ?? false) && isset($meta['max_nodes']) ? $t('(up to :max servers)', ['max' => (string) $meta['max_nodes']]) : null),
            'app.elastic_node_provisioned' => $set('started a cloud worker for', isset($meta['name'], $meta['provider']) ? $t('(:name at :provider)', ['name' => (string) $meta['name'], 'provider' => (string) $meta['provider']]) : null),
            'app.elastic_node_draining' => $set('started draining a cloud worker for', isset($meta['name'], $meta['provider']) ? $t('(:name at :provider)', ['name' => (string) $meta['name'], 'provider' => (string) $meta['provider']]) : null, 'warn'),
            'app.elastic_node_terminated' => $set('removed a cloud worker for', isset($meta['name'], $meta['provider']) ? $t('(:name at :provider)', ['name' => (string) $meta['name'], 'provider' => (string) $meta['provider']]) : null, 'warn'),
            'app.schedule_skipped' => $set('didn’t run a scheduled command in', $t(':schedule: :reason', ['schedule' => (string) ($meta['schedule'] ?? ''), 'reason' => rtrim((string) ($meta['reason'] ?? ''), '.')]), 'warn'),
            'app.dns_point' => $set($t('pointed :domain at', ['domain' => (string) ($meta['domain'] ?? '')]), ($meta['change'] ?? null) === 'took_over' ? 'through Cloudflare, in place of the record that was there' : 'through Cloudflare'),
            'app.dns_remove' => ($meta['deleted'] ?? false)
                ? $set($t('removed the Cloudflare record for :domain from', ['domain' => (string) ($meta['domain'] ?? '')]), null, 'warn')
                : $set($t('stopped managing the Cloudflare record for :domain of', ['domain' => (string) ($meta['domain'] ?? '')])),
            'app.dns_proxied' => $set($t(($meta['proxied'] ?? false) ? 'turned on Cloudflare’s proxy for :domain of' : 'turned off Cloudflare’s proxy for :domain of', ['domain' => (string) ($meta['domain'] ?? '')])),
            'app.cache_purge' => $set('purged Cloudflare’s cache for'),
            'app.cache_purge_setting' => $set(($meta['on'] ?? false) ? 'turned on purging Cloudflare’s cache after each deploy of' : 'turned off purging Cloudflare’s cache after each deploy of'),
            'app.limits' => ($meta['cpus'] ?? null) === null && ($meta['memory_mb'] ?? null) === null
                ? $set('took the CPU and memory limits off')
                : $set('limited', $t('to :limits', ['limits' => implode(', ', array_filter([
                    isset($meta['cpus']) ? $meta['cpus'].' '.((float) $meta['cpus'] === 1.0 ? 'CPU' : 'CPUs') : null,
                    isset($meta['memory_mb']) ? $meta['memory_mb'].' MB' : null,
                ]))])),
            'app.image_push_setting' => match (true) {
                ($meta['new_address'] ?? false) === true => $set('made a new webhook address for', isset($meta['image']) ? $t('(:image)', ['image' => (string) $meta['image']]) : null, 'warn'),
                ($meta['on'] ?? false) === true => $set('turned on redeploying when a new image is pushed for', isset($meta['image']) ? $t('(:image)', ['image' => (string) $meta['image']]) : null),
                default => $set('turned off redeploying when a new image is pushed for', null, 'warn'),
            },
            'app.image_pushed' => $set('redeployed', $t('because a new image of :image was pushed (:digest)', ['image' => (string) ($meta['image'] ?? ''), 'digest' => (string) ($meta['digest'] ?? '')])),
            'registry.add' => $set('added a login for the registry', isset($meta['username']) ? $t('as :username', ['username' => (string) $meta['username']]) : null),
            'registry.update' => $set('changed the login for the registry', isset($meta['username']) ? $t('to :username', ['username' => (string) $meta['username']]) : null),
            'registry.remove' => $set('removed the login for the registry', null, 'warn'),
            'secret.token_used' => $set('found a one-time OpenBao token already used for', $t('(:settings from OpenBao at :host). Something else unwrapped it first, so the deploy stopped. OpenBao’s audit log shows who.', [
                'settings' => self::someNames($meta['settings'] ?? [], $t),
                'host' => (string) ($meta['host'] ?? ''),
            ]), 'bad'),
            'secret.read' => $set('sent one-time tokens for secrets to', implode(', ', array_filter([
                trim($t(':settings from :secrets', [
                    'settings' => self::someNames($meta['settings'] ?? [], $t),
                    'secrets' => self::someNames($meta['secrets'] ?? [], $t),
                ]).(isset($meta['account']) ? ' '.$t('(OpenBao at :account)', ['account' => (string) $meta['account']]) : '')),
                // What started the deploy: a push runs as whoever turned it on, so the person alone doesn't say.
                ($meta['retry'] ?? false) ? $t('for a deploy sent again') : null,
                self::deployCause($meta['trigger'] ?? null, $t),
                ($meta['held'] ?? false) ? $t('once the deploy before it finished') : null,
                ($meta['unconfirmed'] ?? false) ? $t('though the gateway didn’t confirm it took the job') : null,
            ]))),
            'integration.connect' => $set('connected', isset($meta['provider']) ? $t('(:provider)', ['provider' => (string) $meta['provider']]) : null, 'good'),
            'integration.reconnect' => $set('connected', isset($meta['provider']) ? $t('again (:provider)', ['provider' => (string) $meta['provider']]) : 'again', 'good'),
            'integration.rename' => $set('renamed an account to', isset($meta['from']) ? $t('(was :name)', ['name' => (string) $meta['from']]) : null),
            'integration.openbao_paths' => $set('changed the paths settings can point at in', ($meta['paths'] ?? '') !== '' ? $t('to :paths', ['paths' => (string) $meta['paths']]) : $t('to any path'), ($meta['paths'] ?? '') !== '' ? 'neutral' : 'warn'),
            'integration.openbao_address' => $set('changed the address of', $t('from :from to :to', ['from' => (string) ($meta['from'] ?? ''), 'to' => (string) ($meta['to'] ?? '')]), 'good'),
            'integration.tailscale_tags' => $set('changed the tags for new machines on', ($meta['tags'] ?? '') !== '' ? $t('to :tags', ['tags' => (string) $meta['tags']]) : $t('to none')),
            'integration.check' => ($meta['ok'] ?? false) ? $set('checked', 'and it works again', 'good') : $set('checked', 'and it was turned down', 'bad'),
            'integration.disconnect' => $set('disconnected', isset($meta['provider']) ? $t('(:provider)', ['provider' => (string) $meta['provider']]) : null, 'warn'),
            'integration.routing' => $set('changed what goes to', isset($meta['provider']) ? $t('(:provider)', ['provider' => (string) $meta['provider']]) : null),
            'integration.regions' => $set('changed the regions ServerOS looks in for', isset($meta['regions']) ? $t('to :regions', ['regions' => (string) $meta['regions']]) : null),
            'integration.test' => ($meta['ok'] ?? false) ? $set('sent a test event to', null, 'good') : $set('sent a test event to', 'and it didn’t go through', 'bad'),
            'integration.retry' => $set('sent again what failed to go to'),
            'integration.storage_setup' => ($meta['ok'] ?? true)
                ? $set('set up backups in the bucket', isset($meta['provider']) ? $t('(:provider)', ['provider' => (string) $meta['provider']]) : null, 'good')
                : $set('made the bucket', $t('but couldn’t finish setting up backups in it'), 'bad'),
            'integration.storage_retry' => ($meta['ok'] ?? true)
                ? $set('finished setting up backups in the bucket', isset($meta['provider']) ? $t('(:provider)', ['provider' => (string) $meta['provider']]) : null, 'good')
                : $set('tried again to set up backups in the bucket', $t('and it didn’t work'), 'bad'),
            'integration.storage_keys' => $set('added an access key for the bucket', isset($meta['provider']) ? $t('(:provider)', ['provider' => (string) $meta['provider']]) : null, 'good'),
            'integration.storage_retention' => $set('changed how long backups stay in', isset($meta['keep_days'])
                ? $t('to :days days', ['days' => (int) $meta['keep_days']])
                : $t('to keep every backup')),
            'integration.incident_open' => $set('opened', $t('in :provider', ['provider' => (string) ($meta['provider'] ?? '')]), 'warn'),
            'integration.incident_resolve' => $set('closed', $t('in :provider', ['provider' => (string) ($meta['provider'] ?? '')]), 'good'),
            'integration.n8n_activate' => $set('turned on', 'in n8n', 'good'),
            'integration.n8n_starter' => $set('made', ($meta['key'] ?? false) ? 'in n8n, with a read-only API key' : 'in n8n', 'good'),
            'integration.grafana_push' => $set('started sending metrics to', isset($meta['host']) ? $t('through :host', ['host' => (string) $meta['host']]) : null, 'good'),
            'integration.grafana_push_update' => $set('changed where metrics go for', isset($meta['host']) ? $t('to :host', ['host' => (string) $meta['host']]) : null),
            'integration.grafana_push_stop' => $set('stopped sending metrics to', null, 'warn'),
            'integration.grafana_dashboard' => $set('made the workspace dashboard in', isset($meta['datasource']) ? $t('reading :source', ['source' => (string) $meta['datasource']]) : null, 'good'),
            'integration.grafana_dashboard_update' => $set('updated the workspace dashboard in', isset($meta['datasource']) ? $t('reading :source', ['source' => (string) $meta['datasource']]) : null),
            'integration.metrics_token' => $set('made the metrics token', isset($meta['account']) ? $t('for :account', ['account' => (string) $meta['account']]) : null),
            'integration.metrics_token_revoke' => $set('revoked the metrics token', isset($meta['account']) ? $t('of :account', ['account' => (string) $meta['account']]) : null, 'warn'),
            'app.sentry' => $set('linked', $t('to the Sentry project :project', ['project' => (string) ($meta['project'] ?? '')])),
            'app.sentry_off' => $set('unlinked', 'from Sentry', 'warn'),
            'app.push_replaced' => $set('skipped an older push to', $t(':commit, since :newer came after it', ['commit' => (string) ($meta['commit'] ?? ''), 'newer' => (string) ($meta['newer'] ?? '')])),
            'app.push_skipped' => $set('didn’t deploy a push to', $t(':commit to :branch: :reason', ['commit' => (string) ($meta['commit'] ?? ''), 'branch' => (string) ($meta['branch'] ?? ''), 'reason' => rtrim((string) ($meta['reason'] ?? ''), '.')]), 'warn'),
            'backup_destination.update' => $set('changed the backup destination', isset($meta['from']) ? $t('(was :name)', ['name' => $meta['from']]) : null),
            'backup_destination.retry' => $set('set up the backup destination again'),
            'workspace.create' => $set('created the workspace', null, 'good'),
            'workspace.trial_plan' => $set('moved the free trial to', isset($meta['from']) ? $t('(was :name)', ['name' => $meta['from']]) : null),
            'workspace.card_trial' => $set('added a card to start the free trial of', isset($meta['until']) ? $t('first charged on :date', ['date' => $meta['until']]) : null, 'good'),
            'plan.started' => $set('subscribed to', self::billed($meta), 'good'),
            'plan.changed' => $set(isset($meta['from']) ? $t('moved the workspace from :from to', ['from' => $meta['from']]) : 'moved the workspace to', self::billed($meta)),
            'member.remove' => $set('removed', match (true) {
                ($meta['via'] ?? null) !== 'scim' => 'from the workspace',
                ($meta['reason'] ?? null) === 'deleted' => ($meta['signed_out'] ?? false) ? 'from the workspace, deleted in the identity provider, and signed them out' : 'from the workspace, deleted in the identity provider',
                default => ($meta['signed_out'] ?? false) ? 'from the workspace, deactivated in the identity provider, and signed them out' : 'from the workspace, deactivated in the identity provider',
            }, 'bad'),
            'scim.token_create' => $set('created the SCIM token'),
            'scim.token_revoke' => $set('revoked the SCIM token', null, 'warn'),
            'scim.default_role' => $set(isset($meta['role']) ? $t('made people provisioned with SCIM join as :role', ['role' => $t($meta['role'])]) : 'changed the role for people provisioned with SCIM'),
            'scim.user_link' => $set('started managing', 'who was already a member'),
            'scim.account_reclaimed' => $set('removed every sign-in method from', 'whose account had never confirmed its email', 'warn'),
            'scim.user_delete' => $set('stopped managing', null, 'warn'),
            'scim.email_kept' => $set('kept the sign-in email of', isset($meta['email'], $meta['sent']) ? $t('as :email; the identity provider now sends :sent', ['email' => $meta['email'], 'sent' => $meta['sent']]) : null, 'warn'),
            'scim.owner_kept' => $set('didn’t remove', 'because they own the workspace', 'warn'),
            'scim.group_create' => $set('added the group', isset($meta['members']) ? $t((int) $meta['members'] === 1 ? 'with :count member' : 'with :count members', ['count' => (int) $meta['members']]) : null),
            'scim.group_rename' => $set('renamed a group to', isset($meta['from']) ? $t('(was :name)', ['name' => $meta['from']]) : null),
            'scim.group_members' => $set('changed who’s in the group', implode(', ', array_filter([
                isset($meta['added']) ? $t(':count added', ['count' => (int) $meta['added']]) : null,
                isset($meta['removed']) ? $t(':count removed', ['count' => (int) $meta['removed']]) : null,
            ])) ?: null),
            'scim.group_delete' => $set('deleted the group', null, 'warn'),
            'member.leave' => $set('left the workspace'),
            'alerts.update' => $set('changed where alerts go'),
            'alerts.chat_link' => $set(match ($meta['channel'] ?? null) {
                'telegram' => 'linked their Telegram account',
                'discord' => 'linked their Discord account',
                'slack' => 'linked their Slack account',
                default => 'linked their chat account',
            }, null, 'good'),
            'alerts.chat_unlink' => $set(match ($meta['channel'] ?? null) {
                'telegram' => 'unlinked their Telegram account',
                'discord' => 'unlinked their Discord account',
                'slack' => 'unlinked their Slack account',
                default => 'unlinked their chat account',
            }, null, 'warn'),
            'mcp.key_create' => $set('created the MCP key'),
            'api.key_create' => $set('created the API key'),
            'domain.add' => $set('connected the domain'),
            'domain.active' => $set('is live', null, 'good'),
            'domain.remove' => $set('disconnected the domain', null, 'warn'),
            'api.key_revoke' => $set('revoked the API key', null, 'warn'),
            'mcp.revoke' => match (true) {
                (bool) ($meta['by_client'] ?? false) => $set('disconnected itself from MCP', isset($meta['person']) ? $t('(:person’s connection)', ['person' => $meta['person']]) : null, 'warn'),
                ($meta['kind'] ?? null) === 'oauth' => $set('disconnected', 'from MCP', 'warn'),
                default => $set('revoked the MCP key', null, 'warn'),
            },
            'machine.maintenance' => $set('started maintenance on', isset($meta['minutes']) ? $t(($meta['reason'] ?? null) ? 'for :duration: :reason' : 'for :duration', ['duration' => MonitorAlerts::duration((int) $meta['minutes'] * 60), 'reason' => $meta['reason'] ?? '']) : null, 'warn'),
            'machine.maintenance_end' => $set('ended maintenance on', null, 'good'),
            'machine.maintenance_scheduled' => $set('planned maintenance on', isset($meta['starts_at']) ? $t('for :when', ['when' => Carbon::parse($meta['starts_at'])->format('j M, H:i').' UTC']) : null),
            'machine.maintenance_cancelled' => $set('called off maintenance on', null, 'warn'),
            'machine.maintenance_done' => $set('finished maintenance on', $meta['outcome'] ?? null, 'good'),
            'updates.check_all' => $set('checked for updates', $t((int) ($meta['machines'] ?? 0) === 1 ? 'on :count machine' : 'on :count machines', ['count' => (int) ($meta['machines'] ?? 0)])),
            'updates.rollout' => $set(isset($meta['scheduled_for']) ? 'planned the rollout' : 'started the rollout', trim(implode(', ', array_filter([
                $t((int) ($meta['machines'] ?? 0) === 1 ? 'on :count machine' : 'on :count machines', ['count' => (int) ($meta['machines'] ?? 0)]),
                ($meta['mode'] ?? null) === 'exact' ? $t('exact versions') : null,
                isset($meta['batch']) ? $t(':count at a time', ['count' => (int) $meta['batch']]) : null,
                isset($meta['scheduled_for']) ? $t('for :when', ['when' => Carbon::parse($meta['scheduled_for'])->format('j M, H:i').' UTC']) : null,
            ]))) ?: null, 'warn'),
            'updates.rollout_cancel' => $set('cancelled the rollout', null, 'warn'),
            'updates.rollout_done' => $set('finished the rollout', implode('. ', array_filter([
                $t(':done done, :failed failed, :skipped skipped', [
                    'done' => (int) ($meta['done'] ?? 0), 'failed' => (int) ($meta['failed'] ?? 0), 'skipped' => (int) ($meta['skipped'] ?? 0),
                ]),
                is_array($meta['restarted'] ?? null) && $meta['restarted'] !== [] ? $t('May have restarted :units', ['units' => implode(', ', $meta['restarted'])]) : null,
                is_array($meta['held'] ?? null) && $meta['held'] !== [] ? $t('Held back :packages', ['packages' => implode(', ', $meta['held'])]) : null,
            ])), ($meta['state'] ?? null) === 'failed' ? 'bad' : 'good'),
            'updates.hold' => $set('held', $t((int) ($meta['machines'] ?? 0) === 1 ? 'at their version on :count machine' : 'at their version on :count machines', ['count' => (int) ($meta['machines'] ?? 0)]), 'warn'),
            'updates.unhold' => $set('let go of', $t((int) ($meta['machines'] ?? 0) === 1 ? 'on :count machine' : 'on :count machines', ['count' => (int) ($meta['machines'] ?? 0)])),
            'monitor.mute' => $set('muted the monitor', isset($meta['minutes']) ? $t('for :duration', ['duration' => MonitorAlerts::duration((int) $meta['minutes'] * 60)]) : null, 'warn'),
            'monitor.unmute' => $set('unmuted the monitor'),
            'agent.task' => $set('gave agents the task', (int) ($meta['agents'] ?? 1) > 1 ? $t(':count agents', ['count' => (int) $meta['agents']]) : null),
            'agent.task.delete' => $set('deleted the agent task', null, 'bad'),
            'agent.more' => $set('started more agents on', (int) ($meta['waiting'] ?? 0) > 0 ? $t(':count waiting for room', ['count' => (int) $meta['waiting']]) : null),
            'agent.follow_up' => $set('followed up on the agent task'),
            'agent.merge' => $set('merged the agent’s pull request for', isset($meta['commit']) ? (string) $meta['commit'] : null, 'good'),
            'workflow.add' => $set('created the workflow'),
            'workflow.update' => $set('changed the workflow'),
            'workflow.enable' => $set('turned on the workflow', null, 'good'),
            'workflow.disable' => $set('turned off the workflow', null, 'warn'),
            'workflow.remove' => $set('deleted the workflow', null, 'bad'),
            'workflow.webhook' => $set('made a new webhook URL for'),
            'workflow.cancel' => $set('stopped a run of', null, 'warn'),
            'workflow.agent_access' => match ($meta['access'] ?? null) {
                'auto' => $set('let agents run the workflow', null, 'warn'),
                'ask' => $set('let agents ask to run the workflow'),
                default => $set('stopped agents running the workflow'),
            },
            'workflow.run' => ! $a->byPerson()
                ? $set('ran', match ($meta['trigger'] ?? null) {
                    'schedule' => 'on schedule', 'webhook' => 'from its webhook', null, 'manual' => null, default => $t('after :trigger', ['trigger' => str_replace(['.', '_'], ' ', $meta['trigger'])])
                })
                : $set('ran the workflow', isset($meta['agent_name']) ? $t('through :agent', ['agent' => (string) $meta['agent_name']]) : null),
            'workflow.ask' => $set('asked to run the workflow', isset($meta['agent_name']) ? $t('through :agent, waiting for approval', ['agent' => (string) $meta['agent_name']]) : null, 'warn'),
            'workflow.approve' => $set('approved an agent’s run of', isset($meta['agent_name']) ? $t('asked through :agent', ['agent' => (string) $meta['agent_name']]) : null, 'warn'),
            'workflow.decline' => $set('turned down an agent’s run of', isset($meta['why']) ? (string) $meta['why'] : null),
            'workflow.undo' => $set(match ($meta['undo'] ?? null) {
                'start' => 'started again what an agent’s run stopped in',
                'stop' => 'stopped again what an agent’s run started in',
                'restore' => 'restored the snapshot taken before an agent’s step in',
                default => 'rolled back what an agent’s run deployed in',
            }, isset($meta['agent_name']) ? $t('asked through :agent', ['agent' => (string) $meta['agent_name']]) : null, 'warn'),
            'workflow.expire' => $set('wasn’t approved in time, so the agent’s run didn’t start', null, 'warn'),
            'workflow.failed' => $set('failed', null, 'bad'),
            'workflow.skipped' => ($meta['reason'] ?? null) === 'late'
                ? $set('skipped a late push', $t(':commit to :branch, a newer push already ran', ['commit' => (string) ($meta['commit'] ?? ''), 'branch' => (string) ($meta['branch'] ?? '')]), 'warn')
                : $set('skipped a repeat push', $t(':commit to :branch already ran', ['commit' => (string) ($meta['commit'] ?? ''), 'branch' => (string) ($meta['branch'] ?? '')]), 'warn'),
            'ai.connect' => $set('connected their own AI key:', null, 'warn'),
            'ai.update' => $set('changed their AI key for'),
            'ai.disconnect' => $set('removed their AI key for', null, 'warn'),
            'ai.models' => $set('changed the model for', isset($meta['model']) ? $t('to :model', ['model' => (string) $meta['model']]) : $t('back to the first key connected')),
            'ai.test' => ($meta['ok'] ?? false) ? $set('sent a test prompt to', isset($meta['model']) ? $t('(:model)', ['model' => (string) $meta['model']]) : null, 'good') : $set('sent a test prompt to', 'and it didn’t answer', 'bad'),
            'fix.start' => $set('asked the agent to look into'),
            'fix.approve' => $set('approved the agent’s fix', $t((int) ($meta['steps'] ?? 0) === 1 ? ':count step' : ':count steps', ['count' => (int) ($meta['steps'] ?? 0)]), 'warn'),
            'fix.decline' => $set('turned down the agent’s fix'),
            'fix.done' => $set('fixed', null, 'good'),
            'fix.failed' => $set('couldn’t fix', null, 'bad'),
            default => null,
        };

        if ($a->action === 'console.command' && $details) {
            $out['detail'] = $meta['command'] ?? null;
            $out['mono'] = true;
        } elseif (in_array($a->action, ['backup.failed', 'backup.restore_failed'], true)) {
            $out['detail'] = $meta['error'] ?? null;
        } elseif ($a->action === 'panel.update_failed') {
            $out['detail'] = $meta['error'] ?? null;
        } elseif ($a->action === 'monitor.down') {
            $out['detail'] = $meta['cause'] ?? null;
        } elseif ($a->action === 'machine.ssh_access.failed') {
            $out['detail'] = $meta['error'] ?? null;
        } elseif ($a->action === 'machine.ssh_access.end') {
            $out['detail'] = $t(($meta['reason'] ?? null) === 'left' ? 'They left the workspace.' : 'Their access expired.');
        }

        if (! $a->byPerson() && in_array($a->action, ['machine.offline', 'machine.online', 'machine.disk_full', 'monitor.down', 'monitor.up', 'backup.failed', 'backup.restore_failed', 'machine.connect', 'service.down', 'service.up', 'service.crash_loop', 'workflow.run', 'workflow.failed', 'workflow.skipped', 'workflow.expire', 'app.push_skipped', 'app.push_replaced', 'app.schedule_skipped', 'fix.done', 'fix.failed', 'mcp.revoke', 'domain.active', 'machine.daemon_updated', 'daemon.update_waiting', 'panel.updated', 'panel.update_failed', 'panel.certificate_expiring', 'email_domain.unverified', 'cloud.suspend', 'cloud.resume', 'cloud.end', 'cloud.throttle', 'machine.ssh_access.failed', 'machine.ssh_access.end'], true)) {
            $out['leads'] = true;
        }

        return $out;
    }

    public static function compact(int $n): string
    {
        return match (true) {
            $n >= 1_000_000_000 => rtrim(rtrim(number_format($n / 1_000_000_000, 1), '0'), '.').'B',
            $n >= 1_000_000 => rtrim(rtrim(number_format($n / 1_000_000, 1), '0'), '.').'M',
            default => number_format($n),
        };
    }

    /**
     * A backup schedule's change, already translated, with how many the
     * machine now keeps when that changed too.
     *
     * @param  Closure(string, array<string, mixed>=): string  $t
     * @param  array<string, mixed>  $meta
     */
    private static function keeping(Closure $t, array $meta, ?string $change): ?string
    {
        if (! is_numeric($meta['keep'] ?? null)) {
            return $change;
        }
        $keeping = $t('keeping the last :count', ['count' => (string) (int) $meta['keep']]);

        return $change === null ? $keeping : $t(':change, :keeping', ['change' => $change, 'keeping' => $keeping]);
    }

    /**
     * What started a deploy (a job's `trigger`), already translated. Null
     * for a person, whose name the entry has already.
     *
     * @param  Closure(string, array<string, mixed>=): string  $t
     */
    private static function deployCause(mixed $trigger, Closure $t): ?string
    {
        if (! is_string($trigger) || $trigger === '') {
            return null;
        }

        return self::pushCause($trigger, $t) ?? match (true) {
            $trigger === AppNodes::TRIGGER => $t('as a copy kept in step with its app'),
            str_starts_with($trigger, 'import:') => $t('while moving it from another panel'),
            default => $t('after :trigger', ['trigger' => str_replace(['.', '_', '-', ':'], ' ', $trigger)]),
        };
    }

    /**
     * A deploy a push started, already translated, or null. A push to a
     * GitHub or GitLab repository, or an image pushed to Docker Hub, is
     * saved as one trigger, so it doesn't name where.
     *
     * @param  Closure(string, array<string, mixed>=): string  $t
     */
    private static function pushCause(mixed $trigger, Closure $t): ?string
    {
        if (! is_string($trigger)) {
            return null;
        }

        return match (true) {
            $trigger === DeployOnPush::TRIGGER => $t('after a push to its repository'),
            $trigger === DeployHooks::GENERIC => $t('from its deploy hook'),
            str_starts_with($trigger, DeployHooks::GENERIC.':') => $t('from a :provider push to its deploy hook', ['provider' => match ($provider = substr($trigger, strlen(DeployHooks::GENERIC) + 1)) {
                'github' => 'GitHub', 'gitlab' => 'GitLab', 'gitea' => 'Gitea', 'bitbucket' => 'Bitbucket', default => $provider,
            }]),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $meta */
    private static function billed(array $meta): ?string
    {
        return match ($meta['interval'] ?? null) {
            'monthly' => '(billed monthly)',
            'annual' => '(billed yearly)',
            default => null,
        };
    }

    /**
     * Names for a line or a spreadsheet cell: the first few, then how many
     * more, so an app with a lot of references doesn't make a line of them.
     *
     * @param  Closure(string, array<string, mixed>=): string  $t
     */
    private static function someNames(mixed $names, Closure $t, int $show = 5): string
    {
        $names = array_map('strval', array_values((array) $names));
        if (count($names) <= $show) {
            return implode(', ', $names);
        }

        return $t(':names and :count more', ['names' => implode(', ', array_slice($names, 0, $show)), 'count' => count($names) - $show]);
    }

    /** @return array{name: string, email: string|null, avatar: string|null, support: bool}|null */
    public static function actor(Activity $a, bool $staff = false): ?array
    {
        if ($a->impersonation_session_id !== null) {
            $support = is_string($word = __(AuditContext::SUPPORT)) ? $word : AuditContext::SUPPORT;
            $admin = $staff ? $a->impersonation?->admin_name : null;

            return ['name' => $admin === null ? $support : "{$support} ({$admin})", 'email' => null, 'avatar' => null, 'support' => true];
        }

        $name = $a->user->name ?? $a->actor_name;
        if ($name === null && ($a->meta['via'] ?? null) === 'scim') {
            $client = $a->meta['client'] ?? null;

            return ['name' => is_string($client) && $client !== '' ? "{$client} (SCIM)" : 'SCIM', 'email' => null, 'avatar' => null, 'support' => false];
        }
        if ($name === null) {
            return null;
        }

        return ['name' => $name, 'email' => $a->user->email ?? $a->actor_email, 'avatar' => $a->user?->avatar, 'support' => false];
    }

    /** @param  array{verb: string, subject: string|null, after: string|null, leads: bool}|null  $line */
    public static function sentence(Activity $a, ?array $line = null): string
    {
        $line ??= self::describe($a, false);

        $words = $line['leads']
            ? [$line['subject'], $line['verb']]
            : [self::actor($a)['name'] ?? 'ServerOS', $line['verb'], $line['subject']];
        $words[] = $line['after'];
        if ($a->machine !== null && $line['subject'] !== $a->machine->name) {
            $on = __('on :machine', ['machine' => $a->machine->name]);
            $words[] = is_string($on) ? $on : "on {$a->machine->name}";
        }

        return implode(' ', array_filter(array_map(fn ($w) => trim((string) $w), $words), fn (string $w) => $w !== ''));
    }
}
