<?php
declare(strict_types=1);

namespace Tincup\Api;

use Tincup\App;
use Tincup\Http\HttpException;
use Tincup\Http\Request;
use Tincup\Http\Response;
use Tincup\Http\Router;
use Tincup\Mcp\McpServer;

final class Routes
{
    public const DEFAULT_PREFS = [
        'theme' => 'system',          // system | light | dark
        'language' => 'auto',         // auto | en | de
        'hideRead' => false,
        'threadSort' => 'date',       // date | activity
        'textSize' => 15,             // px
        'reflow' => true,             // remove excess line breaks
        'preferHtml' => false,
        'showImages' => true,
        'monoFont' => false,
        'navBarExpanded' => false,
        'activeServerId' => null,
        'activeGroupId' => null,
        'collapsedServers' => [],
    ];

    public static function register(Router $r, Kernel $k): void
    {
        $db = $k->app->db();

        // ------------------------------------------------------------ session / auth

        $r->get('/api/session', function (Request $req) use ($k) {
            if ($req->user === null) {
                return [
                    'authenticated' => false,
                    'mfaPending' => $req->session !== null && (int)$req->session['mfa_pending'] === 1,
                    'version' => App::VERSION,
                    'build' => App::build(),
                    'setupRequired' => $k->setup->publicStatus()['needsSetup'],
                ];
            }
            return ['authenticated' => true, 'version' => App::VERSION, 'build' => App::build()] + self::me($req, $k);
        }, Router::AUTH_NONE);

        $r->post('/api/auth/login', function (Request $req) use ($k) {
            $res = new Response();
            $result = $k->auth->login($req, $res, $req->str('email'), (string)$req->input('password', ''), $req->bool('remember', true));
            $data = Response::json($result + ['ok' => true]);
            $data->cookies = $res->cookies;
            return $data;
        }, Router::AUTH_NONE);

        $r->post('/api/auth/mfa', function (Request $req) use ($k) {
            $k->auth->completeMfa($req, $req->str('code'));
            return ['ok' => true];
        }, Router::AUTH_NONE);

        $r->post('/api/auth/logout', function (Request $req) use ($k) {
            $res = Response::json(['ok' => true]);
            $k->auth->logout($req, $res);
            return $res;
        }, Router::AUTH_NONE);

        $r->get('/api/invites/{token}', function (Request $req, array $p) use ($k) {
            $inv = $k->auth->findInvite($p['token']);
            return ['valid' => $inv !== null, 'email' => $inv['email'] ?? null];
        }, Router::AUTH_NONE);

        $r->post('/api/invites/{token}/accept', function (Request $req, array $p) use ($k) {
            $res = Response::json(['ok' => true]);
            $k->auth->acceptInvite($req, $res, $p['token'], $req->str('email'), $req->str('displayName'), (string)$req->input('password', ''));
            return $res;
        }, Router::AUTH_NONE);

        // ------------------------------------------------------------ setup & cron (token protected)
        // For hosts without shell access. See README "Installation".

        $r->get('/api/setup', fn() => $k->setup->publicStatus(), Router::AUTH_TOKEN);

        $r->post('/api/setup/migrate', function (Request $req) use ($k) {
            $k->setup->requireToken($req, 'setup');
            return $k->setup->migrate();
        }, Router::AUTH_TOKEN);

        $r->post('/api/setup/opcache-reset', function (Request $req) use ($k) {
            $k->setup->requireToken($req, 'setup');
            return $k->setup->resetOpcache();
        }, Router::AUTH_TOKEN);

        $r->post('/api/setup/admin', function (Request $req) use ($k) {
            $k->setup->requireToken($req, 'setup');
            $id = $k->setup->createFirstAdmin($req->str('email'), $req->str('displayName'), (string)$req->input('password', ''));
            return ['ok' => true, 'userId' => $id];
        }, Router::AUTH_TOKEN);

        $r->post('/api/setup/reset-password', function (Request $req) use ($k) {
            $k->setup->requireToken($req, 'setup');
            $k->setup->resetPassword($req->str('email'), (string)$req->input('password', ''), $req->bool('disableTotp'));
            return ['ok' => true];
        }, Router::AUTH_TOKEN);

        $cron = function (Request $req) use ($k) {
            $k->setup->requireToken($req, 'cron');
            ignore_user_abort(true);
            $budget = \Tincup\Sync\CronRunner::webBudget($k->app);
            return (new \Tincup\Sync\CronRunner($k->app))->run($budget, $req->query('all') === '1');
        };
        $r->get('/api/cron', $cron, Router::AUTH_TOKEN);
        $r->post('/api/cron', $cron, Router::AUTH_TOKEN);

        // ------------------------------------------------------------ current user

        $r->put('/api/me', function (Request $req) use ($k, $db) {
            $db->update('users', ['display_name' => mb_substr($req->str('displayName'), 0, 190)], 'id = :id', ['id' => $req->userId()]);
            return ['ok' => true];
        });

        $r->put('/api/me/password', function (Request $req) use ($k) {
            $k->auth->changePassword($req->userId(), (string)$req->input('current', ''), (string)$req->input('new', ''), $req->session['id'] ?? null);
            return ['ok' => true];
        });

        $r->put('/api/me/prefs', function (Request $req) use ($k, $db) {
            $current = json_decode((string)$req->user['prefs'], true) ?: [];
            $prefs = array_replace(self::DEFAULT_PREFS, $current);
            foreach ($req->json() as $key => $value) {
                if (array_key_exists($key, self::DEFAULT_PREFS)) {
                    $prefs[$key] = $value;
                }
            }
            // Store only deviations from the defaults, so changed defaults reach existing users
            $stored = array_filter($prefs, fn($v, $key) => $v !== self::DEFAULT_PREFS[$key], ARRAY_FILTER_USE_BOTH);
            $db->update('users', ['prefs' => json_encode((object)$stored)], 'id = :id', ['id' => $req->userId()]);
            return ['prefs' => $prefs];
        });

        $r->post('/api/me/totp/begin', fn(Request $req) => $k->auth->beginTotp($req->user));
        $r->post('/api/me/totp/enable', fn(Request $req) => ['recoveryCodes' => $k->auth->enableTotp($req->userId(), $req->str('secret'), $req->str('code'))]);
        $r->post('/api/me/totp/disable', function (Request $req) use ($k) {
            $k->auth->disableTotp($req->userId(), (string)$req->input('password', ''));
            return ['ok' => true];
        });

        $r->get('/api/me/sessions', function (Request $req) use ($k) {
            $current = $req->session['id'] ?? null;
            return array_map(static fn($s) => [
                'id' => (int)$s['id'],
                'userAgent' => $s['user_agent'],
                'ip' => $s['ip'],
                'createdAt' => (int)$s['created_at'],
                'lastSeen' => (int)$s['last_seen'],
                'current' => (int)$s['id'] === (int)$current,
            ], $k->auth->listSessions($req->userId()));
        });
        $r->delete('/api/me/sessions/{id}', function (Request $req, array $p) use ($k) {
            $k->auth->revokeSession($req->userId(), (int)$p['id']);
            return ['ok' => true];
        });

        $r->get('/api/me/tokens', fn(Request $req) => array_map(static fn($t) => [
            'id' => (int)$t['id'], 'name' => $t['name'], 'createdAt' => (int)$t['created_at'],
            'lastUsed' => $t['last_used'] !== null ? (int)$t['last_used'] : null,
            'scope' => $t['scope'],
        ], $db->all('SELECT * FROM api_tokens WHERE user_id = ? ORDER BY id', [$req->userId()])));
        $r->post('/api/me/tokens', fn(Request $req) => $k->auth->createApiToken($req->userId(), $req->str('name'), $req->str('scope', 'full')));
        $r->delete('/api/me/tokens/{id}', function (Request $req, array $p) use ($db) {
            $db->exec('DELETE FROM api_tokens WHERE id = ? AND user_id = ?', [(int)$p['id'], $req->userId()]);
            return ['ok' => true];
        });

        // ------------------------------------------------------------ MCP connector (Claude)

        // AUTH_NONE: the MCP server authenticates bearer tokens itself (no cookies, own 401 response).
        $r->post(McpServer::PATH, fn(Request $req) => $k->mcp->handle($req), Router::AUTH_NONE);

        // ------------------------------------------------------------ admin

        $r->get('/api/admin/users', fn() => array_map(static fn($u) => [
            'id' => (int)$u['id'], 'email' => $u['email'], 'displayName' => $u['display_name'],
            'isAdmin' => (bool)$u['is_admin'], 'disabled' => (bool)$u['disabled'],
            'totp' => !empty($u['totp_secret_enc']), 'createdAt' => (int)$u['created_at'],
        ], $db->all('SELECT * FROM users ORDER BY id')), Router::AUTH_ADMIN);

        $r->put('/api/admin/users/{id}', function (Request $req, array $p) use ($db) {
            $id = (int)$p['id'];
            if ($id === $req->userId()) {
                throw new HttpException(422, 'self', 'You cannot change your own account here');
            }
            $data = [];
            if ($req->input('disabled') !== null) {
                $data['disabled'] = $req->bool('disabled') ? 1 : 0;
            }
            if ($req->input('isAdmin') !== null) {
                $data['is_admin'] = $req->bool('isAdmin') ? 1 : 0;
            }
            if ($data) {
                $db->update('users', $data, 'id = :id', ['id' => $id]);
                if (!empty($data['disabled'])) {
                    $db->exec('DELETE FROM sessions WHERE user_id = ?', [$id]);
                }
            }
            return ['ok' => true];
        }, Router::AUTH_ADMIN);

        $r->delete('/api/admin/users/{id}', function (Request $req, array $p) use ($k, $db) {
            $id = (int)$p['id'];
            if ($id === $req->userId()) {
                throw new HttpException(422, 'self', 'You cannot delete your own account');
            }
            foreach ($db->column('SELECT id FROM servers WHERE user_id = ?', [$id]) as $sid) {
                $k->servers->delete($id, (int)$sid);
            }
            $db->exec('DELETE FROM users WHERE id = ?', [$id]);
            return ['ok' => true];
        }, Router::AUTH_ADMIN);

        $r->get('/api/admin/invites', fn() => array_map(static fn($i) => [
            'id' => (int)$i['id'], 'email' => $i['email'], 'note' => $i['note'],
            'createdAt' => (int)$i['created_at'], 'expiresAt' => (int)$i['expires_at'],
            'usedAt' => $i['used_at'] !== null ? (int)$i['used_at'] : null,
        ], $db->all('SELECT * FROM invites ORDER BY id DESC LIMIT 100')), Router::AUTH_ADMIN);

        $r->post('/api/admin/invites', fn(Request $req) => $k->auth->createInvite(
            $req->userId(), $req->str('email') ?: null, $req->str('note'), max(1, min(60, $req->int('days', 7)))
        ), Router::AUTH_ADMIN);

        $r->delete('/api/admin/invites/{id}', function (Request $req, array $p) use ($db) {
            $db->exec('DELETE FROM invites WHERE id = ?', [(int)$p['id']]);
            return ['ok' => true];
        }, Router::AUTH_ADMIN);

        // ------------------------------------------------------------ servers & groups

        $r->get('/api/servers', fn(Request $req) => $k->servers->list($req->userId()));
        $r->post('/api/servers', fn(Request $req) => $k->servers->toApi($k->servers->create($req->userId(), $req->json())));
        $r->put('/api/servers/{id}', fn(Request $req, array $p) => $k->servers->toApi($k->servers->update($req->userId(), (int)$p['id'], $req->json())));
        $r->delete('/api/servers/{id}', function (Request $req, array $p) use ($k) {
            $k->servers->delete($req->userId(), (int)$p['id']);
            return ['ok' => true];
        });
        $r->post('/api/servers/test', function (Request $req) use ($k) {
            $existing = $req->int('id') ? $k->servers->get($req->userId(), $req->int('id')) : null;
            return $k->servers->test($req->json(), $existing);
        });
        $r->post('/api/servers/{id}/groups/refresh', fn(Request $req, array $p) => ['count' => $k->groups->refreshList($req->userId(), (int)$p['id'])]);
        $r->get('/api/servers/{id}/groups', fn(Request $req, array $p) => $k->groups->available(
            $req->userId(), (int)$p['id'], (string)$req->query('filter', ''), (int)$req->query('limit', '200'), (int)$req->query('offset', '0')
        ));
        $r->post('/api/servers/{id}/groups/add', function (Request $req, array $p) use ($k) {
            $g = $k->groups->addByName($req->userId(), (int)$p['id'], $req->str('name'));
            return ['id' => (int)$g['id'], 'name' => $g['name']];
        });
        $r->put('/api/servers/{id}/subscriptions', function (Request $req, array $p) use ($k) {
            $changes = $req->input('changes', []);
            if (!is_array($changes)) {
                throw new HttpException(422, 'invalid', 'changes must be an object');
            }
            $k->groups->setSubscriptions($req->userId(), (int)$p['id'], array_map('boolval', $changes));
            return ['ok' => true];
        });
        $r->post('/api/servers/{id}/read', fn(Request $req, array $p) => ['changed' => $k->articles->markServer($req->userId(), (int)$p['id'], $req->bool('read', true))]);

        $r->get('/api/groups', fn(Request $req) => $k->groups->subscribed($req->userId()));
        $r->get('/api/groups/{id}/threads', fn(Request $req, array $p) => $k->articles->threads(
            $req->userId(), (int)$p['id'], $req->query('unreadOnly') === '1', (string)$req->query('sort', 'date'),
            (int)$req->query('limit', '100'), (int)$req->query('offset', '0')
        ));
        $r->get('/api/groups/{id}/thread', fn(Request $req, array $p) => $k->articles->thread($req->userId(), (int)$p['id'], (string)$req->query('root', '')));
        $r->post('/api/groups/{id}/read', fn(Request $req, array $p) => ['changed' => $k->articles->markGroup($req->userId(), (int)$p['id'], $req->bool('read', true))]);
        $r->post('/api/groups/{id}/thread-read', fn(Request $req, array $p) => ['changed' => $k->articles->markThread($req->userId(), (int)$p['id'], $req->str('root'), $req->bool('read', true))]);
        $r->get('/api/groups/{id}/next-unread', fn(Request $req, array $p) => ['next' => $k->articles->nextUnread(
            $req->userId(), (int)$p['id'], $req->query('after') !== null ? (int)$req->query('after') : null
        )]);

        // ------------------------------------------------------------ articles

        $r->get('/api/articles/{id}', function (Request $req, array $p) use ($k) {
            $prefs = json_decode((string)$req->user['prefs'], true) ?: [];
            $html = $req->query('html') !== null ? $req->query('html') === '1' : (bool)($prefs['preferHtml'] ?? false);
            return $k->articles->show($req->userId(), (int)$p['id'], null, $html, $req->query('markRead', '1') === '1', $req->query('refetch') === '1');
        });

        $r->get('/api/articles/{id}/raw', function (Request $req, array $p) use ($k) {
            $article = $k->articles->getArticle($req->userId(), (int)$p['id']);
            $raw = $k->articles->raw($req->userId(), $article);
            return Response::json(['raw' => \Tincup\Mime\Charset::ensureUtf8($raw)]);
        });

        $r->get('/api/articles/{id}/attachments/{n}', function (Request $req, array $p) use ($k) {
            $a = $k->articles->attachment($req->userId(), (int)$p['id'], (int)$p['n']);
            $safeInline = in_array($a['contentType'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp'], true);
            $download = $req->query('download') === '1' || !$safeInline;
            $type = $safeInline ? $a['contentType'] : 'application/octet-stream';
            $fallbackName = preg_replace('/[^\x20-\x7e]|["\\\\]/', '_', $a['filename']);
            return new Response(200, [
                'Content-Type' => $type,
                'Content-Length' => (string)strlen($a['data']),
                'Content-Disposition' => ($download ? 'attachment' : 'inline') . '; filename="' . $fallbackName . '"; filename*=UTF-8\'\'' . rawurlencode($a['filename']),
                'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
                'Cache-Control' => 'private, max-age=86400',
            ], $a['data']);
        });

        $r->post('/api/articles/read', function (Request $req) use ($k) {
            $ids = $req->input('ids', []);
            if (!is_array($ids)) {
                throw new HttpException(422, 'invalid', 'ids must be an array');
            }
            return ['changed' => $k->articles->markArticles($req->userId(), $ids, $req->bool('read', true))];
        });

        // Mark read/unread by Message-ID (for API clients that do not know server-side article ids)
        $r->post('/api/servers/{id}/read-by-message-id', function (Request $req, array $p) use ($k, $db) {
            $server = $k->servers->get($req->userId(), (int)$p['id']);
            $msgIds = $req->input('messageIds', []);
            if (!is_array($msgIds)) {
                throw new HttpException(422, 'invalid', 'messageIds must be an array');
            }
            $ids = [];
            foreach (array_chunk(array_values(array_filter($msgIds, 'is_string')), 300) as $chunk) {
                $ids = array_merge($ids, $db->column('SELECT id FROM articles WHERE server_id = ? AND message_id IN (' . \Tincup\Db\Db::placeholders(count($chunk)) . ')',
                    array_merge([(int)$server['id']], $chunk)));
            }
            return ['changed' => $k->articles->markArticles($req->userId(), $ids, $req->bool('read', true)), 'found' => count($ids)];
        });

        $r->delete('/api/articles/{id}', function (Request $req, array $p) use ($k) {
            $k->articles->deleteLocal($req->userId(), (int)$p['id']);
            return ['ok' => true];
        });

        // ------------------------------------------------------------ posting

        $r->post('/api/post', function (Request $req) use ($k) {
            $attachments = [];
            $max = (int)$k->app->config('max_upload_bytes');
            $files = $req->files['attachments'] ?? null;
            if (is_array($files) && isset($files['name'])) {
                $names = (array)$files['name'];
                foreach ($names as $i => $name) {
                    $err = ((array)$files['error'])[$i] ?? UPLOAD_ERR_NO_FILE;
                    if ($err === UPLOAD_ERR_NO_FILE) {
                        continue;
                    }
                    $size = ((array)$files['size'])[$i] ?? 0;
                    if ($err !== UPLOAD_ERR_OK || $size > $max) {
                        throw new HttpException(413, 'upload_failed', 'Attachment "' . $name . '" is too large or could not be uploaded');
                    }
                    $tmp = ((array)$files['tmp_name'])[$i];
                    $type = ((array)$files['type'])[$i] ?: 'application/octet-stream';
                    if (!preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $type)) {
                        $type = 'application/octet-stream';
                    }
                    $attachments[] = ['filename' => basename((string)$name), 'contentType' => strtolower($type), 'data' => (string)file_get_contents($tmp)];
                }
            }
            $groups = $req->input('newsgroups', []);
            if (is_string($groups)) {
                $groups = preg_split('/[\s,]+/', $groups);
            }
            return $k->posts->post(
                $req->userId(),
                $req->int('serverId'),
                (array)$groups,
                $req->str('subject'),
                (string)$req->input('body', ''),
                $req->int('replyTo') ?: null,
                $attachments,
                $req->str('followupTo') ?: null,
            );
        });

        // ------------------------------------------------------------ search & sync

        $r->get('/api/search', function (Request $req) use ($k) {
            $groups = array_filter(array_map('intval', explode(',', (string)$req->query('groups', ''))));
            return $k->articles->search($req->userId(), (string)$req->query('q', ''), $groups, $req->query('bodies') === '1');
        });

        $r->post('/api/sync', function (Request $req) use ($k) {
            $userId = $req->userId();
            $budget = (int)$k->app->config('web_sync_budget', 20);
            @set_time_limit($budget + 30);
            ignore_user_abort(true);
            $deadline = microtime(true) + $budget;
            $serverIds = $req->int('serverId') ? [$req->int('serverId')] : array_column($k->servers->list($userId), 'id');
            $groupIds = $req->input('groupIds');
            $results = [];
            $done = true;
            foreach ($serverIds as $sid) {
                $server = $k->servers->get($userId, (int)$sid);
                $r = $k->sync->syncServer($server, $deadline, is_array($groupIds) ? array_map('intval', $groupIds) : null);
                $results[] = ['serverId' => (int)$sid] + $r;
                if (!$r['done']) {
                    $done = false;
                }
                if (microtime(true) >= $deadline) {
                    $done = false;
                    break;
                }
            }
            return ['done' => $done, 'servers' => $results];
        });

        // Downloads missing article bodies of the cached headers (all servers, one server or some
        // groups). Time limited like /api/sync - repeat until done.
        $r->post('/api/bodies', function (Request $req) use ($k) {
            $userId = $req->userId();
            $budget = (int)$k->app->config('web_sync_budget', 20);
            @set_time_limit($budget + 30);
            ignore_user_abort(true);
            $deadline = microtime(true) + $budget;
            $serverIds = $req->int('serverId') ? [$req->int('serverId')] : array_column($k->servers->list($userId), 'id');
            $groupIds = $req->input('groupIds');
            $results = [];
            $done = true;
            foreach ($serverIds as $sid) {
                $server = $k->servers->get($userId, (int)$sid);
                if (microtime(true) >= $deadline) {
                    $done = false;
                    break;
                }
                $r = $k->bodies->fetchServer($server, $deadline, is_array($groupIds) ? array_map('intval', $groupIds) : null);
                $results[] = ['serverId' => (int)$sid] + $r;
                if (!$r['done']) {
                    $done = false;
                }
            }
            return ['done' => $done, 'servers' => $results];
        });

        $r->get('/api/sync/changes', fn(Request $req) => $k->changeLog->since($req->userId(), (int)$req->query('since', '0'), min(1000, (int)$req->query('limit', '500'))));

        // Full state snapshot for API clients (e.g. the Android app) to (re)initialise their state.
        $r->get('/api/sync/state', function (Request $req) use ($k, $db) {
            $userId = $req->userId();
            $seq = $k->changeLog->currentSeq($userId);
            $servers = $k->servers->list($userId);
            $groups = $db->all('SELECT g.server_id, g.name FROM newsgroups g JOIN servers s ON s.id = g.server_id WHERE s.user_id = ? AND g.subscribed = 1', [$userId]);
            $readOnly = $req->query('read') === '1';
            $read = [];
            if ($readOnly) {
                $rows = $db->all('SELECT DISTINCT a.server_id, a.message_id FROM article_groups ag JOIN articles a ON a.id = ag.article_id JOIN servers s ON s.id = a.server_id WHERE s.user_id = ? AND ag.is_read = 1', [$userId]);
                foreach ($rows as $row) {
                    $read[(int)$row['server_id']][] = $row['message_id'];
                }
            }
            return [
                'seq' => $seq,
                'servers' => $servers,
                'subscriptions' => array_map(static fn($g) => ['serverId' => (int)$g['server_id'], 'group' => $g['name']], $groups),
                'read' => $readOnly ? $read : null,
            ];
        });
    }

    public static function me(Request $req, Kernel $k): array
    {
        $u = $req->user;
        $prefs = array_replace(self::DEFAULT_PREFS, json_decode((string)$u['prefs'], true) ?: []);
        return [
            'user' => [
                'id' => (int)$u['id'],
                'email' => $u['email'],
                'displayName' => $u['display_name'],
                'isAdmin' => (bool)$u['is_admin'],
                'totpEnabled' => !empty($u['totp_secret_enc']),
            ],
            'prefs' => $prefs,
            'csrfToken' => $req->session['csrf_token'] ?? null,
        ];
    }
}
