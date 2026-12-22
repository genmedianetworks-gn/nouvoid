export type Health = {
  status: "ok" | "fail";
  checks: { database: "ok" | "fail"; redis: "ok" | "fail" };
};

const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";

export async function fetchHealth(): Promise<Health> {
  const response = await fetch(`${API_URL}/api/v1/health`, {
    headers: { Accept: "application/json" },
    cache: "no-store",
    signal: AbortSignal.timeout(10_000),
  });
  // 503 tetap membawa rincian cek; status lain dianggap gagal terhubung.
  if (!response.ok && response.status !== 503) {
    throw new Error(`HTTP ${response.status}`);
  }
  return (await response.json()) as Health;
}
