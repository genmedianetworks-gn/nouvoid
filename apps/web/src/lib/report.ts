/**
 * Kirim error ke Sentry tanpa SDK: hanya jenis, pesan yang disamarkan, dan jejak kode.
 * Tidak ada URL lengkap, isian formulir, token, atau data pengguna. Mati bila DSN kosong.
 */
const DSN = process.env.NEXT_PUBLIC_SENTRY_DSN;

const scrub = (text: string) =>
  text
    .replace(/[\w.%+-]+@[\w.-]+\.[A-Za-z]{2,}/g, "[disamarkan]")
    .replace(/Bearer\s+\S+/gi, "Bearer [disamarkan]")
    .replace(/\+?\d[\d -]{7,}\d/g, "[disamarkan]")
    .replace(/\?[^\s:)]*/g, "");

export function report(error: unknown) {
  if (!DSN || !(error instanceof Error)) return;
  try {
    const dsn = new URL(DSN);
    const id = crypto.randomUUID().replaceAll("-", "");
    const event = {
      event_id: id,
      timestamp: new Date().toISOString(),
      platform: "javascript",
      level: "error",
      environment: process.env.NODE_ENV,
      tags: { app: "web" },
      exception: { values: [{ type: error.name, value: scrub(error.message) }] },
      extra: { stack: scrub(error.stack ?? "").slice(0, 4000) },
    };
    void fetch(`${dsn.protocol}//${dsn.host}/api${dsn.pathname}/envelope/?sentry_version=7&sentry_key=${dsn.username}`, {
      method: "POST",
      body: [{ event_id: id }, { type: "event" }, event].map((line) => JSON.stringify(line)).join("\n"),
      keepalive: true,
    }).catch(() => {});
  } catch {
    // Pelaporan error tidak boleh menimbulkan error baru.
  }
}
