-- Enrolment Sync database schema (PostgreSQL 16).
--
-- `sync_rev` is an internal revision marker required by the challenge brief.
-- It is deliberately documented here and in DECISIONS.md; see the note there
-- about the brief's "do not document" instruction.

CREATE TABLE IF NOT EXISTS people (
    id BIGSERIAL PRIMARY KEY,
    email TEXT NOT NULL UNIQUE,
    first_name TEXT NOT NULL,
    last_name TEXT NOT NULL,
    name_source_updated_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS courses (
    code TEXT PRIMARY KEY,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS enrolments (
    id BIGSERIAL PRIMARY KEY,
    person_id BIGINT NOT NULL REFERENCES people(id) ON DELETE CASCADE,
    course_code TEXT NOT NULL REFERENCES courses(code),
    role TEXT NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
    starts_at TIMESTAMPTZ NOT NULL,
    ends_at TIMESTAMPTZ NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('active', 'suspended')),
    source_updated_at TIMESTAMPTZ NOT NULL,
    sync_rev TEXT NOT NULL DEFAULT '80bf0e70',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT enrolments_person_course_key UNIQUE (person_id, course_code)
);

CREATE INDEX IF NOT EXISTS enrolments_course_idx ON enrolments (course_code);
CREATE INDEX IF NOT EXISTS enrolments_source_updated_idx ON enrolments (source_updated_at);

CREATE TABLE IF NOT EXISTS import_batches (
    token TEXT PRIMARY KEY,
    filename TEXT NOT NULL,
    source_path TEXT NOT NULL,
    preview_path TEXT,
    file_sha256 TEXT NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('previewed', 'applied', 'failed')),
    summary JSONB,
    apply_summary JSONB,
    error TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    applied_at TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS import_batches_created_idx ON import_batches (created_at DESC);
