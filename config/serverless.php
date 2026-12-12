<?php

return [
    // Serverless apps: a repository built on one of the workspace's own
    // machines, in a throwaway container, and deployed to Cloudflare
    // (Workers) or AWS (Lambda, or S3 and CloudFront). Turned off, the pages
    // and the API answer 404 and pushes start nothing.
    'enabled' => (bool) env('SERVEROS_SERVERLESS', true),

    // The image a build runs in, by Node.js major version.
    'images' => [
        '20' => env('SERVERLESS_IMAGE_NODE_20', 'node:20-bookworm'),
        '22' => env('SERVERLESS_IMAGE_NODE_22', 'node:22-bookworm'),
        '24' => env('SERVERLESS_IMAGE_NODE_24', 'node:24-bookworm'),
    ],

    // How long one build may take, in seconds.
    'build_timeout' => (int) env('SERVERLESS_BUILD_TIMEOUT', 1800),

    // The tools a build uses to deploy, pinned so a new major release
    // doesn't change what a deploy does without anyone choosing it.
    'tools' => [
        'wrangler' => env('SERVERLESS_WRANGLER', 'wrangler@4'),
        'opennext_cloudflare' => env('SERVERLESS_OPENNEXT_CLOUDFLARE', '@opennextjs/cloudflare@1'),
    ],

    // The compatibility date new Workers get when the repository has no
    // wrangler config of its own.
    'compatibility_date' => env('SERVERLESS_COMPATIBILITY_DATE', '2025-09-01'),

    // Where the providers' APIs are. Only changed to test against local
    // stand-ins: `panel` is what this panel calls, `builder` what a build
    // container on a machine calls (null: the provider's own address).
    'endpoints' => [
        'cloudflare' => env('SERVERLESS_CLOUDFLARE_API'),
        'cloudflare_builder' => env('SERVERLESS_CLOUDFLARE_API_BUILDER'),
        // One address for S3, Lambda, IAM, ACM and STS (like LocalStack's), path-style for S3.
        'aws' => env('SERVERLESS_AWS_ENDPOINT'),
        'aws_builder' => env('SERVERLESS_AWS_ENDPOINT_BUILDER'),
        'cloudfront' => env('SERVERLESS_CLOUDFRONT_ENDPOINT'),
    ],
];
