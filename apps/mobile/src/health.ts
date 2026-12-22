import { Platform } from 'react-native';

export type Health = {
  status: 'ok' | 'fail';
  checks: { database: 'ok' | 'fail'; redis: 'ok' | 'fail' };
};

// Emulator Android menjangkau PC lewat 10.0.2.2. Perangkat fisik wajib memakai IP LAN PC di .env.local.
export const API_URL =
  process.env.EXPO_PUBLIC_API_URL ??
  (Platform.OS === 'android' ? 'http://10.0.2.2:8000' : 'http://localhost:8000');

export async function fetchHealth(): Promise<Health> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 10_000);
  try {
    const response = await fetch(`${API_URL}/api/v1/health`, {
      headers: { Accept: 'application/json' },
      signal: controller.signal,
    });
    // 503 tetap membawa rincian cek; status lain dianggap gagal terhubung.
    if (!response.ok && response.status !== 503) {
      throw new Error(`HTTP ${response.status}`);
    }
    return (await response.json()) as Health;
  } finally {
    clearTimeout(timer);
  }
}
