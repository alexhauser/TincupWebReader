<?php
// Copy to config.php and adjust. config.php must never be committed or be web-accessible.
return [
    'db' => [
        // MySQL / MariaDB (production). Host, database name and user are shown in the hosting
        // control panel (database section).
        'dsn' => 'mysql:host=localhost;dbname=tincup;charset=utf8mb4',
        'user' => 'tincup',
        'password' => 'change-me',
        // SQLite (local development):
        // 'dsn' => 'sqlite:' . __DIR__ . '/../var/dev.sqlite',
    ],

    // 32 random bytes, base64 encoded. Generate with:  php bin/generate-key.php
    // Used to encrypt NNTP passwords and TOTP secrets. Losing it means re-entering those.
    'app_key' => '',

    // Tokens for installation/maintenance over HTTP (hosts without SSH). 64 random hex characters
    // each, e.g. from:  php -r "echo bin2hex(random_bytes(32));"   Leave empty to disable.
    // setup_token: database migrations, first admin account, password recovery (deploy/deploy.php).
    'setup_token' => '',
    // cron_token: URL cron  https://<site>/api/cron?token=<cron_token>
    'cron_token' => '',
    // Time budget (seconds) of one URL cron run. Automatically lowered below max_execution_time.
    'cron_budget' => 45,

    // Public base URL of the installation, without trailing slash (used for invite links).
    'base_url' => 'https://news.example.com',

    // Send cookies with the Secure flag. Only disable for local http development.
    'secure_cookies' => true,

    // Optional domain used to generate Message-IDs for posted articles (e.g. your own domain).
    // Leave null to let the news server assign Message-IDs.
    'message_id_domain' => null,

    // Cache retention: article headers older than this (days) are purged unless still unread
    // in a subscribed group. Bodies are purged after body_retention_days.
    'retention_days' => 180,
    'body_retention_days' => 60,

    // "Download message texts" (manual, or automatically per server during the cron run) skips
    // articles larger than this many bytes (binaries). 0 = no limit.
    'body_prefetch_max_bytes' => 1000000,

    // Time budget (seconds) for a manual sync triggered from the web UI per request.
    'web_sync_budget' => 20,

    // Max upload size for attachments when posting (bytes).
    'max_upload_bytes' => 4 * 1024 * 1024,

    // Time budget (seconds) the MCP connector (/api/mcp) may spend downloading missing article
    // bodies per request; articles not fetched in time are listed without body.
    'mcp_fetch_budget' => 15,
];
