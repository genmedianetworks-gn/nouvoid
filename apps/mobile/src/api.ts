import * as SecureStore from 'expo-secure-store';

import { API_URL } from './health';

export type Organization = {
  id: number;
  type: 'nasional' | 'regional' | 'chapter';
  name: string;
  status: string;
  parent?: { id: number; name: string } | null;
};

export type Me = {
  name: string;
  email: string;
  member: { member_number: string | null } | null;
};

export type Profile = {
  full_name: string;
  member_number: string | null;
  type: 'anggota_chapter' | 'privater';
  status: string;
  membership: { organization: Organization } | null;
  paid_until: string | null;
};

export type Motorcycle = { id: number; variant: string; year: number; color: string | null };

export type Page<T> = { data: T[]; meta: { current_page: number; last_page: number } };

export class ApiError extends Error {
  constructor(
    public code: string,
    message: string,
  ) {
    super(message);
  }
}

const TOKEN_KEY = 'nouvoid.token';

export const tokenStore = {
  get: () => SecureStore.getItemAsync(TOKEN_KEY),
  set: (token: string) => SecureStore.setItemAsync(TOKEN_KEY, token),
  clear: () => SecureStore.deleteItemAsync(TOKEN_KEY),
};

export async function api<T>(
  path: string,
  options: {
    method?: string;
    token?: string;
    body?: unknown;
    idempotencyKey?: string;
  } = {},
): Promise<T> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 10_000);
  let response: Response;
  try {
    response = await fetch(`${API_URL}/api/v1${path}`, {
      method: options.method ?? 'GET',
      headers: {
        Accept: 'application/json',
        ...(options.body ? { 'Content-Type': 'application/json' } : {}),
        ...(options.token ? { Authorization: `Bearer ${options.token}` } : {}),
        ...(options.idempotencyKey ? { 'Idempotency-Key': options.idempotencyKey } : {}),
      },
      body: options.body ? JSON.stringify(options.body) : undefined,
      signal: controller.signal,
    });
  } catch {
    throw new ApiError('offline', 'Tidak dapat terhubung ke API. Periksa koneksi Anda.');
  } finally {
    clearTimeout(timer);
  }
  if (response.status === 204) return undefined as T;
  const json = await response.json().catch(() => null);
  if (!response.ok) {
    throw new ApiError(json?.code ?? 'server_error', json?.message ?? 'Server sedang bermasalah.');
  }
  return json as T;
}
