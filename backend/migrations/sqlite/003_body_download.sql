-- Bulk download of article bodies: per-server "download automatically" flag, and a marker for
-- articles the server no longer has (ARTICLE answered 430/423) so they are not retried.
ALTER TABLE servers ADD COLUMN download_bodies INTEGER NOT NULL DEFAULT 0;
ALTER TABLE articles ADD COLUMN body_gone INTEGER NOT NULL DEFAULT 0;
