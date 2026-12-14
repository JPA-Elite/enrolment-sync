export type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export type Reason =
  | 'ok'
  | 'invalid_email'
  | 'missing_field'
  | 'bad_date'
  | 'ends_before_start'
  | 'role_conflict_in_file'
  | 'stale_source'
  | 'duplicate_in_file';

export interface Summary {
  total: number;
  by_action: Record<Action, number>;
  by_reason: Partial<Record<Reason, number>>;
  counts: Array<{ action: Action; reason: Reason; count: number }>;
}

export interface PreviewRow {
  line: number;
  action: Action;
  reason: Reason;
  message: string;
  email: string | null;
  first_name: string | null;
  last_name: string | null;
  course_code: string | null;
  role: string | null;
  starts_at: string | null;
  ends_at: string | null;
  status: string | null;
  source_updated_at: string | null;
}

export interface PreviewResponse {
  token: string;
  filename: string;
  status: 'previewed' | 'applied';
  summary: Summary;
}

export interface RowsResponse {
  rows: PreviewRow[];
  page: number;
  per_page: number;
  total: number;
  total_pages: number;
  summary: Summary;
}

export interface ApplyResponse {
  token: string;
  status: 'applied';
  summary: Summary;
}

export interface BatchInfo {
  token: string;
  filename: string;
  status: 'previewed' | 'applied' | 'failed';
  summary: Summary | null;
  apply_summary: Summary | null;
  error: string | null;
  created_at: string;
  applied_at: string | null;
}
