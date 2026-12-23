import type { GoodsLine } from './ticket-api';
import * as SecureStore from 'expo-secure-store';

import { ApiError } from './api';
import { API_URL } from './health';

// Bentuk jawaban API event. Semua aturan dan tombol yang boleh ditekan dihitung server.
export type EventSummary = {
  id: number;
  organization: { id: number; name: string };
  title: string;
  location: string;
  starts_at: string;
  status: string;
  mode: 'gratis' | 'berbayar';
  quota: number | null;
  seats_taken: number;
};

export type EventDetail = EventSummary & {
  description: string | null;
  registration_open: boolean;
  my_registration_id?: number | null;
  can_register?: boolean;
  can_attend?: boolean;
};

export type MyRegistration = {
  id: number;
  status: string;
  qr: string | null;
  can_cancel: boolean;
  event: EventSummary;
  token?: string;
};

export type Attendee = {
  id: number;
  name: string | null;
  is_member: boolean;
  phone_last4: string | null;
  status: string;
  already_checked_in?: boolean;
  goods_status: string | null;
  goods: GoodsLine[];
};

export const EVENT_STATUS: Record<string, string> = {
  draf: 'Draf',
  dibuka: 'Dibuka',
  berjalan: 'Berjalan',
  selesai: 'Selesai',
  dibatalkan: 'Dibatalkan',
  dilaporkan: 'Selesai dan dilaporkan',
};

export const ATTEND_STATUS: Record<string, string> = { terdaftar: 'Terdaftar', hadir: 'Hadir', batal: 'Batal' };

export const wib = (value: string) => `${value.slice(0, 10)} ${value.slice(11, 16)} WIB`;

type Saved = { id: number; token: string };
const KEY = 'nouvoid.hadir';

/** Tanda bukti tamu (tanpa akun) disimpan aman di perangkat, satu per event. */
export const guestStore = {
  async all(): Promise<Record<string, Saved>> {
    const raw = await SecureStore.getItemAsync(KEY);
    return raw ? JSON.parse(raw) : {};
  },
  async set(eventId: number, saved: Saved | null) {
    const all = await guestStore.all();
    if (saved) all[eventId] = saved;
    else delete all[eventId];
    await SecureStore.setItemAsync(KEY, JSON.stringify(all));
  },
};

/** Lihat atau batalkan daftar hadir tamu dengan token miliknya. */
export async function guestCall(saved: Saved, method: 'GET' | 'DELETE'): Promise<MyRegistration> {
  let response: Response;
  try {
    response = await fetch(`${API_URL}/api/v1/public/event-registrations/${saved.id}`, {
      method,
      headers: { Accept: 'application/json', 'X-Registration-Token': saved.token },
    });
  } catch {
    throw new ApiError('offline', 'Tidak dapat terhubung ke API. Periksa koneksi Anda.');
  }
  const json = await response.json().catch(() => null);
  if (!response.ok) {
    throw new ApiError(json?.code ?? 'server_error', json?.message ?? 'Server sedang bermasalah.');
  }
  return json.data;
}
