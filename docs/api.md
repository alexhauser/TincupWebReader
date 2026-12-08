# Tincup Web Reader HTTP API

All endpoints live below `/api/` and exchange JSON (UTF-8). Timestamps are unix seconds (UTC).
Errors are returned with a 4xx/5xx status and a body like `{"error": "code", "message": "Human readable"}`.

## Authentication

Two mechanisms are supported:

| Client | Mechanism |
|---|---|
| Web app | Session cookie `tincup_session` (HttpOnly, SameSite=Lax) + `X-CSRF-Token` header on every non-GET request. The token is returned by `GET /api/session`. |
| Other apps (e.g. Tincup for Android) | `Authorization: Bearer <token>` with an API token created under *Settings → API tokens*. No CSRF header needed. |

API tokens have a scope. `full` tokens can use the whole API. `mcp` tokens can only call
`POST /api/mcp`, and get `403 insufficient_scope` everywhere else. Token endpoints:

- `GET /api/me/tokens` returns `[{id, name, createdAt, lastUsed, scope}]`.
- `POST /api/me/tokens {name, scope?: "full"|"mcp"}` returns `{id, token, scope}`.
- `DELETE /api/me/tokens/{id}` revokes a token.

Login flow (cookie): `POST /api/auth/login {email, password, remember}` → `{mfaRequired}`.
If `mfaRequired` is true, `POST /api/auth/mfa {code}` with a TOTP or recovery code.

## Main resources

| Method & path | Description |
|---|---|
| `GET /api/session` | Session state, user, prefs, CSRF token, `version` and `build` (deployed git commit or null) |
| `GET /api/servers` | News servers of the user |
| `POST /api/servers`, `PUT /api/servers/{id}`, `DELETE /api/servers/{id}` | Manage servers. Password: omit/`null` = keep, `""` = remove. `downloadBodies: true` downloads missing bodies during the cron run |
| `POST /api/servers/test` | Test connection settings (body like a server, optional `id` to reuse the stored password) |
| `POST /api/servers/{id}/groups/refresh` | Download the active group list (LIST) |
| `GET /api/servers/{id}/groups?filter=&limit=&offset=` | Browse the group list |
| `PUT /api/servers/{id}/subscriptions` | `{changes: {"group.name": true/false}}` |
| `POST /api/servers/{id}/groups/add` | `{name}` subscribe to a group without a full LIST |
| `GET /api/groups` | Subscribed groups with `unread`/`total` counters |
| `GET /api/groups/{id}/threads?unreadOnly=1&sort=date\|activity&limit=&offset=` | Thread list (one entry per thread root) |
| `GET /api/groups/{id}/thread?root=<message-id>` | All articles of a thread in tree order with `depth` |
| `GET /api/groups/{id}/next-unread?after=<articleId>` | Next unread article |
| `GET /api/articles/{id}?markRead=1&html=0&refetch=0` | Decoded article (headers, text, html, attachments) |
| `GET /api/articles/{id}/raw` | Raw article source |
| `GET /api/articles/{id}/attachments/{n}?download=1` | Attachment data |
| `POST /api/articles/read` | `{ids: [...], read: true/false}` |
| `POST /api/groups/{id}/read`, `POST /api/groups/{id}/thread-read {root}`, `POST /api/servers/{id}/read` | Bulk mark read/unread (`{read: bool}`) |
| `POST /api/post` | multipart/form-data or JSON: `serverId, newsgroups (comma separated), subject, body, replyTo?, followupTo?, attachments[]` |
| `GET /api/search?q=&groups=1,2&bodies=1` | Search cached headers (and downloaded bodies) |
| `POST /api/sync` | `{serverId?, groupIds?}` fetch new headers now. Returns `done:false` when the time budget ran out – call again. |
| `POST /api/bodies` | `{serverId?, groupIds?}` download the missing bodies of all cached headers (newest first, skipping articles above `body_prefetch_max_bytes`). Returns `{done, servers: [{serverId, done, fetched, gone, remaining, error, locked?}]}`; `done:false` – call again. Articles the server no longer has are counted as `gone` and not retried. |

## Setup and cron (token protected)

These endpoints do not use sessions. They exist for hosts without shell access and are used by
`deploy/deploy.php`. The token is sent as `X-Setup-Token` / `X-Cron-Token` header, as `token` query
parameter or as `token` field in the JSON body. An empty token in `config.php` disables the endpoints (404).

| Method & path | Token | Description |
|---|---|---|
| `GET /api/setup` | none | `{needsSetup, setupEnabled, databaseOk}`. Works before the schema exists |
| `POST /api/setup/migrate` | setup | Applies pending migrations, returns `{applied, version, build, php, extensions, varWritable, appKeyOk, ...}` |
| `POST /api/setup/opcache-reset` | setup | Clears PHP's opcache so freshly uploaded code is used at once; `{reset}` (false if opcache is off or the reset is not allowed) |
| `POST /api/setup/admin` | setup | `{email, displayName, password}` creates the first administrator (only while no user exists) |
| `POST /api/setup/reset-password` | setup | `{email, password, disableTotp}` sets a new password and logs out all sessions |
| `GET` or `POST /api/cron?token=...` | cron | One cron run (sync due servers, then download missing bodies for servers with `downloadBodies`, daily purge); `?all=1` ignores sync intervals |

## Synchronising client state (Android app)

The server keeps a per-user, monotonically increasing change sequence. Every state change
(servers, subscriptions, read state) is appended to a change log that clients can replay.

1. **Initial state:** `GET /api/sync/state?read=1` →
   ```json
   {
     "seq": 1234,
     "servers": [ { "id": 1, "host": "news.example.com", ... } ],
     "subscriptions": [ { "serverId": 1, "group": "comp.lang.php" } ],
     "read": { "1": ["<msgid1@x>", "<msgid2@y>"] }
   }
   ```
   Store `seq`.

2. **Incremental updates:** `GET /api/sync/changes?since=<seq>&limit=500` →
   ```json
   {
     "seq": 1240, "current": 1240, "complete": true, "reset": false,
     "changes": [
       { "seq": 1235, "entity": "read", "at": 1700000000,
         "data": { "scope": "articles", "serverId": 1, "messageIds": ["<a@b>"], "read": true } },
       { "seq": 1236, "entity": "read",
         "data": { "scope": "group", "serverId": 1, "group": "comp.lang.php", "read": true, "upTo": 1700000000 } },
       { "seq": 1237, "entity": "subscription", "data": { "serverId": 1, "group": "de.test", "subscribed": true } },
       { "seq": 1238, "entity": "server", "data": { "op": "upsert", "server": { ... } } },
       { "seq": 1239, "entity": "server", "data": { "op": "delete", "serverId": 3 } }
     ]
   }
   ```
   Repeat with the returned `seq` until `complete` is true. If `reset` is true the client is too far
   behind (the log is kept for 90 days) and must reload `/api/sync/state`.

   `scope: "group"` means "every article of that group known at time `upTo` was marked".

3. **Pushing local changes:** `POST /api/servers/{serverId}/read-by-message-id`
   `{messageIds: ["<a@b>", ...], read: true}` → `{changed, found}`, or the id based endpoints
   (`POST /api/articles/read`, `POST /api/groups/{id}/read`, ...). Subscriptions and servers are
   changed with the endpoints listed above.

Read state is stored per (server, group, Message-ID). Marking an article read also marks its
cross-posted copies in other subscribed groups of the same server as read.

## MCP connector (Claude)

`POST /api/mcp` is a remote [MCP](https://modelcontextprotocol.io) server. It uses the Streamable
HTTP transport, is stateless, and returns only JSON responses, never SSE.

- **Authentication:** an API token sent as `Authorization: Bearer`. Either scope works. Session
  cookies are not accepted. Without a valid token the server answers `401` with
  `WWW-Authenticate: Bearer`.
- **Messages:** one JSON-RPC 2.0 message per request; batches are rejected.
  - Requests are answered with `200` and a JSON-RPC response.
  - Notifications get `202` with an empty body.
  - `GET` and `DELETE` get `405`, because there is no SSE stream and no session.
- **Protocol versions:** `2025-11-25`, `2025-06-18` and `2025-03-26`. If the client asks for any
  other version, the server answers with the newest one.
- **Methods:** `initialize`, `ping`, `tools/list`, `tools/call`, `prompts/list`, `prompts/get`.

All tools are read-only and never change the read state. They return compact plain text, capped at
about 60,000 characters per call.

| Tool | Arguments | Result |
|---|---|---|
| `list_groups` | – | Subscribed groups per server with unread/total counts and last sync time |
| `get_new_articles` | `groups?` (names, `prefix.*`, ids), `since?` (ISO date/time in UTC, or `12h`/`3d`/`2w`), `includeBodies?` (default true), `maxArticles?` (default 150, max 400), `offset?` | Without `since`: unread articles. With `since`: all articles since then. Results are grouped by group and thread, with condensed bodies (quotes and signatures removed, about 2,500 characters each). Cross-posts appear once. Pages are newest first; when more remain, the result names the next `offset` |
| `get_thread` | `articleId` | Every cached article of the thread, in reply order |
| `get_article` | `articleId`, `full?` | Headers and text; `full` keeps quotes and signature |
| `search_articles` | `query`, `groups?`, `bodies?` (default true), `limit?` (default 50) | Matches, newest first, with snippets |

Bodies missing from the cache are downloaded from the news server and cached. This stops after
`mcp_fetch_budget` seconds (default 15); the remaining articles are listed as
"(text not downloaded)".

Prompt `summarize_new` (arguments `groups?`, `since?`) asks the model to read the new articles and
summarize them per group and topic.
