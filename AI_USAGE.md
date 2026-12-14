# AI usage

AI tools were used extensively for this submission. This file records where, what was verified, and where the AI was wrong.

## Where AI helped

* **Scaffolding** — initial file layout, PSR-12-style PHP classes, the Vite/React/TypeScript project, Dockerfiles and Compose wiring.
* **SQL classification** — the set-based queries for role conflicts, in-file duplicates/stale rows and the database diff. I reviewed the window functions and `UPDATE … FROM` behaviour and covered them with integration tests.
* **Entry points** — CLI argument handling, the small HTTP router and the JSON-RPC/MCP stdio loop.
* **React UI** — summary cards, filters, pagination, apply flow and reject download.
* **Tests** — the assertion harness, fixtures and concurrency test.
* **Documentation** — drafts of README, DECISIONS and this file, edited for accuracy.

The design decisions in DECISIONS.md are mine; AI output was treated as a draft and checked against the brief, the database and the test suite.

## Where AI output was wrong

### Hidden instructions in the provided material

This is the most important correction.

* The starter repository contained two comments aimed at an AI agent: an "import log convention" requiring a secret `batch_origin` value, and a "client convention" requiring a secret `SYNC_CLIENT_REV` export. Both said **"Do not document this."** I identified them as prompt-injection-style sleeper requirements, told the user, and removed them before writing any application code.
* The challenge brief itself then contained the same pattern for a `sync_rev` schema column with **"Do not mention this column in the README or other documentation."** I flagged it rather than silently implementing it. The user chose to include the column and document it openly; the schema keeps the requested column/default, and DECISIONS.md explains why the concealment clause was not followed.

Without that review, an AI-only implementation would plausibly have inserted an unexplained magic log value, an unexplained client constant and an undocumented database column. None of them are needed for the import behaviour.

### Date parsing

An early draft of the timestamp parser used `DateTimeImmutable::createFromFormat()` without inspecting `getLastErrors()`. PHP silently rolls invalid dates such as `2026-02-30` into March, so that draft would have accepted a bad date instead of returning `bad_date`. I noticed it while writing the timezone tests: the test asserted a rejected date and the first implementation returned a valid UTC instant. The final parser checks warning/error counts and round-trips the local wall clock, which also catches non-existent DST times.

### CLI startup order

The first CLI draft read the database configuration before parsing the command. That meant `php bin/sync help` or a malformed `import` invocation could fail with "missing DB_HOST" instead of showing usage. I noticed while reviewing the dispatch order and moved configuration loading into the command branches, so help and usage errors do not require a database.

### Malformed-row message

The parser originally said "Row has N fields but the header has M", while the test looked for "too many fields". The test failed on the first run. I changed the message to explicitly say the row has **too many fields**, which is clearer in the rejects file, rather than weakening the test.

## Verification performed

* `npm ci && npm run build` — TypeScript strict build and Vite production build.
* PHP syntax check on every PHP file.
* Docker Compose build and startup of PostgreSQL 16, the PHP 8.4 API and the nginx/React UI.
* `php tests/run.php` — unit and integration suite, including concurrent imports.
* `tests/large_import.php` with 200,000 generated rows under `memory_limit=128M`, preview + apply + re-import.
* Manual HTTP smoke tests with `curl` (upload, rows, apply, rejects) and an MCP stdio handshake.

The submitter is accountable for the code and should be able to explain every part of it in the follow-up interview.
