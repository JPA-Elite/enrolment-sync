import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { applyImport, fetchRows, previewImport, rejectsUrl } from './api';
import type { Action, PreviewResponse, PreviewRow, Reason, Summary } from './types';

const ACTIONS: Action[] = ['create', 'update', 'unchanged', 'skip', 'conflict'];
const REASONS: Reason[] = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
];
const PAGE_SIZE = 50;

const ACTION_LABELS: Record<Action, string> = {
  create: 'Create',
  update: 'Update',
  unchanged: 'Unchanged',
  skip: 'Skip',
  conflict: 'Conflict',
};

const REASON_LABELS: Record<Reason, string> = {
  ok: 'OK',
  invalid_email: 'Invalid email',
  missing_field: 'Missing field',
  bad_date: 'Bad date',
  ends_before_start: 'Ends before start',
  role_conflict_in_file: 'Role conflict in file',
  stale_source: 'Stale source',
  duplicate_in_file: 'Duplicate in file',
};

function errorMessage(error: unknown): string {
  return error instanceof Error ? error.message : 'Something went wrong.';
}

function formatTimestamp(value: string | null): string {
  if (!value) {
    return '—';
  }

  return `${value.slice(0, 10)} ${value.slice(11, 19)} UTC`;
}

function personName(row: PreviewRow): string {
  const name = [row.first_name, row.last_name].filter(Boolean).join(' ');
  return name === '' ? '—' : name;
}

function summaryLine(summary: Summary): string {
  return ACTIONS
    .filter((action) => summary.by_action[action] > 0)
    .map((action) => `${summary.by_action[action]} ${ACTION_LABELS[action].toLowerCase()}`)
    .join(' · ');
}

interface SummaryCardsProps {
  summary: Summary;
  activeAction: 'all' | Action;
  activeReason: 'all' | Reason;
  onAction: (action: 'all' | Action) => void;
  onReason: (reason: 'all' | Reason) => void;
}

function SummaryCards({ summary, activeAction, activeReason, onAction, onReason }: SummaryCardsProps) {
  const reasonEntries = useMemo(
    () =>
      (Object.entries(summary.by_reason) as Array<[Reason, number]>)
        .filter(([, count]) => count > 0)
        .sort((left, right) => right[1] - left[1]),
    [summary],
  );

  return (
    <div className="summary-block">
      <div className="summary-grid">
        <button
          type="button"
          className={`summary-card summary-total${activeAction === 'all' ? ' active' : ''}`}
          onClick={() => onAction('all')}
        >
          <span className="summary-value">{summary.total}</span>
          <span className="summary-label">All rows</span>
        </button>

        {ACTIONS.map((action) => (
          <button
            key={action}
            type="button"
            className={`summary-card action-${action}${activeAction === action ? ' active' : ''}`}
            onClick={() => onAction(activeAction === action ? 'all' : action)}
          >
            <span className="summary-value">{summary.by_action[action]}</span>
            <span className="summary-label">{ACTION_LABELS[action]}</span>
          </button>
        ))}
      </div>

      {reasonEntries.length > 0 && (
        <div className="reason-chips" aria-label="Reasons">
          <span className="reason-chips-label">Reasons:</span>
          {reasonEntries.map(([reason, count]) => (
            <button
              key={reason}
              type="button"
              className={`chip${activeReason === reason ? ' active' : ''}`}
              onClick={() => onReason(activeReason === reason ? 'all' : reason)}
            >
              {REASON_LABELS[reason]} <strong>{count}</strong>
            </button>
          ))}
        </div>
      )}
    </div>
  );
}

export default function App() {
  const [file, setFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<PreviewResponse | null>(null);
  const [appliedSummary, setAppliedSummary] = useState<Summary | null>(null);
  const [rows, setRows] = useState<PreviewRow[]>([]);
  const [page, setPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [totalPages, setTotalPages] = useState(0);
  const [action, setAction] = useState<'all' | Action>('all');
  const [reason, setReason] = useState<'all' | Reason>('all');
  const [search, setSearch] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [loading, setLoading] = useState(false);
  const [rowsLoading, setRowsLoading] = useState(false);
  const [applying, setApplying] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const token = preview?.token ?? null;

  useEffect(() => {
    const timer = window.setTimeout(() => setDebouncedSearch(search.trim()), 300);
    return () => window.clearTimeout(timer);
  }, [search]);

  useEffect(() => {
    if (token === null) {
      setRows([]);
      setTotal(0);
      setTotalPages(0);
      return;
    }

    let cancelled = false;
    setRowsLoading(true);
    setError(null);

    fetchRows(token, {
      page,
      perPage: PAGE_SIZE,
      action: action === 'all' ? undefined : action,
      reason: reason === 'all' ? undefined : reason,
      q: debouncedSearch === '' ? undefined : debouncedSearch,
    })
      .then((result) => {
        if (cancelled) {
          return;
        }

        setRows(result.rows);
        setTotal(result.total);
        setTotalPages(result.total_pages);
      })
      .catch((requestError: unknown) => {
        if (!cancelled) {
          setError(errorMessage(requestError));
        }
      })
      .finally(() => {
        if (!cancelled) {
          setRowsLoading(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [token, page, action, reason, debouncedSearch]);

  async function handlePreview(event: FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault();

    if (file === null) {
      return;
    }

    setLoading(true);
    setError(null);
    setPreview(null);
    setAppliedSummary(null);
    setRows([]);
    setPage(1);
    setAction('all');
    setReason('all');
    setSearch('');
    setDebouncedSearch('');

    try {
      const result = await previewImport(file);
      setPreview(result);
    } catch (requestError: unknown) {
      setError(errorMessage(requestError));
    } finally {
      setLoading(false);
    }
  }

  async function handleApply(): Promise<void> {
    if (preview === null || preview.status === 'applied' || applying) {
      return;
    }

    const confirmed = window.confirm(
      'Apply this import to the database? This writes the create and update rows shown in the preview.',
    );

    if (!confirmed) {
      return;
    }

    setApplying(true);
    setError(null);

    try {
      const result = await applyImport(preview.token);
      setAppliedSummary(result.summary);
      setPreview((current) => (current === null ? current : { ...current, status: 'applied' }));
    } catch (requestError: unknown) {
      setError(errorMessage(requestError));
    } finally {
      setApplying(false);
    }
  }

  function resetFilters(): void {
    setAction('all');
    setReason('all');
    setSearch('');
    setPage(1);
  }

  return (
    <div className="app">
      <header className="app-header">
        <div>
          <p className="eyebrow">Student information system</p>
          <h1>Enrolment Sync</h1>
          <p className="subtitle">
            Upload a CSV, review exactly what will change, then apply it.
          </p>
        </div>
        <div className="header-badges">
          <span className="pill">PHP 8.4</span>
          <span className="pill">PostgreSQL 16</span>
          <span className="pill">React + TypeScript</span>
        </div>
      </header>

      {error !== null && (
        <div className="error-banner" role="alert">
          <span>{error}</span>
          <button type="button" className="link-button" onClick={() => setError(null)}>
            Dismiss
          </button>
        </div>
      )}

      <section className="panel upload-panel">
        <form onSubmit={handlePreview} className="upload-form">
          <div className="file-field">
            <label htmlFor="csv-file">CSV export</label>
            <input
              id="csv-file"
              type="file"
              accept=".csv,text/csv"
              onChange={(event) => {
                setFile(event.target.files?.[0] ?? null);
                setPreview(null);
                setRows([]);
                setAppliedSummary(null);
                setPage(1);
              }}
            />
            <p className="hint">
              The file is validated and diffed against the current database. Nothing is written
              until you press Apply. Maximum size: 64 MB.
            </p>
          </div>
          <button type="submit" className="button primary" disabled={file === null || loading}>
            {loading ? 'Scoring rows…' : 'Preview import'}
          </button>
        </form>
      </section>

      {preview !== null && (
        <>
          <section className="panel">
            <div className="panel-heading">
              <div>
                <h2>Diff preview</h2>
                <p className="muted">
                  {preview.filename} · token <code>{preview.token.slice(0, 12)}…</code>
                </p>
              </div>
              <span className={`status ${preview.status}`}>{preview.status}</span>
            </div>

            <SummaryCards
              summary={preview.summary}
              activeAction={action}
              activeReason={reason}
              onAction={(selected) => {
                setAction(selected);
                setPage(1);
              }}
              onReason={(selected) => {
                setReason(selected);
                setPage(1);
              }}
            />

            {preview.status === 'applied' && (
              <div className="success-banner">
                <strong>Import applied.</strong>{' '}
                {appliedSummary === null
                  ? 'The database was updated.'
                  : `Result: ${summaryLine(appliedSummary)}.`}{' '}
                The table below is the pre-apply preview. Importing the same file again will show
                unchanged rows.
              </div>
            )}

            <div className="actions-row">
              <button
                type="button"
                className="button primary"
                onClick={handleApply}
                disabled={applying || preview.status === 'applied'}
              >
                {applying ? 'Applying…' : preview.status === 'applied' ? 'Applied' : 'Apply import'}
              </button>
              <a className="button secondary" href={rejectsUrl(preview.token)} download>
                Download rejects.csv
              </a>
              <span className="muted action-note">
                Rejects include skipped and conflicting rows. Unchanged rows are already up to date.
              </span>
            </div>
          </section>

          <section className="panel">
            <div className="filters">
              <label>
                <span>Action</span>
                <select
                  value={action}
                  onChange={(event) => {
                    setAction(event.target.value as 'all' | Action);
                    setPage(1);
                  }}
                >
                  <option value="all">All actions</option>
                  {ACTIONS.map((value) => (
                    <option key={value} value={value}>
                      {ACTION_LABELS[value]}
                    </option>
                  ))}
                </select>
              </label>

              <label>
                <span>Reason</span>
                <select
                  value={reason}
                  onChange={(event) => {
                    setReason(event.target.value as 'all' | Reason);
                    setPage(1);
                  }}
                >
                  <option value="all">All reasons</option>
                  {REASONS.map((value) => (
                    <option key={value} value={value}>
                      {REASON_LABELS[value]}
                    </option>
                  ))}
                </select>
              </label>

              <label className="search-field">
                <span>Search</span>
                <input
                  type="search"
                  placeholder="email, name, course, message…"
                  value={search}
                  onChange={(event) => {
                    setSearch(event.target.value);
                    setPage(1);
                  }}
                />
              </label>

              <button type="button" className="button ghost" onClick={resetFilters}>
                Reset filters
              </button>
            </div>

            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Line</th>
                    <th>Action</th>
                    <th>Reason</th>
                    <th>Email</th>
                    <th>Name</th>
                    <th>Course</th>
                    <th>Role</th>
                    <th>Starts (UTC)</th>
                    <th>Ends (UTC)</th>
                    <th>Message</th>
                  </tr>
                </thead>
                <tbody>
                  {rows.map((row) => (
                    <tr key={row.line} className={`row-${row.action}`}>
                      <td className="numeric">{row.line}</td>
                      <td>
                        <span className={`badge action-${row.action}`}>
                          {ACTION_LABELS[row.action]}
                        </span>
                      </td>
                      <td>{REASON_LABELS[row.reason]}</td>
                      <td className="mono">{row.email ?? '—'}</td>
                      <td>{personName(row)}</td>
                      <td className="mono">{row.course_code ?? '—'}</td>
                      <td>{row.role ?? '—'}</td>
                      <td className="numeric">{formatTimestamp(row.starts_at)}</td>
                      <td className="numeric">{formatTimestamp(row.ends_at)}</td>
                      <td className="message-cell">{row.message === '' ? '—' : row.message}</td>
                    </tr>
                  ))}
                  {rows.length === 0 && (
                    <tr>
                      <td colSpan={10} className="empty-cell">
                        {rowsLoading ? 'Loading rows…' : 'No rows match these filters.'}
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>

            <div className="pagination">
              <span className="muted">
                {total === 0
                  ? 'No matching rows'
                  : `Showing ${(page - 1) * PAGE_SIZE + 1}–${Math.min(page * PAGE_SIZE, total)} of ${total}`}
              </span>
              <div className="pagination-buttons">
                <button
                  type="button"
                  className="button ghost"
                  onClick={() => setPage((current) => Math.max(1, current - 1))}
                  disabled={page <= 1 || rowsLoading}
                >
                  Previous
                </button>
                <span className="muted">
                  Page {page} of {Math.max(totalPages, 1)}
                </span>
                <button
                  type="button"
                  className="button ghost"
                  onClick={() => setPage((current) => current + 1)}
                  disabled={page >= totalPages || rowsLoading}
                >
                  Next
                </button>
              </div>
            </div>
          </section>
        </>
      )}
    </div>
  );
}
