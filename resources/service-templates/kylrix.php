<?php

return [
    'name' => 'Kylrix',
    'category' => 'Self-hosted',
    'description' => 'Zero-exposure secrets and persistent memory for agents. Local-first MCP workspace with an encrypted vault and shared agent sessions.',
    'icon' => 'lock',
    'kind' => 'compose',
    'port' => 5003,
    'web' => true,
    'port_editable' => true,
    'health' => '/api/health',
    'notes' => 'Create the first account in the browser on first visit. Data is stored in SQLite on a named volume. Add a domain for HTTPS so passkeys and secure cookies work.',
    'env' => [
        ['key' => 'APP_URL', 'label' => 'Public URL', 'default' => '{url}'],
        ['key' => 'BETTER_AUTH_SECRET', 'label' => 'Auth secret', 'default' => '{random:32}', 'secret' => true],
        ['key' => 'KYLRIX_MEK', 'label' => 'Vault seal key', 'default' => '{random:32}', 'secret' => true, 'hint' => 'Roots the managed vault seal chain. Keep it backed up.'],
        ['key' => 'KYLRIX_INTERNAL_JOBS_SECRET', 'label' => 'Internal jobs secret', 'default' => '{random:32}', 'secret' => true],
        ['key' => 'ATTACHMENT_URL_SIGNING_SECRET', 'label' => 'Attachment signing secret', 'default' => '{random:32}', 'secret' => true],
    ],
    'files' => [
        'compose.yaml' => <<<'YAML'
services:
  kylrix:
    image: ghcr.io/kylrix/kylrix:latest
    restart: unless-stopped
    environment:
      APP_URL: ${APP_URL}
      BETTER_AUTH_URL: ${APP_URL}
      NEXT_PUBLIC_APP_URL: ${APP_URL}
      NEXT_PUBLIC_APP_URI: ${APP_URL}
      NEXT_PUBLIC_ORIGIN: ${APP_URL}
      BETTER_AUTH_SECRET: ${BETTER_AUTH_SECRET}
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
