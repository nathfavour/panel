<?php

return [
    'install_ready' => (bool) env('DAEMON_INSTALL_READY', false),
    'ca_cert' => env('DAEMON_CA_CERT', storage_path('app/private/daemon-ca.crt')),
    'ca_key' => env('DAEMON_CA_KEY', storage_path('app/private/daemon-ca.key')),
    'gateway_host' => env('DAEMON_GATEWAY_HOST', parse_url((string) env('APP_URL', ''), PHP_URL_HOST)),
    'gateway_secret' => env('DAEMON_GATEWAY_SECRET'),
    'gateway_internal_url' => env('DAEMON_GATEWAY_INTERNAL_URL'),
    'commands_enabled' => (bool) env('DAEMON_COMMANDS_ENABLED', false),
    'package_install_since' => env('DAEMON_PACKAGE_INSTALL_SINCE', '0.1.1-pre.1'),
    'repo_token_since' => env('DAEMON_REPO_TOKEN_SINCE', '0.1.1-pre.10'),
    'inspect_since' => env('DAEMON_INSPECT_SINCE', '0.1.1-pre.16'),
    'systemd_remove_since' => env('DAEMON_SYSTEMD_REMOVE_SINCE', '0.1.1-pre.17'),
    'log_ip_masking_since' => env('DAEMON_LOG_IP_MASKING_SINCE', '0.1.1-pre.21'),

    'project_data_since' => env('DAEMON_PROJECT_DATA_SINCE', '0.1.1-pre.35'),
    'exec_env_since' => env('DAEMON_EXEC_ENV_SINCE', '0.1.1-pre.34'),
    // Coding agent runs each in a fresh container of their own, reaching
    // only the hosts they're allowed (the agent_run job). Older daemons run
    // agents in the Coding agent's shared container, with service_exec.
    'agent_run_since' => env('DAEMON_AGENT_RUN_SINCE', '0.1.1-pre.60'),
    // Builds serverless apps (Cloudflare Workers, AWS Lambda, S3 and CloudFront)
    // in a throwaway container: the serverless_build job.
    'serverless_build_since' => env('DAEMON_SERVERLESS_BUILD_SINCE', '0.1.1-pre.61'),

    'log_skip_since' => env('DAEMON_LOG_SKIP_SINCE', '0.1.1-pre.22'),
    'disk_usage_since' => env('DAEMON_DISK_USAGE_SINCE', '0.1.1-pre.19'),
    // Lists, cleans up and updates container images, and reads their packages.
    'images_since' => env('DAEMON_IMAGES_SINCE', '0.1.1-pre.49'),
    'clone_since' => env('DAEMON_CLONE_SINCE', '0.1.1-pre.23'),
    'wildcard_domains_since' => env('DAEMON_WILDCARD_DOMAINS_SINCE', '0.1.1-pre.34'),
    'policy_since' => env('DAEMON_POLICY_SINCE', '0.1.1-pre.24'),
    'package_versions_since' => env('DAEMON_PACKAGE_VERSIONS_SINCE', '0.1.1-pre.26'),

    'package_add_since' => env('DAEMON_PACKAGE_ADD_SINCE', '0.1.1-pre.35'),
    'tunnel_since' => env('DAEMON_TUNNEL_SINCE', '0.1.1-pre.37'),
    'proxy_choice_since' => env('DAEMON_PROXY_CHOICE_SINCE', '0.1.1-pre.40'),
    // None: deploy an app without installing or starting a reverse proxy.
    'external_proxy_since' => env('DAEMON_EXTERNAL_PROXY_SINCE', '0.1.1-pre.52'),
    'https_choice_since' => env('DAEMON_HTTPS_CHOICE_SINCE', '0.1.1-pre.41'),
    'compose_repo_since' => env('DAEMON_COMPOSE_REPO_SINCE', '0.1.1-pre.38'),
    'host_database_since' => env('DAEMON_HOST_DATABASE_SINCE', '0.1.1-pre.39'),
    'base_dir_since' => env('DAEMON_BASE_DIR_SINCE', '0.1.1-pre.45'),
    'resolve_ref_since' => env('DAEMON_RESOLVE_REF_SINCE', '0.1.1-pre.45'),
    'site_options_since' => env('DAEMON_SITE_OPTIONS_SINCE', '0.1.1-pre.46'),
    'traffic_since' => env('DAEMON_TRAFFIC_SINCE', '0.1.1-pre.46'),
    // Traffic for the sites the machine's own nginx and Apache configs serve,
    // and response times for one of them on request.
    'existing_sites_traffic_since' => env('DAEMON_EXISTING_SITES_TRAFFIC_SINCE', '0.1.1-pre.47'),
    // Traffic for every site the machine serves: Caddy and Traefik, servers
    // in containers, sites with no access log listed (and their log started
    // on request), and log files set by hand.
    'any_site_traffic_since' => env('DAEMON_ANY_SITE_TRAFFIC_SINCE', '0.1.1-pre.48'),
    // CPU and memory limits per app, and registry logins for private images.
    'resource_limits_since' => env('DAEMON_RESOURCE_LIMITS_SINCE', '0.1.1-pre.46'),
    'registry_logins_since' => env('DAEMON_REGISTRY_LOGINS_SINCE', '0.1.1-pre.46'),
    // Railpack and prebuilt images, build settings, volumes, release and
    // post-deploy commands, the shared network, health start periods,
    // installing Docker and reading a repository on any git host.
    'deploy_build_since' => env('DAEMON_DEPLOY_BUILD_SINCE', '0.1.1-pre.51'),
    // Running an app as several copies behind its proxy (the scale job, and
    // replicas on deploys). Unset until a daemon release carries it: no
    // machine is sent a scale job, and apps have no Scaling tab.
    'scaling_since' => env('DAEMON_SCALING_SINCE'),
    // Running an app's copies for another machine's proxy, over a project
    // network (elsewhere deploys, the upstreams and retire jobs). Unset
    // until a daemon release carries it.
    'multi_server_since' => env('DAEMON_MULTI_SERVER_SINCE'),
    // Serving a scaled app's domains from more than one machine (edge proxies,
    // multi-entry TLS certs / DNS-01). Unset until a daemon release carries it.
    'multi_entry_since' => env('DAEMON_MULTI_ENTRY_SINCE'),
    // Scaling a stateless service inside a Compose app (`compose_service` on
    // scale jobs). Unset until a daemon release carries it.
    'compose_scaling_since' => env('DAEMON_COMPOSE_SCALING_SINCE'),
    // A volume mounted read-only (`read_only` on a deploy's volumes), so an
    // app whose volumes are all read-only can be scaled. Unset until a
    // daemon release carries it: no deploy sends it, and such a volume
    // counts as read-write.
    'read_only_volumes_since' => env('DAEMON_READ_ONLY_VOLUMES_SINCE'),
    // Copies of an app whose read-write volumes are on storage they share
    // (`shared_storage` on deploys and scale jobs). Unset until a daemon
    // release carries it: it can't be turned on, and no job sends it.
    'shared_storage_since' => env('DAEMON_SHARED_STORAGE_SINCE'),
    // Coordinated rollouts: a new release staged on every machine before
    // traffic moves, and `retire` with `rollback` to take a staged release
    // away again if one machine fails. Unset until a daemon release
    // carries both: rollouts move one machine at a time.
    'coordinated_rollout_since' => env('DAEMON_COORDINATED_ROLLOUT_SINCE'),
    // Keeping a chosen number of backups of each service on the machine
    // (the backup_to job's keep), instead of always 7. It must name the
    // first daemon release that has serveroshq/daemon#49 (keep, and counting
    // only backups the panel can restore) and #59 (the number taken only
    // once allowed), not v0.1.1-pre.55: an older daemon ignores keep without
    // an error. That is v0.1.1-pre.59. Checked with this default on a real
    // machine running v0.1.1-pre.60, whose daemon-backup crate is the same
    // as pre.59's: with keep 2, two uploads that failed after two good
    // backups left both good ones on the machine. Set empty, machines keep
    // 7 and the number can't be changed.
    'backup_keep_since' => env('DAEMON_BACKUP_KEEP_SINCE', '0.1.1-pre.59'),
    // The first daemon release that says deploy_secrets in its hello
    // (serveroshq/daemon#51): v0.1.1-pre.59. A machine at or past it whose
    // hello still lacks deploy_secrets went through a gateway that drops it,
    // so a bao:// deploy is refused naming the gateway; an older one is told
    // to update its daemon. It only picks those words: secrets go to any
    // machine whose hello says deploy_secrets. Set empty, the refusal names
    // both.
    'deploy_secrets_since' => env('DAEMON_DEPLOY_SECRETS_SINCE', '0.1.1-pre.59'),
    'install_url' => env('DAEMON_INSTALL_URL', rtrim((string) env('APP_URL', ''), '/').'/install.sh'),
    'install_script' => null,
    'releases_url' => env('DAEMON_RELEASES_URL', 'https://releases.serveros.com'),
    'release_pubkey' => env('DAEMON_RELEASE_PUBKEY'),
    'release_feed_url' => env('DAEMON_RELEASE_FEED_URL', 'https://serveros.com/api/daemon/releases/latest'),
    'releases_path' => env('DAEMON_RELEASES_PATH', public_path('releases/daemon')),
    'deploy_token' => env('SERVEROS_DEPLOY_TOKEN'),
    'local_node_port' => env('DAEMON_LOCAL_NODE_PORT'),
    'local_node_ports' => env('DAEMON_LOCAL_NODE_PORTS', ''),
    'panel_url' => env('DAEMON_PANEL_URL', rtrim((string) env('APP_URL', ''), '/')),
    // The CA behind the panel's own HTTPS certificate, when machines can't
    // check it against a public one (a home network, with Caddy's
    // local_certs): the install command pins it (App\Support\PanelCa).
    'panel_ca' => env('DAEMON_PANEL_CA'),
];
