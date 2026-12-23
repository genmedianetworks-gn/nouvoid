// Bentuk jawaban API merchandise dan laporan organisasi. Harga, stok, status, dan tombol dihitung server.
import type { InvoiceDetail } from "./finance";

export type Variant = {
  id: number;
  sku: string;
  size: string | null;
  sleeve: "pendek" | "panjang" | null;
  color: string | null;
  price: number;
  available: number | null;
  stock?: number;
  reserved?: number;
  is_active?: boolean;
};

export type ShippingRate = { id: number; name: string; fee: number; is_pickup: boolean; is_active: boolean };

export type Product = {
  id: number;
  name: string;
  description: string | null;
  organization: { id: number; name: string; type: string };
  mode: "stok" | "preorder";
  preorder_closes_at: string | null;
  preorder_open: boolean;
  visibility: string;
  status: string;
  base_price: number;
  can_order: boolean;
  photos: { id: number; url: string }[];
  variants: Variant[];
  shipping_rates?: ShippingRate[];
};

export type Shipment = {
  id: number;
  courier: string;
  tracking_number: string | null;
  status: "disiapkan" | "dikirim" | "diterima";
  shipped_on: string | null;
  received_on: string | null;
};

export type Refund = {
  id: number;
  order_number: string;
  amount: number;
  cause: "terlambat" | "dibatalkan_penjual";
  status: "menunggu" | "dikembalikan";
  refunded_on: string | null;
};

export type Order = {
  id: number;
  number: string;
  status: string;
  seller: { id: number; name: string };
  subtotal: number;
  shipping_fee: number;
  shipping_name: string;
  is_pickup: boolean;
  total: number;
  recipient: { name: string; phone: string; address: string | null };
  hold_expires_at: string;
  cancel_reason: string | null;
  items: { product_name: string; sku: string; size: string | null; sleeve: string | null; color: string | null; quantity: number; unit_price: number; line_total: number }[];
  shipments: Shipment[];
  refunds: Refund[];
  // Rekening dan riwayat bayar hanya terisi untuk pembeli dan pemeriksa.
  invoice: Partial<InvoiceDetail> & { id: number; number: string; status: string };
  actions: Record<"pay" | "cancel" | "late_payment" | "confirm_late" | "process" | "add_shipment" | "complete" | "cancel_by_seller", boolean>;
};

export const ORDER_STATUS: Record<string, string> = {
  menunggu_bayar: "Menunggu bayar",
  dibayar: "Dibayar",
  diproses: "Diproses",
  dikirim: "Dikirim",
  selesai: "Selesai",
  batal: "Batal",
};

export const SHIPMENT_STATUS: Record<Shipment["status"], string> = {
  disiapkan: "Disiapkan",
  dikirim: "Dikirim",
  diterima: "Diterima",
};

export const variantName = (v: { sku: string; size: string | null; sleeve: string | null; color: string | null }) =>
  [v.size, v.sleeve && `lengan ${v.sleeve}`, v.color].filter(Boolean).join(", ") || v.sku;

export const REPORT_KINDS: Record<string, string> = {
  keuangan: "Keuangan",
  kegiatan: "Kegiatan",
  kepengurusan: "Kepengurusan",
};

export type ReportHead = {
  id: number;
  kind: "keuangan" | "kegiatan" | "kepengurusan";
  version: number;
  status: "draf" | "terbit";
  organization: { id: number; name: string };
  period_start: string;
  period_end: string;
  revision_reason: string | null;
  published_at: string | null;
  summary: { income: number; expense: number; balance: number } | null;
};

export type Report = ReportHead & {
  narrative: string | null;
  changed_since_publish: boolean;
  can_edit: boolean;
  can_revise: boolean;
  content: {
    summary?: { income: number; expense: number; balance: number };
    opening_balance?: number;
    income_lines?: { label: string; amount: number }[];
    expenses?: { date: string; category: string; amount: number; recipient: string; has_receipt: boolean; reversal: boolean }[];
    merchandise?: { income: number; expense: number; profit: number } | null;
    events?: { title: string; date: string; status: string; attended: number }[];
    board?: { position: string; unit: string | null; name: string }[];
  };
};
