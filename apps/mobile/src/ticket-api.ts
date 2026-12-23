// Bentuk jawaban API tiket. Harga, kuota, batas bayar, dan tombol dihitung server.
import type { EventSummary } from './event-api';

export type TicketType = {
  id: number;
  name: string;
  price: number;
  remaining: number;
  payment_hours: number;
  on_sale: boolean;
  // Terisi hanya untuk jenis tiket paket.
  items: BundleItem[];
  package_open?: boolean;
  package_deadline_at?: string;
  handover?: 'ambil' | 'kirim' | 'keduanya';
  shipping_fee?: number;
  package_policy?: string;
};

export type BundleItem = {
  id: number;
  product_name: string;
  quantity: number;
  variants: { id: number; size: string | null; sleeve: string | null; color: string | null; price: number; remaining: number | null }[];
};

export type GoodsLine = {
  bundle_item_id: number;
  variant_id: number;
  product_name: string;
  size: string | null;
  sleeve: string | null;
  color: string | null;
  quantity: number;
  options?: { id: number; size: string | null; sleeve: string | null }[];
};

export const GOODS_STATUS: Record<string, string> = { menunggu: 'Belum diserahkan', diambil: 'Sudah diambil', dikirim: 'Sudah dikirim' };

export const variantLabel = (v: { size: string | null; sleeve: string | null }) =>
  [v.size ?? 'Satu ukuran', v.sleeve && `lengan ${v.sleeve}`].filter(Boolean).join(' ');

export const goodsText = (line: GoodsLine) => `${line.product_name} ${variantLabel(line)} × ${line.quantity}`;

export type TicketTypes = { data: TicketType[]; approved: boolean; refund_policy: string };

export type Ticket = {
  id: number;
  event: EventSummary;
  type: string;
  attendee_name: string;
  price: number;
  ticket_amount: number;
  goods_amount: number;
  shipping_fee: number;
  goods: GoodsLine[];
  goods_status: string | null;
  handover_method: 'ambil' | 'kirim' | null;
  courier: string | null;
  tracking_number: string | null;
  recipient: { name: string; address: string } | null;
  can_change_size: boolean;
  package_deadline_at: string | null;
  status: string;
  pay_before: string;
  qr: string | null;
  invoice: { id: number; number: string; payment_pending: boolean; rejection_reason: string | null };
  refund_policy: string;
  can_cancel: boolean;
  can_pay: boolean;
  can_send_late_payment: boolean;
};

export const TICKET_STATUS: Record<string, string> = {
  menunggu_bayar: 'Menunggu bayar',
  lunas: 'Lunas',
  hadir: 'Hadir',
  batal: 'Batal',
  dikembalikan: 'Uang dikembalikan',
};
