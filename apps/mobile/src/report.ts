/**
 * Kirim error ke Sentry tanpa SDK: hanya jenis, pesan yang disamarkan, dan jejak kode.
 * Tidak ada isian, token, atau data pengguna. Mati bila DSN kosong.
 */
const DSN = process.env.EXPO_PUBLIC_SENTRY_DSN;

const scrub = (text: string) =>
  text
    .replace(/[\w.%+-]+@[\w.-]+\.[A-Za-z]{2,}/g, '[disamarkan]')
    .replace(/Bearer\s+\S+/gi, 'Bearer [disamarkan]')
    .replace(/\+?\d[\d -]{7,}\d/g, '[disamarkan]')
    .replace(/\?[^\s:)]*/g, '');

export function report(error: unknown) {
  // URL React Native tidak lengkap, jadi DSN diurai sendiri: https://kunci@host/proyek
  const dsn = DSN?.match(/^(https?):\/\/([^@]+)@([^/]+)\/(.+)$/);
  if (!dsn || !(error instanceof Error)) return;
  const [, protocol, key, host, project] = dsn;
  const id = Array.from({ length: 32 }, () => Math.floor(Math.random() * 16).toString(16)).join('');
  const event = {
    event_id: id,
    timestamp: new Date().toISOString(),
    platform: 'javascript',
    level: 'error',
    environment: __DEV__ ? 'development' : 'production',
    tags: { app: 'mobile' },
    exception: { values: [{ type: error.name, value: scrub(error.message) }] },
    extra: { stack: scrub(error.stack ?? '').slice(0, 4000) },
  };
  fetch(`${protocol}://${host}/api/${project}/envelope/?sentry_version=7&sentry_key=${key}`, {
    method: 'POST',
    body: [{ event_id: id }, { type: 'event' }, event].map((line) => JSON.stringify(line)).join('\n'),
  }).catch(() => {});
}

type Handler = (error: unknown, fatal?: boolean) => void;

export function installErrorReporting() {
  const utils = (globalThis as { ErrorUtils?: { getGlobalHandler: () => Handler; setGlobalHandler: (handler: Handler) => void } }).ErrorUtils;
  if (!utils) return;
  const previous = utils.getGlobalHandler();
  utils.setGlobalHandler((error, fatal) => {
    report(error);
    previous(error, fatal);
  });
}
