-- Tincup Web Reader schema (MySQL / MariaDB). All timestamps are unix seconds (UTC).

CREATE TABLE users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    display_name VARCHAR(190) NOT NULL DEFAULT '',
    password_hash VARCHAR(255) NOT NULL,
    totp_secret_enc TEXT NULL,
    totp_last_step BIGINT NOT NULL DEFAULT 0,
    recovery_codes TEXT NULL,
    is_admin TINYINT(1) NOT NULL DEFAULT 0,
    disabled TINYINT(1) NOT NULL DEFAULT 0,
    prefs TEXT NULL,
    change_seq BIGINT NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL,
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sessions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    csrf_token CHAR(64) NOT NULL,
    mfa_pending TINYINT(1) NOT NULL DEFAULT 0,
    remember TINYINT(1) NOT NULL DEFAULT 0,
    user_agent VARCHAR(255) NOT NULL DEFAULT '',
    ip VARCHAR(64) NOT NULL DEFAULT '',
    created_at BIGINT NOT NULL,
    last_seen BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    UNIQUE KEY uq_sessions_token (token_hash),
    KEY ix_sessions_user (user_id),
    CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE api_tokens (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    created_at BIGINT NOT NULL,
    last_used BIGINT NULL,
    UNIQUE KEY uq_api_tokens_hash (token_hash),
    CONSTRAINT fk_api_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE invites (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    token_hash CHAR(64) NOT NULL,
    email VARCHAR(190) NULL,
    note VARCHAR(190) NOT NULL DEFAULT '',
    created_by INT UNSIGNED NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    used_at BIGINT NULL,
    used_by INT UNSIGNED NULL,
    UNIQUE KEY uq_invites_token (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(64) NOT NULL,
    email VARCHAR(190) NOT NULL DEFAULT '',
    success TINYINT(1) NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL,
    KEY ix_login_attempts_ip (ip, created_at),
    KEY ix_login_attempts_email (email, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE servers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    name VARCHAR(190) NOT NULL,
    host VARCHAR(255) NOT NULL,
    port INT NOT NULL DEFAULT 119,
    security VARCHAR(10) NOT NULL DEFAULT 'none',
    trust_all_certs TINYINT(1) NOT NULL DEFAULT 0,
    username VARCHAR(255) NULL,
    password_enc TEXT NULL,
    from_name VARCHAR(190) NOT NULL DEFAULT '',
    from_email VARCHAR(190) NOT NULL DEFAULT '',
    signature TEXT NULL,
    color VARCHAR(9) NOT NULL DEFAULT '#3F51B5',
    max_articles INT NOT NULL DEFAULT 500,
    sync_enabled TINYINT(1) NOT NULL DEFAULT 1,
    sync_interval INT NOT NULL DEFAULT 60,
    sort_order INT NOT NULL DEFAULT 0,
    groups_listed_at BIGINT NULL,
    last_sync_at BIGINT NULL,
    last_sync_error TEXT NULL,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    KEY ix_servers_user (user_id),
    CONSTRAINT fk_servers_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE newsgroups (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    server_id INT UNSIGNED NOT NULL,
    name VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    description VARCHAR(255) NULL,
    low BIGINT NOT NULL DEFAULT 0,
    high BIGINT NOT NULL DEFAULT 0,
    status VARCHAR(8) NOT NULL DEFAULT 'y',
    subscribed TINYINT(1) NOT NULL DEFAULT 0,
    last_number BIGINT NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0,
    last_sync_at BIGINT NULL,
    UNIQUE KEY uq_newsgroups (server_id, name),
    KEY ix_newsgroups_sub (server_id, subscribed),
    CONSTRAINT fk_newsgroups_server FOREIGN KEY (server_id) REFERENCES servers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE articles (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    server_id INT UNSIGNED NOT NULL,
    message_id VARCHAR(250) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subject VARCHAR(500) NOT NULL DEFAULT '',
    from_name VARCHAR(255) NOT NULL DEFAULT '',
    from_email VARCHAR(255) NOT NULL DEFAULT '',
    date_utc BIGINT NOT NULL DEFAULT 0,
    refs TEXT NULL,
    parent_message_id VARCHAR(250) CHARACTER SET ascii COLLATE ascii_bin NULL,
    root_message_id VARCHAR(250) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    bytes INT NOT NULL DEFAULT 0,
    line_count INT NOT NULL DEFAULT 0,
    has_attachment TINYINT(1) NOT NULL DEFAULT 0,
    is_placeholder TINYINT(1) NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL,
    UNIQUE KEY uq_articles_msgid (server_id, message_id),
    KEY ix_articles_root (server_id, root_message_id),
    KEY ix_articles_parent (server_id, parent_message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE article_groups (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    article_id INT UNSIGNED NOT NULL,
    newsgroup_id INT UNSIGNED NOT NULL,
    number BIGINT NOT NULL DEFAULT 0,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    root_message_id VARCHAR(250) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    date_utc BIGINT NOT NULL DEFAULT 0,
    UNIQUE KEY uq_article_groups (article_id, newsgroup_id),
    KEY ix_ag_group_root (newsgroup_id, root_message_id),
    KEY ix_ag_group_read (newsgroup_id, is_read),
    KEY ix_ag_group_number (newsgroup_id, number),
    CONSTRAINT fk_ag_article FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE,
    CONSTRAINT fk_ag_group FOREIGN KEY (newsgroup_id) REFERENCES newsgroups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE article_bodies (
    article_id INT UNSIGNED NOT NULL PRIMARY KEY,
    raw LONGBLOB NOT NULL,
    search_text MEDIUMTEXT NULL,
    fetched_at BIGINT NOT NULL,
    CONSTRAINT fk_bodies_article FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE change_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    seq BIGINT NOT NULL,
    entity VARCHAR(32) NOT NULL,
    payload TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    KEY ix_change_log_user_seq (user_id, seq),
    CONSTRAINT fk_change_log_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sync_locks (
    name VARCHAR(100) NOT NULL PRIMARY KEY,
    locked_until BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
