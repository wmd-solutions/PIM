-- Fájl mentési útvonala: database/schema.sql
-- Funkció: Hibrid adatbázis séma (SQLite / MariaDB kompatibilis alapstruktúra).

CREATE TABLE IF NOT EXISTS jobs (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    job_type VARCHAR(32) NOT NULL,
    tool_key VARCHAR(64) DEFAULT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    progress INT NOT NULL DEFAULT 0,
    status_text VARCHAR(255) NOT NULL DEFAULT '',
    session_id VARCHAR(128) NOT NULL,
    download_token_hash VARCHAR(128) DEFAULT NULL,
    payload_json TEXT NOT NULL,
    result_data_json TEXT DEFAULT NULL,
    result_file VARCHAR(255) DEFAULT NULL,
    download_name VARCHAR(255) DEFAULT NULL,
    error_message TEXT DEFAULT NULL,
    created_at BIGINT NOT NULL,
    started_at BIGINT DEFAULT NULL,
    completed_at BIGINT DEFAULT NULL
);

CREATE INDEX IF NOT EXISTS idx_jobs_status_created ON jobs (status, created_at);
CREATE INDEX IF NOT EXISTS idx_jobs_session ON jobs (session_id);

CREATE TABLE IF NOT EXISTS search_cache (
    query_hash VARCHAR(64) NOT NULL PRIMARY KEY,
    query_text VARCHAR(255) NOT NULL,
    results_json LONGTEXT NOT NULL,
    result_count INT NOT NULL DEFAULT 0,
    hit_count INT NOT NULL DEFAULT 1,
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_search_cache_expires ON search_cache (expires_at);

CREATE TABLE IF NOT EXISTS audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_type VARCHAR(64) NOT NULL,
    ip_hash VARCHAR(64) NOT NULL,
    details_json TEXT DEFAULT NULL,
    created_at BIGINT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_audit_logs_created ON audit_logs (created_at);