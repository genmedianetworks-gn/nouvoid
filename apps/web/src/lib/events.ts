// Bentuk jawaban API event. Semua aturan dan tombol yang boleh ditekan dihitung server.
import type { Expense, LedgerEntry } from "./cashbook";
import type { GoodsLine } from "./packages";

export type EventSummary = {
  id: number;
  organization: { id: number; name: string; type: string };
  type: string;
  title: string;
  location: string;
  starts_at: string;
  ends_at: string;
  status: string;
  mode: "gratis" | "berbayar";
  quota: number | null;
  seats_taken: number;
  seats_left: number | null;
};

export type EventDetail = EventSummary & {
  description: string | null;
  cancel_reason: string | null;
  registration_open: boolean;
  my_role?: string | null;
  my_registration_id?: number | null;
  can_register?: boolean;
  can_edit?: boolean;
  can_open?: boolean;
  can_start?: boolean;
  can_finish?: boolean;
  can_cancel?: boolean;
  can_manage_committee?: boolean;
  can_appoint_lead?: boolean;
  can_budget?: boolean;
  can_attend?: boolean;
  can_view_cash?: boolean;
  can_create_cash?: boolean;
  can_submit_expense?: boolean;
  can_record_income?: boolean;
  can_compose_report?: boolean;
  can_change_mode?: boolean;
  mode_needs_approval?: boolean;
  can_record_refund?: boolean;
  can_transfer_surplus?: boolean;
};

export type MyRegistration = {
  id: number;
  status: string;
  checked_in_at: string | null;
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
  checked_in_at: string | null;
  checkin_method: string | null;
  already_checked_in?: boolean;
  goods_status: string | null;
  handover_method: "ambil" | "kirim" | null;
  goods: GoodsLine[];
};

export type CommitteeRow = { id: number; role: string; section_name: string | null; name: string; member_number: string };

export type BudgetRow = {
  id: number | null;
  category: string;
  note: string | null;
  planned: number;
  actual: number;
  outside_plan: boolean;
};

export type EventCash = {
  account: { id: number; name: string };
  balance: number;
  entries: LedgerEntry[];
} | null;

export type EventExpense = Expense & { receipts: number[] };

export type Income = {
  id: number;
  category: string;
  amount: number;
  received_on: string;
  donor_name: string | null;
  description: string;
  bank_reference: string | null;
  receipts: number[];
};

export type ReportHead = {
  id: number;
  event_id: number;
  version: number;
  status: string;
  published_at: string | null;
  revision_reason: string | null;
  superseded: boolean;
};

type Money = { category: string; amount: number; net_amount: number; date: string; has_receipt: boolean; description?: string };

export type Report = ReportHead & {
  full: boolean;
  changed_since_publish: boolean;
  can_publish: boolean;
  content: {
    event: { title: string; status: string; organization: { name: string } };
    summary: { income: number; subsidy: number; expense: number; balance: number };
    budget: BudgetRow[];
    incomes: (Money & { donor_name: string | null })[];
    expenses: (Money & { recipient_name: string })[];
    attendance: { registered: number; attended: number };
    attendees?: string[];
    sponsors?: {
      total: number;
      rows: {
        name: string;
        tier: string;
        amount: number;
        returned: number;
        payments: { date: string; amount: number; proof_id: number | null }[];
      }[];
    };
    sponsor_goods?: { total: number; rows: { name: string; tier: string; value: number; date: string | null }[] };
    tickets?: {
      sold: number;
      value: number;
      refunded_value: number;
      net: number;
      rows: { name: string; price: number; sold: number; value: number; refunded_count: number; refunded_value: number }[];
    };
    bundles?: {
      sold: number;
      goods_value: number;
      shipping_value: number;
      rows: { product_name: string; size: string | null; sleeve: string | null; color: string | null; quantity: number; value: number }[];
    };
    prizes?: {
      name: string;
      quantity: number;
      source: string;
      source_name: string | null;
      estimated_value: number | null;
      status: string;
      winners: { name: string }[];
    }[];
    surplus_transfers?: { date: string; amount: number; held_amount: number }[];
  };
};

export const TYPE_LABELS: Record<string, string> = {
  kopdar: "Kopdar",
  touring: "Touring",
  bakti_sosial: "Bakti sosial",
  event_nasional: "Event nasional",
  lainnya: "Lainnya",
};

export const EVENT_STATUS: Record<string, string> = {
  draf: "Draf",
  dibuka: "Dibuka",
  berjalan: "Berjalan",
  selesai: "Selesai",
  dibatalkan: "Dibatalkan",
  dilaporkan: "Selesai dan dilaporkan",
};

export const ATTEND_STATUS: Record<string, string> = {
  terdaftar: "Terdaftar",
  hadir: "Hadir",
  batal: "Batal",
  menunggu_bayar: "Menunggu bayar",
  lunas: "Lunas",
  dikembalikan: "Dikembalikan",
};

export const ROLE_LABELS: Record<string, string> = { ketua_panitia: "Ketua panitia", bendahara: "Bendahara", seksi: "Seksi" };

/** Waktu dari server sudah WIB. */
export const wib = (value: string) => `${value.slice(0, 10)} ${value.slice(11, 16)} WIB`;

const PARTS = new Intl.DateTimeFormat("id-ID", {
  timeZone: "Asia/Jakarta",
  weekday: "long",
  day: "numeric",
  month: "long",
  hour: "2-digit",
  minute: "2-digit",
  hourCycle: "h23",
});

/** Potongan waktu WIB untuk tampilan jadwal: hari, tanggal, bulan, dan jam terpisah. */
export function wibParts(iso: string) {
  const get = Object.fromEntries(PARTS.formatToParts(new Date(iso)).map((part) => [part.type, part.value]));
  return { weekday: get.weekday, day: get.day, month: get.month, time: `${get.hour}.${get.minute}` };
}
