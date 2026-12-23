// Bentuk jawaban API merchandise dan laporan. Harga, stok, status, dan tombol dihitung server.
export type Variant = {
  id: number;
  sku: string;
  size: string | null;
  sleeve: string | null;
  color: string | null;
  price: number;
  available: number | null;
};

export type Product = {
  id: number;
  name: string;
  description: string | null;
  organization: { id: number; name: string };
  mode: 'stok' | 'preorder';
  preorder_closes_at: string | null;
  base_price: number;
  can_order: boolean;
  photos: { id: number; url: string }[];
  variants: Variant[];
  shipping_rates?: { id: number; name: string; fee: number; is_pickup: boolean }[];
};

export type Order = {
  id: number;
  number: string;
  status: string;
  seller: { name: string };
  total: number;
  shipping_name: string;
  hold_expires_at: string;
  cancel_reason: string | null;
  items: { product_name: string; sku: string; size: string | null; sleeve: string | null; color: string | null; quantity: number }[];
  shipments: { id: number; courier: string; tracking_number: string | null; status: string; shipped_on: string | null }[];
  refunds: { id: number; amount: number; status: string }[];
  invoice: {
    id: number;
    account?: { bank_name: string; account_number: string; account_holder: string };
    payments?: { id: number; status: string; rejection_reason: string | null }[];
  };
  actions: { pay: boolean; cancel: boolean; late_payment: boolean; complete: boolean };
};

export const ORDER_STATUS: Record<string, string> = {
  menunggu_bayar: 'Menunggu bayar',
  dibayar: 'Dibayar',
  diproses: 'Diproses',
  dikirim: 'Dikirim',
  selesai: 'Selesai',
  batal: 'Batal',
};

export const variantName = (v: { sku: string; size: string | null; sleeve: string | null; color: string | null }) =>
  [v.size, v.sleeve && `lengan ${v.sleeve}`, v.color].filter(Boolean).join(', ') || v.sku;

export type ReportHead = {
  id: number;
  kind: 'keuangan' | 'kegiatan' | 'kepengurusan';
  version: number;
  organization: { name: string };
  period_start: string;
  period_end: string;
};

export type Report = ReportHead & {
  narrative: string | null;
  revision_reason: string | null;
  content: {
    summary?: { income: number; expense: number; balance: number };
    income_lines?: { label: string; amount: number }[];
    expenses?: { date: string; category: string; amount: number; has_receipt: boolean }[];
    events?: { title: string; date: string; attended: number }[];
    board?: { position: string; name: string }[];
  };
};

export const REPORT_KINDS = { keuangan: 'Keuangan', kegiatan: 'Kegiatan', kepengurusan: 'Kepengurusan' };
