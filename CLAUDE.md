# CLAUDE.md

Tincup Web Reader: web NNTP newsreader, companion to the Tincup Newsreader Android app
(`../TincupNewsreader`). Feature parity with the Android app is a goal. User-facing docs are in
`README.md`, the HTTP API in `docs/api.md`.

## Hosting constraints (important)

- Target is shared hosting (e.g. Artfiles): PHP 8.x + MySQL, **FTP only (no SSH), no Node.js**,
  cronjobs from the control panel.
- Nothing may require a shell on the server, a daemon, or Node at runtime. Server-side maintenance
  goes through token-protected HTTP endpoints (`/api/setup/*`, `/api/cron`).
- Remote layout (FTP paths): document root `/example.com/tincupwebreader/www`, code/config/var in
  the sibling `/example.com/tincupwebreader/app` (`www/tincup-root.php` points there).
- The real production site, host and paths are in the git-ignored `CLAUDE.local.md`. Keep
  installation-specific data (domains, paths, hosts, accounts) out of tracked files; use example values.

## Layout

- `backend/` – plain PHP 8.1+ (no framework), PSR-4 `Tincup\` → `src/`
  - `src/Nntp` client, `src/Mime` parsing/rendering/building, `src/Sync` (SyncService, CronRunner, Purger)
  - `src/Service` domain services, `src/Auth`, `src/Http` (Router, Request, Response), `src/Api`
    (`Kernel` = auth/CSRF/errors, `Routes` = all endpoints)
  - `migrations/mysql` and `migrations/sqlite` – keep both in sync; timestamps are unix seconds
  - `public/` – document root: `index.php` (API front controller), `.htaccess`; the frontend build lands here
  - `bin/` – CLI tools (only usable locally or with SSH)
- `frontend/` – Svelte 5 (runes) + TypeScript + Vite SPA; state in `src/lib/store.svelte.ts`,
  hash router, i18n in `src/lib/i18n.ts` (English keys, German dictionary – add German for new strings)
- `deploy/deploy.php` – build + incremental FTP upload + migrations over HTTPS

## Commands

```bash
# backend
cd backend && composer install && vendor/bin/phpunit
php -S 127.0.0.1:8080 -t public dev-router.php      # local API + built SPA (SQLite config)

# frontend
cd frontend && npm install
npm run dev        # :5173, proxies /api to :8080
npm test           # vitest
npm run check      # svelte-check (use this, not bare npx svelte-check)
npm run build      # into ../backend/public

# deployment (needs deploy/deploy.env)
php deploy/deploy.php [--skip-build] [--dry-run] [--full]
php deploy/deploy.php check | migrate | reset-password --email=…
```

## Conventions and gotchas

- Secrets are git-ignored: `backend/config/config.php`, `deploy/deploy.env`,
  `deploy/config.production.php` (holds `app_key`, `setup_token`, `cron_token`). Never commit them.
- Routes: `Router::AUTH_USER` (default), `AUTH_ADMIN`, `AUTH_NONE` (session optional),
  `AUTH_TOKEN` (no session lookup at all; handler checks a config token – works before migrations).
- State changes that the Android app should see must be recorded via `ChangeLog`.
- libcurl does not reuse FTPS control connections; `deploy.php` therefore forbids reuse and retries
  (the host limits concurrent FTP connections).
- `backend/tests/fixtures` are byte-exact (CRLF, `-text` in `.gitattributes`).
