import type {
  ApplyResponse,
  BatchInfo,
  PreviewResponse,
  RowsResponse,
} from './types';

export class ApiError extends Error {
  constructor(message: string, public readonly status: number) {
    super(message);
    this.name = 'ApiError';
  }
}

async function request<T>(path: string, init?: RequestInit): Promise<T> {
  const response = await fetch(path, init);
  const body: unknown = await response.json().catch(() => null);

  if (!response.ok) {
    const message =
      typeof body === 'object' &&
      body !== null &&
      'error' in body &&
      typeof (body as { error?: unknown }).error === 'string'
        ? (body as { error: string }).error
        : `Request failed (${response.status}).`;

    throw new ApiError(message, response.status);
  }

  return body as T;
}

export function previewImport(file: File): Promise<PreviewResponse> {
  const form = new FormData();
  form.append('file', file);

  return request<PreviewResponse>('/api/imports', {
    method: 'POST',
    body: form,
  });
}

export function fetchBatch(token: string): Promise<BatchInfo> {
  return request<BatchInfo>(`/api/imports/${token}`);
}

export interface RowFilters {
  page: number;
  perPage: number;
  action?: string;
  reason?: string;
  q?: string;
}

export function fetchRows(token: string, filters: RowFilters): Promise<RowsResponse> {
  const params = new URLSearchParams();
  params.set('page', String(filters.page));
  params.set('per_page', String(filters.perPage));

  if (filters.action) {
    params.set('action', filters.action);
  }

  if (filters.reason) {
    params.set('reason', filters.reason);
  }

  if (filters.q) {
    params.set('q', filters.q);
  }

  return request<RowsResponse>(`/api/imports/${token}/rows?${params.toString()}`);
}

export function applyImport(token: string): Promise<ApplyResponse> {
  return request<ApplyResponse>(`/api/imports/${token}/apply`, { method: 'POST' });
}

export function rejectsUrl(token: string): string {
  return `/api/imports/${token}/rejects.csv`;
}
