<?php

namespace App\Support\Serverless;

/**
 * A target's part of a build: the shell that deploys what was built, the
 * settings it reads (never stored), and settings that are fine to store.
 */
final readonly class BuildPlan
{
    /**
     * @param  string  $deploy  shell run after the build, in the app's folder
     * @param  array<string, string>  $secrets  handed to the build as it's sent, never stored (tokens, upload forms)
     * @param  array<string, string>  $env  plain settings for the build
     * @param  list<string>  $notes  lines for the deploy's log, about what was made
     */
    public function __construct(
        public string $deploy,
        public array $secrets = [],
        public array $env = [],
        public array $notes = [],
    ) {}
}
