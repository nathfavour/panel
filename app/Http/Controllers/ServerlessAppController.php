<?php

namespace App\Http\Controllers;

use App\Jobs\Serverless\CheckServerlessDomains;
use App\Jobs\Serverless\RemoveServerlessApp;
use App\Models\Activity;
use App\Models\Integration;
use App\Models\Machine;
use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;
use App\Models\ServerlessDomain;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Integrations\Aws\AwsRegions;
use App\Support\Integrations\Capability;
use App\Support\Integrations\Cloudflare\CloudflareProvider;
use App\Support\Serverless\ServerlessDeploys;
use App\Support\Serverless\ServerlessDetect;
use App\Support\Serverless\ServerlessFailed;
use App\Support\Serverless\ServerlessProps;
use App\Support\Serverless\Targets\AwsTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Serverless apps: Next.js and static sites from a repository, built on one
 * of the workspace's machines and deployed to Cloudflare or AWS.
 */
class ServerlessAppController extends Controller
{
    public function index(Request $request, Workspace $workspace): Response
    {
        $this->enabled();
        Gate::authorize('view', $workspace);

        $deploys = app(ServerlessDeploys::class);
        $workspace->serverlessApps()->whereHas('deployments', fn ($q) => $q->whereIn('state', ServerlessDeployment::RUNNING))->get()->each(fn (ServerlessApp $app) => $deploys->expireStale($app));
        $apps = $workspace->serverlessApps()->with(['liveDeployment', 'integration'])->withCount('domains')->orderBy('name')->get();
        $latest = ServerlessDeployment::query()->whereIn('serverless_app_id', $apps->pluck('id'))
            ->selectRaw('serverless_app_id, max(id) as id')->groupBy('serverless_app_id')->pluck('id', 'serverless_app_id');
        $last = ServerlessDeployment::query()->whereIn('id', $latest->values())->get()->keyBy('serverless_app_id');

        return Inertia::render('workspace/Serverless', [
            'workspace' => $workspace->toPageProps(),
            'apps' => $apps->map(fn (ServerlessApp $app) => ServerlessProps::row($app, $last->get($app->id)))->values(),
            'canManage' => Gate::allows('manageMachines', $workspace),
            ...ServerlessProps::choices($workspace),
        ]);
    }

    public function show(Request $request, Workspace $workspace, ServerlessApp $app): Response
    {
        $this->enabled();
        $this->own($workspace, $app);
        Gate::authorize('view', $workspace);
        $canManage = Gate::allows('manageMachines', $workspace);
        app(ServerlessDeploys::class)->expireStale($app);

        return Inertia::render('workspace/ServerlessShow', [
            'workspace' => $workspace->toPageProps(),
            'app' => ServerlessProps::app($app, $canManage),
            'deployments' => $app->deployments()->with('user:id,name')->latest('id')->limit(30)->get()
                ->map(fn (ServerlessDeployment $d) => ServerlessProps::deployment($d, $app))->values(),
            'domains' => $app->domains()->orderBy('id')->get()->map(fn (ServerlessDomain $d) => ServerlessProps::domain($d))->values(),
            'canManage' => $canManage,
            ...ServerlessProps::choices($workspace),
        ]);
    }

    /** What a GitHub repository looks like it is, for the new app form. */
    public function detect(Request $request, Workspace $workspace, ServerlessDetect $detect): JsonResponse
    {
        $this->enabled();
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'repo' => ['required', 'string', 'max:500', 'url:https'],
            'branch' => ['required', 'string', 'max:200'],
            'baseDir' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json($detect->detect($workspace, $data['repo'], $data['branch'], $data['baseDir'] ?? null));
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace, ServerlessDeploys $deploys): RedirectResponse
    {
        $this->enabled();
        Gate::authorize('manageMachines', $workspace);
        $data = $this->validated($request, $workspace, null);
        $slug = Str::slug($data['name']);
        $slug = substr($slug === '' ? 'app' : $slug, 0, 40);
        if ($workspace->serverlessApps()->where('slug', $slug)->exists()) {
            throw ValidationException::withMessages(['name' => __('There’s a serverless app called :name already. Pick another name.', ['name' => $slug])]);
        }

        $app = new ServerlessApp([...$this->attributes($data), 'workspace_id' => $workspace->id, 'slug' => $slug, 'created_by' => $request->user()->id]);
        $app->setRelation('integration', Integration::query()->find($app->integration_id));
        try {
            if (($taken = $app->target()->taken($app)) !== null) {
                throw ValidationException::withMessages(['name' => $taken]);
            }
        } catch (ServerlessFailed $e) {
            throw ValidationException::withMessages(['integrationId' => $e->getMessage()]);
        }
        $app->save();
        Activity::record($workspace, 'serverless.created', $app->name, $app->builder, $request->user(), ['app' => $app->slug, 'kind' => $app->kindLabel()]);

        if ($request->boolean('deployNow', true)) {
            $deploys->deploy($app, $request->user());
        }

        return to_route('workspace.serverless.show', ['workspace' => $workspace->slug, 'app' => $app->id]);
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, ServerlessApp $app): RedirectResponse
    {
        $this->enabled();
        $this->own($workspace, $app);
        Gate::authorize('manageMachines', $workspace);
        $data = $this->validated($request, $workspace, $app);
        $attributes = $this->attributes($data);
        // Where it runs is fixed once made: a new provider means a new app.
        unset($attributes['framework'], $attributes['provider']);
        if (self::madeSomething($app)) {
            // What's made stays where it is: the region with it, and the account unless it's the same one.
            unset($attributes['region']);
            $integration = Integration::query()->whereKey((int) $attributes['integration_id'])->firstOrFail();
            if ($integration->id !== $app->integration_id && ($reason = $this->otherAccount($app, $integration)) !== null) {
                throw ValidationException::withMessages(['integrationId' => $reason]);
            }
        }
        $app->fill($attributes);
        $changed = array_keys($app->getDirty());
        $app->save();
        if ($changed !== []) {
            Activity::record($workspace, 'serverless.settings', $app->name, null, $request->user(), ['app' => $app->slug, 'changed' => array_map(fn ($key) => $key === 'env' ? 'settings' : $key, $changed)]);
        } else {
            AuditContext::nothingChanged();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved. The next deploy uses it.')]);

        return back();
    }

    #[Audited]
    public function destroy(Request $request, Workspace $workspace, ServerlessApp $app): RedirectResponse
    {
        $this->enabled();
        $this->own($workspace, $app);
        Gate::authorize('manageMachines', $workspace);
        $atProvider = $request->boolean('atProvider', true);
        $running = $app->running();
        if ($running !== null) {
            app(ServerlessDeploys::class)->cancel($running);
        }
        $app->forceFill(['state' => ServerlessApp::REMOVING, 'error' => null])->save();
        Activity::record($workspace, 'serverless.remove', $app->name, null, $request->user(), ['app' => $app->slug, 'at_provider' => $atProvider]);
        RemoveServerlessApp::dispatch($app->id, $atProvider);

        Inertia::flash('toast', ['type' => 'success', 'message' => $atProvider
            ? __('Removing :name and what it made at its provider. A CloudFront distribution takes a few minutes to go.', ['name' => $app->name])
            : __('Removing :name from ServerOS. What it made at its provider stays.', ['name' => $app->name])]);

        return to_route('workspace.serverless.index', ['workspace' => $workspace->slug]);
    }

    #[Audited]
    public function deploy(Request $request, Workspace $workspace, ServerlessApp $app, ServerlessDeploys $deploys): RedirectResponse
    {
        $this->enabled();
        $this->own($workspace, $app);
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate(['commit' => ['nullable', 'string', 'regex:/^[0-9a-f]{7,40}$/']]);
        try {
            $deployment = $deploys->deploy($app, $request->user(), ServerlessDeployment::MANUAL, $data['commit'] ?? null);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['deploy' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Deploy #:number started.', ['number' => $deployment->number])]);

        return back();
    }

    /** One deploy with its build log, for following it live. */
    public function deployment(Request $request, Workspace $workspace, ServerlessApp $app, ServerlessDeployment $deployment): JsonResponse
    {
        $this->enabled();
        $this->own($workspace, $app);
        Gate::authorize('view', $workspace);
        abort_unless($deployment->serverless_app_id === $app->id, 404);

        return response()->json(ServerlessProps::deployment($deployment->load('user:id,name', 'job'), $app->refresh(), withLog: true));
    }

    #[Audited]
    public function rollback(Request $request, Workspace $workspace, ServerlessApp $app, ServerlessDeployment $deployment, ServerlessDeploys $deploys): RedirectResponse
    {
        $this->enabled();
        $this->own($workspace, $app);
        Gate::authorize('manageMachines', $workspace);
        abort_unless($deployment->serverless_app_id === $app->id, 404);
        try {
            $back = $deploys->rollback($app, $deployment, $request->user());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['rollback' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Deploy #:number is live again (as #:new).', ['number' => $deployment->number, 'new' => $back->number])]);

        return back();
    }

    #[Audited]
    public function cancel(Request $request, Workspace $workspace, ServerlessApp $app, ServerlessDeployment $deployment, ServerlessDeploys $deploys): RedirectResponse
    {
        $this->enabled();
        $this->own($workspace, $app);
        Gate::authorize('manageMachines', $workspace);
        abort_unless($deployment->serverless_app_id === $app->id, 404);
        $deploys->cancel($deployment);
        Activity::record($workspace, 'serverless.cancel', $app->name, null, $request->user(), ['app' => $app->slug, 'deploy' => $deployment->number]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Deploy #:number cancelled.', ['number' => $deployment->number])]);

        return back();
    }

    #[Audited]
    public function storeDomain(Request $request, Workspace $workspace, ServerlessApp $app): RedirectResponse
    {
        $this->enabled();
        $this->own($workspace, $app);
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'hostname' => ['required', 'string', 'max:253', 'regex:/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i'],
        ], [], ['hostname' => __('domain')]);
        $hostname = strtolower($data['hostname']);
        if ($app->domains()->where('hostname', $hostname)->exists()) {
            throw ValidationException::withMessages(['hostname' => __(':domain is on this app already.', ['domain' => $hostname])]);
        }
        // Only a name someone has proved is theirs (a live domain) keeps others out: a claim still waiting on DNS doesn't.
        if (ServerlessDomain::query()->where('hostname', $hostname)->where('state', ServerlessDomain::ACTIVE)->exists()) {
            throw ValidationException::withMessages(['hostname' => __(':domain is live on another serverless app.', ['domain' => $hostname])]);
        }
        if ($app->domains()->count() >= 20) {
            throw ValidationException::withMessages(['hostname' => __('An app can have 20 custom domains.')]);
        }
        $domain = $app->domains()->create(['hostname' => $hostname, 'state' => ServerlessDomain::PENDING]);
        try {
            $app->target()->addDomain($app, $domain);
        } catch (ServerlessFailed $e) {
            $domain->delete();

            throw ValidationException::withMessages(['hostname' => $e->getMessage()]);
        }
        // One the provider can't take (no zone for it in the Cloudflare account) isn't kept.
        if ($domain->refresh()->state === ServerlessDomain::FAILED) {
            $domain->delete();

            throw ValidationException::withMessages(['hostname' => (string) $domain->error]);
        }
        Activity::record($workspace, 'serverless.domain', $app->name, null, $request->user(), ['app' => $app->slug, 'domain' => $hostname]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $domain->refresh()->state === ServerlessDomain::ACTIVE
            ? __(':domain is on :app.', ['domain' => $hostname, 'app' => $app->name])
            : __('Add the DNS records shown for :domain. ServerOS checks every few minutes.', ['domain' => $hostname])]);

        return back();
    }

    #[Audited]
    public function checkDomain(Request $request, Workspace $workspace, ServerlessApp $app, ServerlessDomain $domain): RedirectResponse
    {
        $this->enabled();
        $this->own($workspace, $app);
        Gate::authorize('manageMachines', $workspace);
        abort_unless($domain->serverless_app_id === $app->id, 404);
        CheckServerlessDomains::dispatchSync($app->id);
        Activity::record($workspace, 'serverless.domain', $app->name, null, $request->user(), ['app' => $app->slug, 'domain' => $domain->hostname, 'checked' => true]);

        return back();
    }

    #[Audited]
    public function destroyDomain(Request $request, Workspace $workspace, ServerlessApp $app, ServerlessDomain $domain): RedirectResponse
    {
        $this->enabled();
        $this->own($workspace, $app);
        Gate::authorize('manageMachines', $workspace);
        abort_unless($domain->serverless_app_id === $app->id, 404);
        try {
            $app->target()->removeDomain($app, $domain);
        } catch (ServerlessFailed $e) {
            throw ValidationException::withMessages(['hostname' => $e->getMessage()]);
        }
        $domain->delete();
        Activity::record($workspace, 'serverless.domain', $app->name, null, $request->user(), ['app' => $app->slug, 'domain' => $domain->hostname, 'removed' => true]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':domain is off :app.', ['domain' => $domain->hostname, 'app' => $app->name])]);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Workspace $workspace, ?ServerlessApp $app): array
    {
        $provider = $app->provider ?? $request->input('provider');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'framework' => [$app === null ? 'required' : 'nullable', Rule::in(ServerlessApp::FRAMEWORKS)],
            'provider' => [$app === null ? 'required' : 'nullable', Rule::in(ServerlessApp::PROVIDERS)],
            'integrationId' => ['required', 'integer', Rule::exists('integrations', 'id')->where('workspace_id', $workspace->id)->where('provider', is_string($provider) ? $provider : '')],
            'region' => [$provider === ServerlessApp::AWS ? 'required' : 'nullable', 'string', Rule::in(AwsRegions::codes())],
            'builderMachineId' => ['required', 'integer', Rule::exists('machines', 'id')->where('workspace_id', $workspace->id)],
            'repo' => ['required', 'string', 'max:500', 'regex:#^https://[A-Za-z0-9.-]+(:\d+)?/[A-Za-z0-9._~/-]+$#'],
            'branch' => ['required', 'string', 'max:200', 'regex:#^[A-Za-z0-9._/-]+$#', 'not_regex:#\.\.|^-|//#'],
            'baseDir' => ['nullable', 'string', 'max:200', 'regex:#^[A-Za-z0-9._/@-]+$#', 'not_regex:#(^|/)\.\.(/|$)|^/#'],
            'installCommand' => ['nullable', 'string', 'max:500'],
            'buildCommand' => ['nullable', 'string', 'max:500'],
            'outputDir' => ['nullable', 'string', 'max:200', 'regex:#^[A-Za-z0-9._/@-]+$#', 'not_regex:#(^|/)\.\.(/|$)|^/#'],
            'nodeVersion' => ['required', Rule::in(ServerlessApp::NODE_VERSIONS)],
            'spa' => ['boolean'],
            'deployOnPush' => ['boolean'],
            'env' => ['array', 'max:100'],
            'env.*.key' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z_][A-Za-z0-9_]*$/', 'not_regex:/^(SERVEROS_|CLOUDFLARE_API_TOKEN$|AWS_)|_PROXY$/i'],
            'env.*.value' => ['nullable', 'string', 'max:8000'],
        ], [
            'env.*.key.not_regex' => __('Settings can’t start with SERVEROS_ or AWS_, end in _PROXY, or be CLOUDFLARE_API_TOKEN: ServerOS sets those for the build, and builds don’t go through a proxy.'),
        ], ['integrationId' => __('account'), 'builderMachineId' => __('build machine'), 'baseDir' => __('folder'), 'outputDir' => __('output folder')]);

        $machine = Machine::query()->find((int) $data['builderMachineId']);
        $integration = Integration::query()->find((int) $data['integrationId']);
        if ($integration === null || ! in_array(Capability::Serverless, $integration->provider()->capabilities(), true)) {
            throw ValidationException::withMessages(['integrationId' => __('That account can’t deploy serverless apps.')]);
        }
        if ($machine !== null && $app?->builder_machine_id !== $machine->id && ($reason = app(ServerlessDeploys::class)->builderRefusal($machine)) !== null) {
            throw ValidationException::withMessages(['builderMachineId' => $reason]);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $blank = fn (?string $value) => $value === null || trim($value) === '' ? null : trim($value);
        $env = [];
        foreach ((array) ($data['env'] ?? []) as $row) {
            $env[] = ['key' => (string) $row['key'], 'value' => (string) ($row['value'] ?? '')];
        }

        return [
            'name' => trim((string) $data['name']),
            ...(isset($data['framework']) ? ['framework' => $data['framework']] : []),
            ...(isset($data['provider']) ? ['provider' => $data['provider']] : []),
            'integration_id' => (int) $data['integrationId'],
            'region' => ($data['provider'] ?? null) === ServerlessApp::CLOUDFLARE ? null : ($data['region'] ?? null),
            'builder_machine_id' => (int) $data['builderMachineId'],
            'repo' => rtrim((string) $data['repo'], '/'),
            'branch' => (string) $data['branch'],
            'base_dir' => $blank(isset($data['baseDir']) ? trim((string) $data['baseDir'], '/') : null),
            'install_command' => $blank($data['installCommand'] ?? null),
            'build_command' => $blank($data['buildCommand'] ?? null),
            'output_dir' => $blank(isset($data['outputDir']) ? trim((string) $data['outputDir'], '/') : null),
            'node_version' => (string) $data['nodeVersion'],
            'spa' => (bool) ($data['spa'] ?? false),
            'deploy_on_push' => (bool) ($data['deployOnPush'] ?? true),
            'env' => $env,
        ];
    }

    /** Whether the app has made anything at its provider yet. */
    private static function madeSomething(ServerlessApp $app): bool
    {
        foreach (['bucket', 'script', 'function_name', 'distribution_id'] as $key) {
            if ($app->resource($key) !== null) {
                return true;
            }
        }

        return false;
    }

    /** Why the app can't move to this account (it reaches another Cloudflare or AWS account), or null. */
    private function otherAccount(ServerlessApp $app, Integration $integration): ?string
    {
        if ($app->provider === ServerlessApp::CLOUDFLARE) {
            try {
                $same = app(CloudflareProvider::class)->accountId($integration) === $app->resource('account_id');
            } catch (RuntimeException) {
                $same = false;
            }

            return $same ? null : (string) __('This app’s Worker is in another Cloudflare account. Pick a token for the same account, or make a new app.');
        }
        $account = $integration->meta['account'] ?? null;

        return is_string($account) && $account !== '' && $account === $app->resource('aws_account') ? null
            : (string) __('This app’s bucket and distribution are in another AWS account. Pick a key for the same account, or make a new app.');
    }

    private function own(Workspace $workspace, ServerlessApp $app): void
    {
        abort_unless($app->workspace_id === $workspace->id, 404);
    }

    private function enabled(): void
    {
        abort_unless((bool) config('serverless.enabled'), 404);
    }

    /** The IAM policy the AWS key needs, for the form. */
    public static function awsPolicy(): string
    {
        return AwsTarget::policy();
    }
}
