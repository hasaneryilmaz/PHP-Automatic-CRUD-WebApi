-- PHP Automatic CRUD Web API v2 - PostgreSQL Schema

CREATE TABLE IF NOT EXISTS "hascoding_api_auth" (
  "id" SERIAL PRIMARY KEY,
  "name" VARCHAR(100) NOT NULL DEFAULT 'default',
  "auth_token" VARCHAR(255) NULL,
  "token_hash" CHAR(64) NULL UNIQUE,
  "permissions" VARCHAR(100) NOT NULL DEFAULT '*',
  "allowed_tables" TEXT NOT NULL DEFAULT '*',
  "rate_limit" INTEGER NULL,
  "is_active" BOOLEAN NOT NULL DEFAULT TRUE,
  "last_date" TIMESTAMP NULL,
  "created_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS "hascoding_api_logs" (
  "id" BIGSERIAL PRIMARY KEY,
  "token_id" INTEGER NULL,
  "method" VARCHAR(10) NOT NULL,
  "path" VARCHAR(255) NOT NULL,
  "status_code" INTEGER NOT NULL,
  "ip_address" VARCHAR(45) NOT NULL,
  "duration_ms" NUMERIC(10,2) NOT NULL DEFAULT 0.00,
  "created_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
