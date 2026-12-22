export type Organization = {
  id: number;
  type: "nasional" | "regional" | "chapter";
  name: string;
  status: string;
  region?: string | null;
  parent?: { id: number; type: string; name: string } | null;
};

export type Me = {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  email_verified: boolean;
  providers: string[];
  member: {
    member_number: string | null;
    type: "anggota_chapter" | "privater";
    status: string;
    organization: Organization | null;
  } | null;
};

export type Profile = {
  full_name: string;
  member_number: string | null;
  city: string | null;
  joined_at: string | null;
  type: "anggota_chapter" | "privater";
  status: string;
  membership: { joined_at: string; organization: Organization } | null;
};

export type Motorcycle = {
  id: number;
  variant: string;
  year: number;
  color: string | null;
  modification: string | null;
};

export type Page<T> = {
  data: T[];
  meta: { current_page: number; per_page: number; total: number; last_page: number };
};

export class ApiError extends Error {
  constructor(
    public code: string,
    message: string,
  ) {
    super(message);
  }
}

const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";

export async function api<T>(
  path: string,
  options: { method?: string; token?: string | null; body?: unknown; idempotencyKey?: string } = {},
): Promise<T> {
  // FormData (unggah berkas) dikirim apa adanya; browser yang mengisi Content-Type-nya.
  const isForm = options.body instanceof FormData;
  let response: Response;
  try {
    response = await fetch(`${API_URL}/api/v1${path}`, {
      method: options.method ?? "GET",
      headers: {
        Accept: "application/json",
        ...(options.body && !isForm ? { "Content-Type": "application/json" } : {}),
        ...(options.token ? { Authorization: `Bearer ${options.token}` } : {}),
        ...(options.idempotencyKey ? { "Idempotency-Key": options.idempotencyKey } : {}),
      },
      body: isForm ? (options.body as FormData) : options.body ? JSON.stringify(options.body) : undefined,
      cache: "no-store",
      signal: AbortSignal.timeout(isForm ? 60_000 : 10_000),
    });
  } catch {
    throw new ApiError("offline", "Tidak dapat terhubung ke API. Periksa koneksi Anda.");
  }
  if (response.status === 204) return undefined as T;
  const json = await response.json().catch(() => null);
  if (!response.ok) {
    throw new ApiError(json?.code ?? "server_error", json?.message ?? "Server sedang bermasalah.");
  }
  return json as T;
}
