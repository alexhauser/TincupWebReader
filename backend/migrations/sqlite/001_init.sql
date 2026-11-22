-- Tincup Web Reader schema (SQLite, used for local development and tests).
-- Keep in sync with migrations/mysql/001_init.sql.

CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    email TEXT NOT NULL UNIQUE COLLATE NOCASE,
    display_name TEXT NOT NULL DEFAULT '',
    password_hash TEXT NOT NULL,
    totp_secret_enc TEXT NULL,
    totp_last_step INTEGER NOT NULL DEFAULT 0,
    recovery_codes TEXT NULL,
    is_admin INTEGER NOT NULL DEFAULT 0,
    disabled INTEGER NOT NULL DEFAULT 0,
    prefs TEXT NULL,
    change_seq INTEGER NOT NULL DEFAULT 0,
    created_at INTEGER NOT NULL
);

CREATE TABLE sessions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash TEXT NOT NULL UNIQUE,
    csrf_token TEXT NOT NULL,
    mfa_pending INTEGER NOT NULL DEFAULT 0,
    remember INTEGER NOT NULL DEFAULT 0,
    user_agent TEXT NOT NULL DEFAULT '',
    ip TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL,
    last_seen INTEGER NOT NULL,
    expires_at INTEGER NOT NULL
);
CREATE INDEX ix_sessions_user ON sessions(user_id);

CREATE TABLE api_tokens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    created_at INTEGER NOT NULL,
    last_used INTEGER NULL
);

CREATE TABLE invites (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    token_hash TEXT NOT NULL UNIQUE,
    email TEXT NULL,
    note TEXT NOT NULL DEFAULT '',
    created_by INTEGER NULL,
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    used_at INTEGER NULL,
    used_by INTEGER NULL
);

CREATE TABLE login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ip TEXT NOT NULL,
    email TEXT NOT NULL DEFAULT '',
    success INTEGER NOT NULL DEFAULT 0,
    created_at INTEGER NOT NULL
);
CREATE INDEX ix_login_attempts_ip ON login_attempts(ip, created_at);
CREATE INDEX ix_login_attempts_email ON login_attempts(email, created_at);

CREATE TABLE servers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    host TEXT NOT NULL,
    port INTEGER NOT NULL DEFAULT 119,
    security TEXT NOT NULL DEFAULT 'none',
    trust_all_certs INTEGER NOT NULL DEFAULT 0,
    username TEXT NULL,
    password_enc TEXT NULL,
    from_name TEXT NOT NULL DEFAULT '',
    from_email TEXT NOT NULL DEFAULT '',
    signature TEXT NULL,
    color TEXT NOT NULL DEFAULT '#3F51B5',
    max_articles INTEGER NOT NULL DEFAULT 500,
    sync_enabled INTEGER NOT NULL DEFAULT 1,
    sync_interval INTEGER NOT NULL DEFAULT 60,
    sort_order INTEGER NOT NULL DEFAULT 0,
    groups_listed_at INTEGER NULL,
    last_sync_at INTEGER NULL,
    last_sync_error TEXT NULL,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL
);
CREATE INDEX ix_servers_user ON servers(user_id);

CREATE TABLE newsgroups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    server_id INTEGER NOT NULL REFERENCES servers(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    description TEXT NULL,
    low INTEGER NOT NULL DEFAULT 0,
    high INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'y',
    subscribed INTEGER NOT NULL DEFAULT 0,
    last_number INTEGER NOT NULL DEFAULT 0,
    sort_order INTEGER NOT NULL DEFAULT 0,
    last_sync_at INTEGER NULL,
    UNIQUE (server_id, name)
);
CREATE INDEX ix_newsgroups_sub ON newsgroups(server_id, subscribed);

CREATE TABLE articles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    server_id INTEGER NOT NULL,
    message_id TEXT NOT NULL,
    subject TEXT NOT NULL DEFAULT '',
    from_name TEXT NOT NULL DEFAULT '',
    from_email TEXT NOT NULL DEFAULT '',
    date_utc INTEGER NOT NULL DEFAULT 0,
    refs TEXT NULL,
    parent_message_id TEXT NULL,
    root_message_id TEXT NOT NULL,
    bytes INTEGER NOT NULL DEFAULT 0,
    line_count INTEGER NOT NULL DEFAULT 0,
    has_attachment INTEGER NOT NULL DEFAULT 0,
    is_placeholder INTEGER NOT NULL DEFAULT 0,
    created_at INTEGER NOT NULL,
    UNIQUE (server_id, message_id)
);
CREATE INDEX ix_articles_root ON articles(server_id, root_message_id);
CREATE INDEX ix_articles_parent ON articles(server_id, parent_message_id);

CREATE TABLE article_groups (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    article_id INTEGER NOT NULL REFERENCES articles(id) ON DELETE CASCADE,
    newsgroup_id INTEGER NOT NULL REFERENCES newsgroups(id) ON DELETE CASCADE,
    number INTEGER NOT NULL DEFAULT 0,
    is_read INTEGER NOT NULL DEFAULT 0,
    root_message_id TEXT NOT NULL,
    date_utc INTEGER NOT NULL DEFAULT 0,
    UNIQUE (article_id, newsgroup_id)
);
CREATE INDEX ix_ag_group_root ON article_groups(newsgroup_id, root_message_id);
CREATE INDEX ix_ag_group_read ON article_groups(newsgroup_id, is_read);
CREATE INDEX ix_ag_group_number ON article_groups(newsgroup_id, number);

CREATE TABLE article_bodies (
    article_id INTEGER PRIMARY KEY REFERENCES articles(id) ON DELETE CASCADE,
    raw BLOB NOT NULL,
    search_text TEXT NULL,
    fetched_at INTEGER NOT NULL
);

CREATE TABLE change_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    seq INTEGER NOT NULL,
    entity TEXT NOT NULL,
    payload TEXT NOT NULL,
    created_at INTEGER NOT NULL
);
CREATE INDEX ix_change_log_user_seq ON change_log(user_id, seq);

CREATE TABLE sync_locks (
    name TEXT NOT NULL PRIMARY KEY,
    locked_until INTEGER NOT NULL
);
