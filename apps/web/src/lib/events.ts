// Bentuk jawaban API event. Semua aturan dan tombol yang boleh ditekan dihitung server.
import type { Expense, LedgerEntry } from "./cashbook";

export type EventSummary = {
  id: number;
  organization: { id: number; name: string; type: string };
  type: string;
  title: string;
  location: string;
  starts_at: string;
  ends_at: string;
  status: string;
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

export const ATTEND_STATUS: Record<string, string> = { terdaftar: "Terdaftar", hadir: "Hadir", batal: "Batal" };

export const ROLE_LABELS: Record<string, string> = { ketua_panitia: "Ketua panitia", bendahara: "Bendahara", seksi: "Seksi" };

/** Waktu dari server sudah WIB. */
export const wib = (value: string) => `${value.slice(0, 10)} ${value.slice(11, 16)} WIB`;
