import { ImageManipulator, SaveFormat } from 'expo-image-manipulator';
import * as ImagePicker from 'expo-image-picker';

import { api, ApiError } from './api';
import { API_URL } from './health';

export type Author = { member_id: number; name: string };
export type Category = { id: number; name: string; visibility: string; can_post: boolean };
export type ThreadSummary = { cover: string | null; id: number; title: string; status: string; author: Author; replies_count: number };
export type Post = {
  id: number;
  depth: number;
  blocked: boolean;
  body: string | null;
  author: Author | null;
  can: { reply: boolean; report: boolean };
};
export type Thread = {
  id: number;
  title: string;
  body: string;
  status: string;
  author: Author;
  media: { id: number; alt_text: string | null; variants: { thumb: { url: string } } }[];
  posts: Post[];
  can: { reply: boolean; report: boolean };
};
export type Listing = {
  id: number;
  title: string;
  price: number;
  location: string;
  status: string;
  closed_reason: string | null;
  hidden_reason: string | null;
  can: { sold: boolean; close: boolean; renew: boolean };
};
export type Rules = { version: string; rules: string[]; accepted: boolean };

export const REPORT_REASONS = ['spam', 'kasar', 'penipuan', 'kw_diklaim_original', 'tidak_pantas', 'lainnya'];

export type Photo = { uri: string; name: string; type: string };

/** Pilih satu foto, lalu perkecil dan kompres di perangkat. Server tetap mengolah ulang. */
export async function pickPhoto(): Promise<Photo | null> {
  const result = await ImagePicker.launchImageLibraryAsync({ mediaTypes: ['images'] });
  if (result.canceled) return null;
  const { uri, width, height } = result.assets[0];
  const context = ImageManipulator.manipulate(uri);
  if (Math.max(width, height) > 1600) context.resize(width >= height ? { width: 1600 } : { height: 1600 });
  const image = await context.renderAsync();
  const saved = await image.saveAsync({ compress: 0.8, format: SaveFormat.JPEG });
  return { uri: saved.uri, name: 'foto.jpg', type: 'image/jpeg' };
}

/** XMLHttpRequest, sama seperti unggah bukti: fetch Expo tidak menerima berkas { uri }. */
export function uploadPhoto(token: string, photo: Photo, path = '/media', fields: Record<string, string> = {}): Promise<number> {
  const form = new FormData();
  Object.entries(fields).forEach(([name, value]) => form.append(name, value));
  form.append('image', photo as unknown as Blob);

  return new Promise((resolve, reject) => {
    const request = new XMLHttpRequest();
    request.open('POST', `${API_URL}/api/v1${path}`);
    request.setRequestHeader('Accept', 'application/json');
    request.setRequestHeader('Authorization', `Bearer ${token}`);
    request.timeout = 60_000;
    request.onload = () => {
      let body: { data?: { id: number }; code?: string; message?: string } = {};
      try {
        body = JSON.parse(request.responseText);
      } catch {
        // Jawaban bukan JSON; pakai pesan umum di bawah.
      }
      if (request.status >= 200 && request.status < 300 && body.data) return resolve(body.data.id);
      reject(new ApiError(body.code ?? 'server_error', body.message ?? 'Server sedang bermasalah.'));
    };
    request.onerror = request.ontimeout = () =>
      reject(new ApiError('offline', 'Unggahan gagal. Periksa koneksi Anda.'));
    request.send(form);
  });
}

export const report = (token: string, type: string, id: number, reason: string) =>
  api('/reports', { method: 'POST', token, body: { target_type: type, target_id: id, reason } });

export const block = (token: string, member: number) =>
  api(`/me/blocks/${member}`, { method: 'PUT', token });
