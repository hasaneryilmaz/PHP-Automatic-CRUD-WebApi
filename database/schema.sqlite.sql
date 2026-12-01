-- PHP Automatic CRUD Web API v2 - SQLite Schema

CREATE TABLE IF NOT EXISTS "hascoding_api_auth" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "name" TEXT NOT NULL DEFAULT 'default',
  "auth_token" TEXT NULL,
  "token_hash" TEXT NULL UNIQUE,
  "permissions" TEXT NOT NULL DEFAULT '*',
  "allowed_tables" TEXT NOT NULL DEFAULT '*',
  "rate_limit" INTEGER NULL,
  "is_active" INTEGER NOT NULL DEFAULT 1,
  "last_date" TEXT NULL,
  "created_at" TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS "hascoding_api_logs" (
  "id" INTEGER PRIMARY KEY AUTOINCREMENT,
  "token_id" INTEGER NULL,
  "method" TEXT NOT NULL,
  "path" TEXT NOT NULL,
  "status_code" INTEGER NOT NULL,
  "ip_address" TEXT NOT NULL,
  "duration_ms" REAL NOT NULL DEFAULT 0.0,
  "created_at" TEXT NOT NULL DEFAULT (datetime('now'))
);
