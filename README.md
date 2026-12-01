# PHP Automatic CRUD Web API

A lightweight, secure, zero-framework **PHP 8.1+** REST API generator that automatically exposes CRUD endpoints, schema validation, dynamic SQL joins, relational loading, and **OpenAPI 3.0 / Swagger UI** documentation for your **MySQL / MariaDB**, **PostgreSQL**, or **SQLite** database.

---

## Features

- **Multi-Database Support:** Works out of the box with **MySQL / MariaDB**, **PostgreSQL**, and **SQLite** via PDO.
- **Security & RBAC:**
  - 100% parameterized PDO prepared statements and schema-validated identifiers (SQL injection safe).
  - System tables (`hascoding_api_auth`, `hascoding_api_logs`) and sensitive columns (`password`, `password_hash`, `secret`, `api_secret`) are automatically hidden.
  - Supports **`Authorization: Bearer <token>`**, **`X-API-Key: <token>`**, and optional query tokens (`?auth_token=` / `?auth_key=`).
  - SHA-256 hashed tokens (`token_hash`) with optional legacy plaintext fallback (`auth_token`), expiration (`last_date`), active toggle (`is_active`), and **RBAC scopes** (`permissions` by HTTP method & `allowed_tables`).
- **Rich Querying, Column Selection & Joins:**
  - Pagination (`?page=1&limit=10`), multi-column sorting (`?sort=-created_at,name`), full-text `LIKE` search (`?search=keyword`).
  - Column projection (`?fields=`, `?select=`, `?columns=`, `table.*`) and exclusion (`?exclude=`).
  - Rich filtering (`?status=active`, `?filter[age][gte]=18`, `eq`, `ne`, `gt`, `gte`, `lt`, `lte`, `like`, `in`, `null`).
  - Dynamic SQL joins (`?join=table:local_col=target_col` or `inner:table:local_col=target_col`) and batch-loaded relations (`?include=relation`) — works with both SQL Foreign Keys and naming conventions (`user_id` → `users.id`).
  - Configurable join JSON output via `.env`: `JOIN_RESPONSE_FORMAT=nested` or `flat` (with per-request `?join_format=` override).
- **Smart CRUD & Validation:**
  - Automatic type, `NOT NULL`, and `maxLength` validation (`422 Unprocessable Entity`).
  - Single & transactional Bulk `POST`, `PUT` (full), `PATCH` (partial), `DELETE`, and `DELETE /{table}/bulk`.
  - Automatic **Soft Delete** when a `deleted_at` column exists (`?with_trashed=1`, `?only_trashed=1`, `?force=true`).
- **Built-in OpenAPI 3.0 & Swagger UI:** Live interactive documentation at `/api/docs` and spec at `/api/openapi.json`.
- **Production Ready:** Configurable CORS, per-token/IP rate limiting (`429`), schema caching, file/database request audit logging, Docker, Apache `.htaccess`, and Nginx config.

---

## Installation

### 1. Clone or Install via Composer

```bash
composer create-project hascoding/webapi myapp
cd myapp
cp .env.example .env
```

*(If deploying without Composer, upload the project files and PHP will automatically use the built-in PSR-4 fallback autoloader in `api/index.php`.)*

### 2. Configure `.env` & Import Database Schema

Edit `.env` with your database settings (`DB_DRIVER=mysql|pgsql|sqlite`), then import the matching SQL file:

- **MySQL / MariaDB:** `api/hascoding_api_auth.sql`
- **PostgreSQL:** `database/schema.pgsql.sql`
- **SQLite:** `database/schema.sqlite.sql`

### 3. Run Locally

**PHP built-in server:**
```bash
composer serve
# or custom port:
php -S 127.0.0.1:6768 router.php
```

**Docker:**
```bash
docker compose up -d --build
```

**Apache / Nginx:**
- Apache uses `api/.htaccess` automatically (`mod_rewrite` required; `Authorization` header forwarding is included).
- For Nginx, see `nginx.conf.example`.

Open Swagger UI at `/api/docs` or check health at `/api/health`.

---

## Configuration (`.env`)

| Variable | Default | Description |
| --- | --- | --- |
| `DB_DRIVER` | `mysql` | Database driver: `mysql`, `pgsql`, or `sqlite` |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `3306` | Database host and port |
| `DB_NAME` / `DB_USER` / `DB_PASS` | `autocreate` / `root` / `` | Database name and credentials |
| `DB_SQLITE_PATH` | `` | SQLite file path (or `:memory:`) |
| `API_DEBUG` | `false` | Include exception details in `500` errors |
| `API_DEFAULT_LIMIT` / `API_MAX_LIMIT` | `10` / `100` | Default and maximum page size |
| `API_ALLOW_DELETE_ALL` | `false` | Enables `DELETE /api/{table}/delete` when `true` |
| `API_STRICT_COLUMNS` | `true` | Reject unknown columns on `POST`/`PUT`/`PATCH` |
| `JOIN_RESPONSE_FORMAT` | `nested` | Join/belongsTo JSON format: `nested` or `flat` |
| `JOIN_MAX_TABLES` | `5` | Maximum tables allowed in a single `?join=` query |
| `AUTH_ENABLED` | `true` | Toggle token authentication |
| `AUTH_ALLOW_QUERY_TOKEN` | `true` | Allow `?auth_token=` / `?auth_key=` query params |
| `AUTH_ALLOW_PLAINTEXT_TOKENS` | `true` | Allow legacy `auth_token` column matching |
| `HIDDEN_TABLES` | `hascoding_api_auth,hascoding_api_logs` | Tables excluded from CRUD and OpenAPI |
| `HIDDEN_COLUMNS` | `password,password_hash,secret,api_secret` | Columns stripped from all responses |
| `CORS_ENABLED` / `CORS_ALLOWED_ORIGINS` | `true` / `*` | CORS headers and `OPTIONS` preflight |
| `RATE_LIMIT_ENABLED` | `true` (`.env.example`) | Enable fixed-window rate limiting (`429`) |
| `RATE_LIMIT_MAX_REQUESTS` / `RATE_LIMIT_WINDOW_SECONDS` | `60` / `60` | Requests allowed per window |
| `SCHEMA_CACHE_TTL` | `0` | Schema cache lifetime in seconds (`0` disables) |
| `LOG_ENABLED` / `LOG_CHANNEL` | `false` / `file` | Audit logging (`file` or `database`) |

---

## Authentication & Tokens

> **Important:** `token_hash` stores the **SHA-256 hash** of your token, not the raw token itself. Always send the **raw token** in your HTTP requests.

For the default demo record in `api/hascoding_api_auth.sql`, the raw token is **`demo-secret-token-change-me`**:

```http
Authorization: Bearer demo-secret-token-change-me
```
or:
```http
X-API-Key: demo-secret-token-change-me
```

Create your own scoped token in MySQL:

```sql
INSERT INTO hascoding_api_auth (name, token_hash, permissions, allowed_tables, is_active, last_date)
VALUES ('Mobile ReadOnly', SHA2('my-super-secret-token', 256), 'GET', 'users,posts', 1, '2027-12-31 23:59:59');
```

---

## API Endpoints

| Method | Endpoint | Description |
| --- | --- | --- |
| `GET` | `/api/health` | Health check (public) |
| `GET` | `/api/openapi.json` | Auto-generated OpenAPI 3.0.3 JSON spec (public) |
| `GET` | `/api/docs` | Interactive Swagger UI (public) |
| `GET` | `/api/{table}` | List records (paginated, filterable, sortable, joinable) |
| `GET` | `/api/{table}/{id}` | Get single record by primary key |
| `GET` | `/api/{table}/{column}/{value}` | Filter records by column value |
| `POST` | `/api/{table}` | Create a single record (object) or bulk create (array of objects) |
| `PUT` | `/api/{table}/{id}` | Full update by primary key (also supports `/{column}/{value}`) |
| `PATCH` | `/api/{table}/{id}` | Partial update by primary key (also supports `/{column}/{value}`) |
| `DELETE` | `/api/{table}/{id}` | Delete (or soft-delete if `deleted_at` exists) by primary key |
| `DELETE` | `/api/{table}/bulk` | Bulk delete via `{"ids": [1, 2, 3]}` or `{"column": "status", "values": [...]}` |
| `DELETE` | `/api/{table}/delete` | Delete all records (requires `API_ALLOW_DELETE_ALL=true`) |

---

## Query Guide

### 1. Pagination, Sorting & Search
```http
GET /api/users?page=1&limit=20&sort=-created_at,name&search=hasan
```
- Prefix a column with `-` in `sort` for `DESC`, or pass `&order=DESC`.
- `search` performs a case-insensitive `LIKE` across visible string/text columns.

### 2. Column Selection & Exclusion
```http
GET /api/users?fields=id,name,email
GET /api/users?select=id,name
GET /api/users?columns=id,name
GET /api/users?exclude=age,notes
GET /api/posts?include=users&fields=id,title,users.name
GET /api/posts?join=users:user_id=id&fields=id,users.*&exclude=users.email
```
- `?fields=`, `?select=`, and `?columns=` are interchangeable aliases.
- Supports `*` (all visible base columns) and `table.*` (all visible columns of a joined/included table).

### 3. Filtering Operators
Direct equality:
```http
GET /api/users?status=active
```
Structured operators (`eq`, `ne`, `gt`, `gte`, `lt`, `lte`, `like`, `in`, `null`):
```http
GET /api/users?filter[age][gte]=18&filter[role][in]=admin,editor
GET /api/users?filter[name][like]=has&filter[deleted_at][null]=1
```

### 4. Joining Tables (`?join=`) & Relations (`?include=`)

**Dynamic SQL Join (`?join=`):**
```http
GET /api/posts?join=users:user_id=id
GET /api/posts?join=inner:users:user_id=id,categories:category_id=id
GET /api/posts?join=users:user_id=id&filter[users.status]=active&sort=-users.name
```
- Syntax: `table:local_col=target_col` (defaults to `LEFT JOIN`) or `inner:table:local_col=target_col`.
- Enforces `HIDDEN_TABLES`, `HIDDEN_COLUMNS`, and token `allowed_tables` RBAC permissions on joined tables.

**Batch Relation Loading (`?include=` / `?with=`):**
```http
GET /api/posts?include=users
GET /api/users/1?include=orders
```
- Resolves `belongsTo` and `hasMany` using SQL Foreign Keys or naming conventions (`user_id` → `users.id`) in batch queries.

**Join Response Formats (`JOIN_RESPONSE_FORMAT` in `.env` or `?join_format=`):**

- `nested` (default):
  ```json
  {
    "id": 1,
    "user_id": 1,
    "title": "Salsa Night",
    "users": {
      "id": 1,
      "name": "Hasan"
    }
  }
  ```
- `flat`:
  ```json
  {
    "id": 1,
    "user_id": 1,
    "title": "Salsa Night",
    "users__id": 1,
    "users__name": "Hasan"
  }
  ```

### 5. Soft Delete
If a table has a `deleted_at` column:
- `DELETE /api/users/3` sets `deleted_at` to the current timestamp instead of removing the row.
- `GET /api/users?with_trashed=1` includes soft-deleted rows; `?only_trashed=1` returns only soft-deleted rows.
- `DELETE /api/users/3?force=true` permanently deletes the row.

---

## HTTP Status Codes

| Code | Meaning |
| --- | --- |
| `200` | OK |
| `201` | Created (`POST` single or bulk insert) |
| `204` | No Content (`OPTIONS` CORS preflight) |
| `400` | Bad Request (malformed JSON, unknown query column/operator) |
| `401` | Unauthorized (missing, invalid, or expired token) |
| `403` | Forbidden (token RBAC scope, disabled token, or `delete-all` disabled) |
| `404` | Not Found (unknown/hidden table or record not found) |
| `405` | Method Not Allowed |
| `422` | Unprocessable Entity (schema validation errors) |
| `429` | Too Many Requests (rate limit exceeded; includes `Retry-After`) |

---

## Running Tests

```bash
composer test
# or: vendor/bin/phpunit --testdox
```
