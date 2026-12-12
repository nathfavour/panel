<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Serverless apps: a repository built on one of the workspace's machines and
 * deployed to Cloudflare (Workers) or AWS (Lambda, or S3 and CloudFront).
 * Each deploy is a row of its own, so any earlier one can be put back, and
 * each custom domain is a row with its HTTPS state.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('serverless_apps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            // The Worker's script name or the Lambda function's name: kept once made.
            $table->string('slug', 60);
            $table->string('framework', 20);
            $table->string('provider', 20);
            // Kept when the account is disconnected, so the app says so instead of vanishing.
            $table->foreignId('integration_id')->nullable()->constrained('integrations')->nullOnDelete();
            $table->string('region', 40)->nullable();
            $table->foreignId('builder_machine_id')->nullable()->constrained('machines')->nullOnDelete();
            $table->string('repo', 500);
            $table->string('branch', 200);
            $table->string('base_dir', 200)->nullable();
            $table->string('install_command', 500)->nullable();
            $table->string('build_command', 500)->nullable();
            $table->string('output_dir', 200)->nullable();
            $table->string('node_version', 4)->default('22');
            $table->boolean('spa')->default(false);
            $table->boolean('deploy_on_push')->default(true);
            $table->longText('env')->nullable();
            $table->json('resources')->nullable();
            $table->string('url', 500)->nullable();
            $table->unsignedBigInteger('live_deployment_id')->nullable();
            $table->string('state', 20)->default('new');
            $table->string('error', 1000)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'slug'], 'serverless_apps_workspace_slug_unique');
            $table->index('integration_id', 'serverless_apps_integration_index');
        });

        Schema::create('serverless_deployments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('serverless_app_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('state', 20)->default('queued');
            $table->string('trigger', 20)->default('manual');
            $table->string('branch', 200)->nullable();
            $table->string('commit', 40)->nullable();
            $table->string('message', 200)->nullable();
            // The build's job on the machine; its log is the build's log.
            $table->uuid('daemon_job_id')->nullable();
            $table->foreignId('machine_id')->nullable()->constrained()->nullOnDelete();
            // What the provider calls this version: a Worker version id, a Lambda version number, or an S3 folder.
            $table->string('version', 200)->nullable();
            $table->json('output')->nullable();
            // What the panel itself did after the build (made the function, switched CloudFront), line by line.
            $table->json('log')->nullable();
            $table->string('error', 2000)->nullable();
            // The deploy a rollback put back.
            $table->unsignedBigInteger('rollback_of')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['serverless_app_id', 'number'], 'serverless_deployments_app_number_unique');
            $table->index('daemon_job_id', 'serverless_deployments_job_index');
        });

        Schema::create('serverless_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('serverless_app_id')->constrained()->cascadeOnDelete();
            $table->string('hostname', 253);
            $table->string('state', 20)->default('pending');
            // Cloudflare's id for the custom domain.
            $table->string('external_id', 200)->nullable();
            // The DNS records to add: ACM's validation record and where to point the name.
            $table->json('records')->nullable();
            $table->string('error', 1000)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            // The same name can wait on DNS in several workspaces; only one can be live (checked as it goes live).
            $table->unique(['serverless_app_id', 'hostname'], 'serverless_domains_app_hostname_unique');
            $table->index('hostname', 'serverless_domains_hostname_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('serverless_domains');
        Schema::dropIfExists('serverless_deployments');
        Schema::dropIfExists('serverless_apps');
    }
};
