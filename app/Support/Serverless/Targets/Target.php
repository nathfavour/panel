<?php

namespace App\Support\Serverless\Targets;

use App\Models\ServerlessApp;
use App\Models\ServerlessDeployment;
use App\Models\ServerlessDomain;
use App\Support\Serverless\BuildPlan;
use App\Support\Serverless\ServerlessFailed;

/**
 * Where a serverless app runs. The build on a machine makes and uploads
 * the new version; everything else (making what it runs on, switching
 * versions, domains, taking it all away) is the panel's, so a rollback or a
 * domain never waits for a machine.
 */
interface Target
{
    /**
     * Why the app's name can't be used at the provider (a Worker or function
     * of that name is there already, and deploying would replace it), or
     * null when it's free.
     *
     * @throws ServerlessFailed
     */
    public function taken(ServerlessApp $app): ?string;

    /**
     * Gets the provider ready for a build (the bucket a build uploads to,
     * say) and says what the build's deploy step is.
     *
     * @throws ServerlessFailed
     */
    public function prepare(ServerlessApp $app, ServerlessDeployment $deployment): BuildPlan;

    /**
     * After the build: records the version on the deployment and, when
     * `$live`, makes it the live one. Not `$live` when a newer deploy went
     * live while this one built: the version is kept to roll back to, and
     * the newer one stays live.
     *
     * @param  array<string, mixed>  $output  what the build wrote to result.json
     *
     * @throws ServerlessFailed
     */
    public function activate(ServerlessApp $app, ServerlessDeployment $deployment, array $output, bool $live = true): void;

    /**
     * Puts an earlier deploy's version back.
     *
     * @throws ServerlessFailed
     */
    public function rollback(ServerlessApp $app, ServerlessDeployment $to): void;

    /** @throws ServerlessFailed */
    public function addDomain(ServerlessApp $app, ServerlessDomain $domain): void;

    /**
     * Moves the app's pending domains on (their certificate issued, say),
     * and deletes certificates nothing uses any more. Does nothing when
     * there's nothing to do.
     *
     * @throws ServerlessFailed
     */
    public function checkDomains(ServerlessApp $app): void;

    /** @throws ServerlessFailed */
    public function removeDomain(ServerlessApp $app, ServerlessDomain $domain): void;

    /**
     * Takes away everything ServerOS made for the app. False when some of it
     * can only go later (a CloudFront distribution has to finish turning off
     * first): ask again then.
     *
     * @throws ServerlessFailed
     */
    public function destroy(ServerlessApp $app): bool;
}
