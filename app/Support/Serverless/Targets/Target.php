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
     * After the build: makes its version the live one, and records the
     * version on the deployment.
     *
     * @param  array<string, mixed>  $output  what the build wrote to result.json
     *
     * @throws ServerlessFailed
     */
    public function activate(ServerlessApp $app, ServerlessDeployment $deployment, array $output): void;

    /**
     * Puts an earlier deploy's version back.
     *
     * @throws ServerlessFailed
     */
    public function rollback(ServerlessApp $app, ServerlessDeployment $to): void;

    /** @throws ServerlessFailed */
    public function addDomain(ServerlessApp $app, ServerlessDomain $domain): void;

    /**
     * Moves a pending domain on (its certificate issued, say). Does nothing
     * for one that's done.
     *
     * @throws ServerlessFailed
     */
    public function checkDomain(ServerlessApp $app, ServerlessDomain $domain): void;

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
