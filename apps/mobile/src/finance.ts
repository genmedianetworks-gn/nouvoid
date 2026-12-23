import { ApiError } from './api';
import { API_URL } from './health';

export type Invoice = {
  id: number;
  number: string;
  purpose: string;
  status: string;
  amount: number;
  outstanding: number;
  due_at: string;
  organization: { name: string };
  payer_name: string;
  has_pending_payment: boolean;
  can_pay: boolean;
};

export type InvoiceDetail = Invoice & {
  account: { bank_name: string; account_number: string; account_holder: string };
  payments: {
    id: number;
    amount: number;
    excess_amount: number;
    status: string;
    rejection_reason: string | null;
  }[];
};

export type Proof = { uri: string; name: string; type: string };

export const rupiah = (value: number) => `Rp${value.toLocaleString('id-ID')}`;

/**
 * Memakai XMLHttpRequest karena fetch bawaan Expo tidak menerima berkas berbentuk { uri }.
 */
export function uploadProof(
  token: string,
  /** Nomor tagihan, atau path lain yang menerima bukti bayar. */
  target: number | string,
  fields: { amount: string; transferred_on: string },
  proof: Proof,
): Promise<void> {
  const form = new FormData();
  form.append('amount', fields.amount);
  form.append('transferred_on', fields.transferred_on);
  form.append('proof', proof as unknown as Blob);

  return new Promise((resolve, reject) => {
    const request = new XMLHttpRequest();
    const path = typeof target === 'number' ? `/invoices/${target}/payments` : target;
    request.open('POST', `${API_URL}/api/v1${path}`);
    request.setRequestHeader('Accept', 'application/json');
    request.setRequestHeader('Authorization', `Bearer ${token}`);
    request.timeout = 60_000;
    request.onload = () => {
      if (request.status >= 200 && request.status < 300) return resolve();
      let body: { code?: string; message?: string } = {};
      try {
        body = JSON.parse(request.responseText);
      } catch {
        // Jawaban bukan JSON; pakai pesan umum di bawah.
      }
      reject(new ApiError(body.code ?? 'server_error', body.message ?? 'Server sedang bermasalah.'));
    };
    request.onerror = request.ontimeout = () =>
      reject(new ApiError('offline', 'Unggahan gagal. Periksa koneksi Anda.'));
    request.send(form);
  });
}
