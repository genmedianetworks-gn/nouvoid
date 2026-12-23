import { cookies } from "next/headers";
import type { NextRequest } from "next/server";

/**
 * Perantara ke API Laravel. Token akun hanya disimpan di cookie HttpOnly di sini; JavaScript
 * halaman tidak pernah melihatnya. Tidak ada aturan bisnis: permintaan diteruskan apa adanya.
 */
const API_URL = process.env.API_INTERNAL_URL ?? process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000";
const COOKIE = "nouvoid_sesi";
const COOKIE_PATH = "/api/proxy";
// Jawaban rute ini membawa token baru: diganti penanda sebelum sampai ke browser.
const ISSUES_TOKEN = new Set(["auth/login", "auth/verify-email", "auth/reset-password"]);
const ENDS_SESSION = new Set(["auth/logout", "auth/logout-all"]);
const FORWARD = ["accept", "content-type", "idempotency-key", "user-agent", "x-forwarded-for"];

type Context = { params: Promise<{ path: string[] }> };

async function forward(request: NextRequest, { params }: Context) {
  const { path } = await params;
  // Hanya dari halaman web ini sendiri; subdomain lain pun ditolak.
  const site = request.headers.get("sec-fetch-site");
  if (site && site !== "same-origin") return fail(403, "forbidden", "Permintaan dari situs lain ditolak.");
  if (path.some((part) => part === "." || part === "..")) return fail(404, "not_found", "Tidak ditemukan.");

  const jar = await cookies();
  const route = path.join("/");
  if (route === "session" && request.method === "DELETE") {
    jar.delete({ name: COOKIE, path: COOKIE_PATH });
    return new Response(null, { status: 204 });
  }

  const headers = new Headers();
  for (const name of FORWARD) {
    const value = request.headers.get(name);
    if (value) headers.set(name, value);
  }
  const token = jar.get(COOKIE)?.value;
  // Penanda dari halaman: rute publik tetap dipanggil tanpa identitas.
  if (token && request.headers.has("x-sesi")) headers.set("authorization", `Bearer ${token}`);

  let response: Response;
  try {
    response = await fetch(`${API_URL}/api/v1/${path.map(encodeURIComponent).join("/")}${request.nextUrl.search}`, {
      method: request.method,
      headers,
      body: request.method === "GET" ? undefined : await request.arrayBuffer(),
      cache: "no-store",
      redirect: "manual",
      signal: AbortSignal.timeout(60_000),
    });
  } catch {
    return fail(502, "offline", "Tidak dapat terhubung ke API.");
  }

  if (response.ok && ISSUES_TOKEN.has(route)) {
    const json = await response.json();
    if (typeof json?.data?.token === "string") {
      jar.set(COOKIE, json.data.token, {
        httpOnly: true,
        secure: process.env.NODE_ENV === "production",
        sameSite: "strict",
        path: COOKIE_PATH,
      });
      json.data.token = "sesi";
    }
    return Response.json(json, { status: response.status, headers: { "Cache-Control": "no-store" } });
  }
  if (headers.has("authorization") && (response.status === 401 || (response.ok && ENDS_SESSION.has(route)))) {
    jar.delete({ name: COOKIE, path: COOKIE_PATH });
  }

  const out = new Headers({ "Cache-Control": "no-store" });
  for (const name of ["content-type", "content-disposition", "retry-after", "x-request-id"]) {
    const value = response.headers.get(name);
    if (value) out.set(name, value);
  }
  return new Response(response.status === 204 ? null : response.body, { status: response.status, headers: out });
}

function fail(status: number, code: string, message: string) {
  return Response.json({ code, message }, { status });
}

export { forward as GET, forward as POST, forward as PUT, forward as PATCH, forward as DELETE };
