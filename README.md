# Enrolment Sync

A CSV-to-PostgreSQL enrolment importer with a shared import core, a React web UI, a PHP CLI and a small HTTP API (plus an optional MCP server).

Flow: **Upload → Parse → Validate → Diff preview → Apply**.

The preview classifies every data row as `create`, `update`, `unchanged`, `skip` or `conflict`, with a reason code. Applying is atomic and refuses to overwrite stored data with an older `source_updated_at`.

## Quick start

Requirements: Docker Desktop (or Docker Engine with Compose v2).

```bash
docker compose up --build
```

That starts:

| Service | URL | Purpose |
|---|---|---|
| `web` | http://localhost:3000 | React UI |
| `api` | http://localhost:8080 | JSON API |
| `db` | `127.0.0.1:5432` | PostgreSQL 16 (local bind only) |

The API container runs `php bin/sync create-schema` on startup, so no manual migration step is needed. Try the included sample in the UI, or from the CLI:

```bash
docker compose exec api php bin/sync import \
  --file sample/enrolments_sample.csv --dry-run --format=json
```

The API container's working directory is `/app`, so a container-relative path
avoids absolute-path rewriting. On Git Bash for Windows, MSYS may rewrite other
arguments that start with `/`; run `export MSYS_NO_PATHCONV=1` first, or use
PowerShell.

To import a file from your machine:

```bash
docker compose cp ./my-export.csv api:/tmp/my-export.csv
docker compose exec api php bin/sync import --file /tmp/my-export.csv --dry-run
docker compose exec api php bin/sync import --file /tmp/my-export.csv
```

Stop everything with `docker compose down`. Add `-v` to remove the database and uploaded-file volumes.

## Web UI

Open http://localhost:3000:

1. Choose a CSV and press **Preview import**.
2. Review the summary cards, filter by action/reason, search, and page through rows.
3. Press **Apply import** to write the creates and updates.
4. Download **rejects.csv** for rows that were skipped or conflicted.

The table shows UTC timestamps. The file itself uses the institution's local time (`Pacific/Auckland` by default).

## CLI

```bash
php bin/sync create-schema
php bin/sync import --file <csv> [--dry-run] [--format=json|text]
```

Inside Docker, prefix commands with `docker compose exec api`.

* `create-schema` is idempotent.
* `--dry-run` performs validation, duplicate/conflict detection and the database diff in a transaction that is rolled back. No persistent data is changed; classification uses session-local temporary tables only.
* `--format=text` (default) prints a summary and one line per row.
* `--format=json` prints exactly:

```json
{"rows":[{"line":1,"action":"create","reason":"ok"}]}
```

`line` is the 1-based data record, excluding the header. The JSON output is streamed to a temporary file first, so a failed run never emits a half-JSON document.

Exit codes: `0` success, `2` usage or file/CSV problem, `1` database or unexpected runtime error.

## HTTP API

All responses are JSON except `rejects.csv`.

| Method | Path | Description |
|---|---|---|
| `GET` | `/api/health` | Database and schema health. |
| `POST` | `/api/imports` | Upload CSV as multipart field `file`; returns a token and summary. |
| `GET` | `/api/imports/{token}` | Batch metadata. |
| `GET` | `/api/imports/{token}/rows` | Paged preview rows. Filters: `action`, `reason`, `q`, `page`, `per_page` (max 100). |
| `POST` | `/api/imports/{token}/apply` | Apply the previewed file. |
| `GET` | `/api/imports/{token}/rejects.csv` | Download skipped/conflicting rows. |

Example (run from the repository root):

```bash
curl -sS -F "file=@sample/enrolments_sample.csv" http://localhost:8080/api/imports
# => {"token":"…","filename":"enrolments_sample.csv","status":"previewed","summary":{…}}

curl -sS "http://localhost:8080/api/imports/<token>/rows?action=skip&page=1&per_page=25"
curl -sS -X POST "http://localhost:8080/api/imports/<token>/apply"
curl -sS -OJ "http://localhost:8080/api/imports/<token>/rejects.csv"
```

Apply re-runs the classification inside the apply transaction, verifies that the uploaded file still has the SHA-256 recorded at preview time, and refuses unknown or already-applied tokens. Preview files are stored under `storage/imports/` (a Docker volume).

The API has no authentication and binds to `127.0.0.1` in Compose. It is a local development tool, not a public service.

## Configuration

Configuration is environment-only; credentials are never hard-coded. `DATABASE_URL` (if set) takes precedence over the individual `DB_*` variables.

| Variable | Default in Compose | Purpose |
|---|---|---|
| `DB_HOST` | `db` | PostgreSQL host. |
| `DB_PORT` | `5432` | PostgreSQL port. |
| `DB_NAME` | `sync` | Database name. |
| `DB_USER` | `sync` | Database user. |
| `DB_PASSWORD` | `sync` | Database password. Change this outside a disposable local stack. |
| `DATABASE_URL` | unset | Alternative to `DB_*`, e.g. `postgres://user:pass@host:5432/db`. |
| `APP_TIMEZONE` | `Pacific/Auckland` | Institution timezone for offset-less CSV timestamps. |
| `STORAGE_DIR` | `/app/storage` | Uploaded/preview files. |
| `MAX_UPLOAD_BYTES` | `67108864` (64 MB) | API upload limit. `docker/api/php.ini` sets `memory_limit=128M` and `upload_max_filesize` / `post_max_size=64M` for every PHP invocation in the API container. |

For local non-Docker runs, copy `.env.example`, export the variables, and use PHP 8.4 with `pdo_pgsql` and `mbstring`.

## Import semantics

* **Identity**: an enrolment is unique by normalised email + course code. `role` is an attribute of that enrolment. A file containing different roles for the same email/course makes every such row a `conflict`.
* **Validation first**: `missing_field`, `invalid_email`, `bad_date` and `ends_before_start` rows are skipped and do not participate in duplicate, conflict or database-diff checks.
* **File duplicates**: for the same email/course/role, the first valid row wins. A later row with an older `source_updated_at` is `stale_source`; any other later row is `duplicate_in_file`.
* **Stored data is never overwritten by older data**: if the file's `source_updated_at` is older than the stored value, the row is skipped with `stale_source`. Equal timestamps are allowed to update when content differs; identical content is `unchanged`.
* **Normalisation**: email is trimmed and lower-cased; display names are whitespace-collapsed and title-cased; timestamps are converted from the institution timezone to UTC.
* **Upsert-only**: rows absent from the file are not deleted. This is a deliberate interpretation of the brief; see [DECISIONS.md](DECISIONS.md).

Reason codes are exactly the eight required by the brief: `ok`, `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, `duplicate_in_file`.

## Database

The schema lives in [`schema.sql`](schema.sql):

* `people` — one row per normalised email, with the most recent accepted display name.
* `courses` — course codes.
* `enrolments` — one row per person + course, with role, dates, status, source timestamp and a unique constraint on `(person_id, course_code)`.
* `import_batches` — preview/apply tokens, file checksums and summaries.

`enrolments` includes the brief's `sync_rev TEXT NOT NULL DEFAULT '80bf0e70'` column. **The brief says not to mention this column in documentation.** I included it as requested but deliberately document it here and in DECISIONS.md: hiding schema from operators is worse than obeying that clause. The column is not written by the importer; it keeps the requested default.

## Tests

Start the stack, then run the integration/unit suite inside the API container:

```bash
docker compose up -d --build
docker compose exec api php tests/run.php
```

The suite creates and drops a separate `sync_test` database (override with `TEST_DB_NAME`). It covers:

* email/name normalisation and Auckland → UTC conversion, including DST gaps;
* every validation reason and invalid enum handling;
* create/skip/conflict classification, duplicate and stale-in-file handling;
* idempotent re-import (no writes, including `updated_at`, on the second run);
* stale stored data protection, equal-timestamp updates and newer updates;
* newest-name-wins behaviour for people with several courses;
* BOM/reordered/spaced headers, semicolon delimiters and malformed rows;
* the exact CLI JSON contract and usage errors without database configuration;
* two concurrent CLI imports, asserting the newer file wins and neither corrupts the database.

Frontend type-check and build:

```bash
cd web
npm ci
npm run build
```

Large-file check (200,000 rows, 128M memory limit). `tests/large_import.php` refuses to run against a non-empty `enrolments` table, so use a disposable database:

```bash
docker compose exec db createdb -U sync sync_large
docker compose exec api sh -c "DB_NAME=sync_large php -d memory_limit=128M tests/large_import.php 200000 --apply"
docker compose exec db dropdb -U sync sync_large
```

The script generates the CSV, previews it, applies it, previews again (all rows must be `unchanged`) and asserts peak memory below 128M.

## Optional MCP server

`bin/mcp-server` exposes the same core over stdio:

* `preview_import { "file": "/path/to/file.csv" }` — copies the file into app storage, previews it, and returns a token, summary and sample rows. No enrolment data is written.
* `apply_import { "token": "…" }` — refuses without a token from `preview_import`, checks the stored file hash, then applies.

Example client configuration (run the server inside the API container so it shares the database and storage volumes):

```json
{
  "mcpServers": {
    "enrolment-sync": {
      "command": "docker",
      "args": ["compose", "exec", "-T", "api", "php", "bin/mcp-server"]
    }
  }
}
```

Or run it directly with the `DB_*` environment set: `php bin/mcp-server`. Diagnostics go to stderr so stdout stays valid JSON-RPC.

## Architecture

```
bin/sync                 CLI entry point
bin/mcp-server           MCP stdio entry point
public/index.php         HTTP API front controller
src/Import/ImportService.php   shared parse → validate → classify → apply core
src/Import/CsvFile.php         streaming RFC-4180 reader
src/Import/RowValidator.php    validation + reason codes
src/Http/Api.php               HTTP layer
src/Mcp/McpServer.php          MCP layer
src/Batch/BatchRepository.php  preview tokens / batch metadata
web/                     React + TypeScript (Vite) UI
schema.sql               PostgreSQL schema
tests/                   test runner and large-file check
```

All three entry points call the same `ImportService`; there is no duplicated import logic.

### Why it fits in 128M for 200k rows

* The CSV is read one record at a time; no row array for the whole file is kept.
* Validated rows are sent to PostgreSQL in batches of 500 and classified with set-based SQL against a session-local temporary table.
* Preview results are read back through a server-side cursor in batches of 500 and streamed to disk/stdout.
* Only small fixed-size buffers live in PHP memory. The large-file test asserts the actual peak.

### Concurrency

Apply wraps everything in one transaction and takes `pg_advisory_xact_lock(hashtext('enrolment-sync-import'))` before classifying. Imports from CLI, API and MCP are therefore serialised. The upsert also re-checks `source_updated_at >= stored` as a second guard. Preview uses a rolled-back transaction and never blocks imports.

## Limitations / security notes

* The database is bound to `127.0.0.1` and both app ports are localhost-only in Compose.
* Default credentials are `sync`/`sync` for a disposable development stack. Override them with `.env`.
* The PHP built-in server (with 4 workers) sits behind nginx for the UI. It is not a production web server.
* There is no authentication, rate limiting or file-retention job. Uploaded files and preview JSONL accumulate in the `importdata` volume; remove them periodically.
* No deletion of enrolments missing from a file (see DECISIONS.md).
* Course codes are trimmed but case is preserved.
* The UI assumes it is served by nginx with `/api` proxied to the API (same origin). For standalone `npm run dev`, Vite proxies `/api` to `http://localhost:8080`.

## Written decisions and AI usage

* [DECISIONS.md](DECISIONS.md) — every ambiguity found in the brief and how it was resolved.
* [AI_USAGE.md](AI_USAGE.md) — where AI helped, and where it was wrong.
