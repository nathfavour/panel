<?php

return [
    'name' => 'Kylrix',
    'category' => 'Self-hosted',
    'description' => 'Stores secrets, agent memory, and shared sessions.',
    'icon' => 'lock',
    'kind' => 'compose',
    'port' => 5003,
    'web' => true,
    'port_editable' => true,
    'health' => '/api/health',
    'notes' => 'Needs an x86-64 (amd64) machine; there is no arm64 image yet. Create the first account in the browser on first visit, then set Allow email/password sign-ups to false. Data is stored in SQLite on a named volume. Add a domain for HTTPS so passkeys and secure cookies work.',
    'env' => [
        ['key' => 'APP_URL', 'label' => 'Public URL', 'default' => '{url}'],
        ['key' => 'AUTH_EMAIL_PASSWORD_SIGNUP', 'label' => 'Allow email/password sign-ups', 'default' => 'true', 'hint' => 'Set to false once your account exists.'],
        ['key' => 'BETTER_AUTH_SECRET', 'label' => 'Auth secret', 'default' => '{random:32}', 'secret' => true],
        ['key' => 'KYLRIX_MEK', 'label' => 'Vault seal key', 'default' => '{random:32}', 'secret' => true, 'hint' => 'Roots the managed vault seal chain. Keep it backed up.'],
        ['key' => 'KYLRIX_INTERNAL_JOBS_SECRET', 'label' => 'Internal jobs secret', 'default' => '{random:32}', 'secret' => true],
        ['key' => 'ATTACHMENT_URL_SIGNING_SECRET', 'label' => 'Attachment signing secret', 'default' => '{random:32}', 'secret' => true],
    ],
    'files' => [
        'compose.yaml' => <<<'YAML'
services:
  kylrix:
    image: ghcr.io/kylrix/kylrix:0ce045c63705d9ae9c55ba96f847f95bd7cb4420
    restart: unless-stopped
    environment:
      APP_URL: ${APP_URL}
      BETTER_AUTH_URL: ${APP_URL}
      NEXT_PUBLIC_APP_URL: ${APP_URL}
      NEXT_PUBLIC_APP_URI: ${APP_URL}
      NEXT_PUBLIC_ORIGIN: ${APP_URL}
      BETTER_AUTH_SECRET: ${BETTER_AUTH_SECRET}
      AUTH_EMAIL_PASSWORD_SIGNUP: ${AUTH_EMAIL_PASSWORD_SIGNUP}
      KYLRIX_MEK: ${KYLRIX_MEK}
      KYLRIX_INTERNAL_JOBS_SECRET: ${KYLRIX_INTERNAL_JOBS_SECRET}
      ATTACHMENT_URL_SIGNING_SECRET: ${ATTACHMENT_URL_SIGNING_SECRET}
    ports:
      - "127.0.0.1:${PORT}:3000"
    volumes:
      - data:/app/data
volumes:
  data:
YAML,
    ],
];
