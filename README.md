# Tincup Web Reader

A web-based NNTP newsgroup reader for desktop and mobile browsers. Subscriptions and read/unread
state live on your own server, so every device sees the same state.

- **Reading:** threaded group view (tree order), unread counters per group, thread and server, hide read,
  mark read/unread per article, thread, group or server, next-unread navigation, keyboard shortcuts
  (press `?`), swipe navigation on phones.
- **Message display:** MIME (multipart, base64, quoted-printable, any charset), RFC 2047 headers,
  format=flowed, quote colouring, link detection, "remove excess line breaks", raw source view,
  sanitised HTML parts, inline images and attachments, yEnc and uuencode decoding.
- **Posting:** new posts, replies (Followup-To aware), cross-posting, signature, attachments,
  format=flowed output, rendered preview before sending, automatic draft saving.
- **Multiple servers per user:** TLS, STARTTLS, authentication, per-server identity, colour and sync interval.
  NNTP passwords are stored encrypted.
- **Background sync:** a cron job fetches new headers. Bodies are loaded on demand and cached.
- **Accounts:** you plus invited users, password + optional TOTP two-factor login with recovery codes,
  session management, API tokens for other clients (see [docs/api.md](docs/api.md)).
- **Interface:** English and German, light and dark theme, installable as a PWA.
- **Claude connector (MCP):** ask Claude to summarize what is new in your groups (see below).

## Screenshots

Desktop: groups, threaded article list and reading pane side by side.

![Desktop, light theme](docs/screenshots/desktop-light.png)

![Desktop, dark theme](docs/screenshots/desktop-dark.png)

Mobile: thread list, article and reply.

| Thread list | Article | Reply |
|---|---|---|
| <img src="docs/screenshots/mobile-threads-light.png" alt="Thread list on a phone, light theme" width="260"> | <img src="docs/screenshots/mobile-article-light.png" alt="Article on a phone, light theme" width="260"> | <img src="docs/screenshots/mobile-compose-light.png" alt="Writing a reply on a phone, light theme" width="260"> |
| <img src="docs/screenshots/mobile-threads-dark.png" alt="Thread list on a phone, dark theme" width="260"> | <img src="docs/screenshots/mobile-article-dark.png" alt="Article on a phone, dark theme" width="260"> | <img src="docs/screenshots/mobile-compose-dark.png" alt="Writing a reply on a phone, dark theme" width="260"> |

The screenshots show made-up demo content; all names and addresses are fictional.

## Architecture

| Part | Technology |
|---|---|
| Backend | PHP ≥ 8.1, no framework, PDO (MySQL/MariaDB in production, SQLite for development) — `backend/` |
| Frontend | Svelte 5 + TypeScript + Vite single-page app — `frontend/`, built into `backend/public/` |
| Sync | `backend/bin/sync.php` (CLI cron) or `GET /api/cron?token=…` (URL cron), both via `Sync\CronRunner` |
| Deployment | `deploy/deploy.php`: FTP upload plus token-protected HTTPS setup endpoints, no SSH needed |

The document root is `backend/public/` (on the server: `www/`). Everything else (code, config, vendor,
`var/`) stays outside of it.

## Local development

Requirements: PHP 8.1+ (extensions pdo_sqlite or pdo_mysql, openssl, mbstring, iconv), Composer, Node.js 20+.

```bash
cd backend
composer install
cp config/config.example.php config/config.php
php bin/generate-key.php            # put the output into config.php as app_key
# in config.php: use the SQLite dsn and set 'secure_cookies' => false
php bin/migrate.php
php bin/create-user.php --email=me@example.com --name="Me" --admin
php -S 127.0.0.1:8080 -t public dev-router.php

cd ../frontend
npm install
npm run dev                          # http://localhost:5173 (proxies /api to :8080)
```

Tests: `cd backend && vendor/bin/phpunit` and `cd frontend && npm test`.
Quick NNTP connectivity check: `php bin/nntp-check.php --host=news.example.com --security=tls --group=some.group`.

## Installation on shared hosting with FTP only

No SSH is needed. Everything that would normally run on the server's command line (database
migrations, creating the first account, password recovery, cron) works over HTTPS and is protected by
random tokens in `config.php`.

Requirements: PHP 8.1+ with MySQL/MariaDB, FTP access and outbound connections to your news server(s)
on the host. PHP 8.1+ with the curl extension, Composer and Node.js 20+ on your computer.

Directory layout on the server (paths as shown in the FTP client; `example.com` stands for your
domain, `nntp.example.com` for the subdomain the app runs on):

| Path | Content |
|---|---|
| `/example.com/tincupwebreader/www` | Document root of the subdomain: the web app and `index.php` |
| `/example.com/tincupwebreader/app` | Code, `config/config.php`, `var/`. Not reachable from the web |

1. **Subdomain:** in your hosting provider's control panel, create the subdomain (e.g.
   `nntp.example.com`) with the document root `/example.com/tincupwebreader/www`, and enable HTTPS (Let's Encrypt) for it. The app redirects
   all requests to HTTPS.
2. **Database:** create a MySQL database and user in the control panel and note host, database name, user and password.
3. **Deployment settings:** copy `deploy/deploy.env.example` to `deploy/deploy.env` and fill in the FTP
   host and user. Check that it works: `php deploy/deploy.php check`.
4. **Production config:** run `php deploy/deploy.php`. The first run only creates
   `deploy/config.production.php` with a new `app_key`, `setup_token` and `cron_token`, then stops.
   Enter the database settings (`dsn`, `user`, `password`) in that file.
   **Back up this file.** Without `app_key`, the stored NNTP passwords and TOTP secrets cannot be
   decrypted. It is git-ignored and uploaded as `app/config/config.php` with every deployment.
5. **Deploy:** run `php deploy/deploy.php` again. It builds the frontend, installs the production
   Composer dependencies, uploads all files via FTP (TLS) and runs the database migrations through
   `https://<site>/api/setup/migrate`. It also prints warnings about missing PHP extensions.
6. **First account:** open the site. As long as no account exists, it shows a setup form. Enter the
   `setup_token` from `config.production.php` and create your administrator account. Then enable
   two-factor authentication under *Settings → Security*, add your news server and subscribe to groups.
   Invite others under *Settings → Administration*.
7. **Cron:** new headers are fetched by a cron job every 5–10 minutes. Either create a cronjob in the
   control panel that calls the URL

   ```
   https://nntp.example.com/api/cron?token=<cron_token>
   ```

   or, if your host's cronjobs can run PHP scripts, the script `/example.com/tincupwebreader/app/bin/sync.php`.
   An external service such as cron-job.org can also call the URL. Each server is synced according
   to its own interval. One URL run uses at most `cron_budget` seconds (default 45, automatically
   kept below PHP's `max_execution_time`) and continues on the next run. For servers with *Also download
   message texts in the background* enabled, the remaining time of a run is used to download the bodies
   of cached articles from the last `body_retention_days` (skipping articles larger than
   `body_prefetch_max_bytes`, default 1 MB). Old cache entries are purged once a day (`retention_days`,
   `body_retention_days`).

**Updates:** run `php deploy/deploy.php` again. Only changed files are uploaded (a manifest with file
hashes is kept in `app/.deploy-manifest.json`), files that no longer exist are deleted, and pending
migrations are applied. Options: `--skip-build`, `--dry-run` (only list the changes), `--full`
(upload everything, e.g. after files were changed or deleted by hand on the server).

**Versions:** the version follows semantic versioning; `App::VERSION` in `backend/src/App.php` is the
source of truth, `frontend/package.json` is kept in sync. Each deployment records the git commit it was
built from, and *Settings → About* shows both, e.g. `0.2.0 (84cb999)`. A commit marked `-dirty` was
deployed with uncommitted changes (the deployment warns about this). To make a release, run
`php deploy/deploy.php release patch` (or `minor`, `major`, `x.y.z`) on a clean working tree: it
bumps the version, commits "Release vX.Y.Z" and tags it `vX.Y.Z`. Then
`git push --follow-tags` and deploy.

**Troubleshooting**

- *FTP TLS certificate not accepted:* use the host name the certificate was issued for as `FTP_HOST`,
  or set `FTP_TLS_VERIFY="0"`. Without any TLS support on the server: `FTP_TLS="none"`.
- *530 / connection refused during upload:* the script uses one connection at a time and retries
  automatically. If it still gives up, wait a minute and run it again; already uploaded files are skipped.
- *Site says "Server is not configured correctly":* `config/config.php` is missing or broken, or PHP is
  not allowed to read the `app` directory next to the document root (`open_basedir`). The PHP error log
  of the hosting account has the details.
- *Migration request fails with HTTP 500:* check the database settings in `deploy/config.production.php`.

**Forgot your password?** Run
`php deploy/deploy.php reset-password --email=you@example.com [--disable-totp]`.
It uses the `setup_token`. All sessions of that account are logged out.

To disable the HTTP setup and cron endpoints, empty `setup_token` or `cron_token`.

With SSH access, the scripts in `bin/` (`migrate.php`, `create-user.php`, `invite.php`,
`reset-password.php`, `sync.php`, `nntp-check.php`) can be used instead.

## Using Tincup from Claude (MCP connector)

Tincup has a built-in remote MCP server at `/api/mcp`. Claude can use it to read your subscribed
groups and summarize what's new. It is read-only and never marks anything as read.

1. In Tincup, go to *Settings → API tokens* and create a token with access **Claude connector (read-only)**.
   The page then shows a ready-to-copy command.
2. Add the connector to Claude Code:
   ```bash
   claude mcp add --transport http tincup https://nntp.example.com/api/mcp      --header "Authorization: Bearer tcp_…"
   ```
   Add `--scope user` to make it available in all your projects.
3. Ask, for example: *"What's new in de.comp.lang.php since yesterday?"*, or run the prompt
   `/mcp__tincup__summarize_new` (optional arguments: groups such as `de.comp.*`, and `since`
   such as `3d`).

Tools: `list_groups`, `get_new_articles` (unread articles, or everything since a date), `get_thread`,
`get_article` and `search_articles`. Article texts that aren't cached yet are downloaded within a time
budget, `mcp_fetch_budget`, which defaults to 15 s. Data is only as fresh as the last sync, so a cron
job helps. To have the texts ready ahead of time, also enable *Also download message texts in the
background* in the server settings.

Custom connectors in claude.ai (web, desktop and mobile apps) need an OAuth login. Tincup doesn't
support that yet, so the connector works with Claude Code only for now.

## Security notes

- Login is throttled per account and IP. Sessions use HttpOnly/SameSite cookies, every
  state-changing request with a session cookie needs a CSRF token, and cross-origin requests are
  rejected. Other clients authenticate with revocable API tokens (`Authorization: Bearer`). Tokens
  with the *Claude connector* scope can only call the read-only MCP endpoint.
- TOTP secrets and NNTP passwords are encrypted with AES-256-GCM using `app_key`.
- HTML message parts are sanitised (DOMPurify) and rendered in a sandboxed iframe without scripts.
  Remote images are blocked by the Content-Security-Policy.
- `setup_token` and `cron_token` are 256-bit random values compared in constant time. The setup
  form can only create an account while no account exists. Keep the cron URL private (it can only
  trigger a sync).
- Attachments are served with `nosniff`, a sandboxing CSP, and as downloads (except common image types).
