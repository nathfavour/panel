<?php

namespace App\Support\Serverless;

use App\Models\Workspace;
use App\Support\GitHub\GitHubApp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * What a GitHub repository is, read from its package.json without cloning
 * it: Next.js, or a static site and where its build puts the files. Public
 * repositories are read without a token; private ones with the workspace's
 * GitHub App. Anything else is left for the person to pick.
 */
final class ServerlessDetect
{
    /** Static site generators by package, with the folder their build writes. */
    private const array STATIC = [
        'astro' => ['Astro', 'dist'],
        '@sveltejs/kit' => ['SvelteKit', 'build'],
        'gatsby' => ['Gatsby', 'public'],
        '@11ty/eleventy' => ['Eleventy', '_site'],
        'vitepress' => ['VitePress', '.vitepress/dist'],
        '@docusaurus/core' => ['Docusaurus', 'build'],
        'react-scripts' => ['Create React App', 'build'],
        '@angular/core' => ['Angular', 'dist'],
        'nuxt' => ['Nuxt (generate)', '.output/public'],
        'vite' => ['Vite', 'dist'],
    ];

    /**
     * @return array{found: bool, framework: string|null, label: string|null, outputDir: string|null, buildCommand: string|null, note: string|null}
     */
    public function detect(Workspace $workspace, string $repo, string $branch, ?string $baseDir = null): array
    {
        $none = ['found' => false, 'framework' => null, 'label' => null, 'outputDir' => null, 'buildCommand' => null, 'note' => null];
        if (preg_match('#^https://github\.com/([A-Za-z0-9-]+)/([A-Za-z0-9._-]+?)(?:\.git)?/?$#', $repo, $m) !== 1) {
            return [...$none, 'note' => (string) __('Only GitHub repositories are read ahead of time. Pick what it is below.')];
        }
        $dir = trim((string) $baseDir, '/');
        $package = $this->file($workspace, $m[1], $m[2], $branch, ($dir === '' ? '' : $dir.'/').'package.json');
        if ($package === null) {
            $index = $this->file($workspace, $m[1], $m[2], $branch, ($dir === '' ? '' : $dir.'/').'index.html');

            return $index === null
                ? [...$none, 'note' => (string) __('ServerOS couldn’t read a package.json there. Check the branch and folder, or connect the GitHub App for a private repository.')]
                : ['found' => true, 'framework' => 'static', 'label' => (string) __('Plain HTML'), 'outputDir' => '.', 'buildCommand' => null, 'note' => null];
        }
        $json = json_decode($package, true);
        $deps = is_array($json) ? [...(array) ($json['dependencies'] ?? []), ...(array) ($json['devDependencies'] ?? [])] : [];

        if (isset($deps['next'])) {
            return ['found' => true, 'framework' => 'nextjs', 'label' => 'Next.js', 'outputDir' => null, 'buildCommand' => null, 'note' => null];
        }
        foreach (self::STATIC as $name => [$label, $output]) {
            if (isset($deps[$name])) {
                $note = $name === '@sveltejs/kit' && ! isset($deps['@sveltejs/adapter-static'])
                    ? (string) __('SvelteKit needs @sveltejs/adapter-static to build a static site.') : null;

                return ['found' => true, 'framework' => 'static', 'label' => $label, 'outputDir' => $output, 'buildCommand' => $name === 'nuxt' ? 'npx nuxi generate' : null, 'note' => $note];
            }
        }

        return ['found' => true, 'framework' => 'static', 'label' => (string) __('Node.js site'), 'outputDir' => null, 'buildCommand' => null, 'note' => (string) __('ServerOS didn’t recognise the framework. It builds with the build script and looks for index.html in dist, build, out or public.')];
    }

    private function file(Workspace $workspace, string $owner, string $repo, string $branch, string $path): ?string
    {
        $token = GitHubApp::enabled() ? app(GitHubApp::class)->tokenFor($workspace, $owner, $repo) : null;
        try {
            $response = Http::withHeaders(array_filter([
                'Accept' => 'application/vnd.github.raw+json',
                'Authorization' => $token === null ? null : 'Bearer '.$token,
                'X-GitHub-Api-Version' => '2022-11-28',
            ]))->timeout(10)->get('https://api.github.com/repos/'.$owner.'/'.$repo.'/contents/'.implode('/', array_map('rawurlencode', explode('/', $path))), ['ref' => $branch]);
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() ? $response->body() : null;
    }
}
