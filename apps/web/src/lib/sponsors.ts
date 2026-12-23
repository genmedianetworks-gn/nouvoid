// Bentuk jawaban API sponsor dan tiket. Aturan dan tombol yang boleh ditekan dihitung server.
import type { EventSummary } from "./events";
import type { BundleItem, GoodsLine } from "./packages";

export type Tier = { id: number; name: string; min_amount: number; benefits: string[]; quota: number; remaining: number };

export type Deliverable = {
  id: number;
  description: string;
  status: string;
  note: string | null;
  has_proof: boolean;
  can_decide: boolean;
};

export type Sponsorship = {
  id: number;
  event: EventSummary;
  tier: { id: number; name: string; min_amount: number };
  sponsor_name: string;
  sponsor_email: string | null;
  has_account: boolean;
  kind: "dana" | "barang_jasa";
  committed_amount: number;
  received_amount: number;
  status: string;
  cancel_reason: string | null;
  report_notified_at: string | null;
  invoice: { id: number; number: string; status: string; amount: number; paid_amount: number } | null;
  receipts: { id: number; value: number; description: string; received_on: string }[];
  deliverables: Deliverable[];
  agreements: { id: number; uploaded_at: string }[];
  can_agree: boolean;
  can_cancel: boolean;
  can_invoice: boolean;
  can_receive: boolean;
  can_upload_agreement: boolean;
  can_link: boolean;
  can_notify: boolean;
  public_proof_payments: { id: number; amount: number }[];
  fund_usage?: { income: number; expense: number; surplus_transferred: number; report_published: boolean };
};

export type PaidRequest = {
  id: number;
  event: EventSummary;
  reason: string;
  ticket_plan: string;
  status: string;
  decision_note: string | null;
  can_decide: boolean;
  can_withdraw: boolean;
};

export type TicketType = {
  id: number;
  name: string;
  price: number;
  quota: number;
  remaining: number;
  payment_hours: number;
  sales_start_at: string;
  sales_end_at: string;
  status: "tutup" | "dibuka";
  on_sale: boolean;
  sold?: number;
  items: BundleItem[];
  package_open?: boolean;
  package_policy?: string;
};

export type SoldTicket = {
  id: number;
  attendee_name: string;
  type: string;
  price: number;
  status: string;
  invoice_number: string;
  payment_pending: boolean;
  goods: GoodsLine[];
  goods_status: string | null;
  handover_method: "ambil" | "kirim" | null;
  courier: string | null;
  tracking_number: string | null;
  can_hand_over: boolean;
  recipient: { name: string; phone: string; address: string } | null;
};

export type EventRefund = {
  id: number;
  kind: "tiket" | "sponsor";
  name: string;
  amount: number;
  cause: string;
  status: string;
  can_record: boolean;
  can_reduce: boolean;
};

export const SPONSORSHIP_STATUS: Record<string, string> = {
  penawaran: "Penawaran",
  disepakati: "Disepakati",
  ditagih: "Ditagih",
  diterima_sebagian: "Diterima sebagian",
  lunas: "Lunas",
  batal: "Batal",
};

export const DELIVERABLE_STATUS: Record<string, string> = {
  belum: "Belum",
  dipenuhi: "Dipenuhi",
  tidak_dipenuhi: "Tidak dipenuhi",
};
