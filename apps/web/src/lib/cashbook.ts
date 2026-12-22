// Bentuk jawaban API buku kas. Semua aturan dan tombol yang boleh ditekan dihitung server.
export type FinanceOrganization = {
  organization: { id: number; name: string; type: string };
  can_view_book: boolean;
  can_record_cash: boolean;
  can_submit: boolean;
};

export type CashAccount = { id: number; name: string; type: string; status: string; balance?: number };

export type LedgerEntry = {
  id: number;
  entry_date: string;
  direction: "masuk" | "keluar";
  amount: number;
  kind: string;
  category: string;
  description: string;
  reason: string | null;
  reverses_entry_id: number | null;
  can_reverse: boolean;
};

export type Ledger = {
  data: LedgerEntry[];
  summary: { opening_balance: number; balance: number; income: number; expense: number };
  meta: { current_page: number; last_page: number };
};

export type Approval = {
  id: number;
  name: string;
  decision: "setuju" | "tolak" | null;
  source: "aktif" | "otomatis" | null;
  reason: string | null;
  excused_reason: string | null;
  lapsed: boolean;
  can_excuse: boolean;
};

export type VoteRequest = {
  id: number;
  organization: { id: number; name: string };
  amount: number;
  status: string;
  submitter_name: string;
  requires_unanimous: boolean;
  voting_deadline_at: string | null;
  awaiting_extra: boolean;
  rejection_reason: string | null;
  tally: { approve: number; auto: number; reject: number; waiting: number; minimum: number } | null;
  approvals: Approval[];
  can_vote: boolean;
  can_cancel: boolean;
};

export type Expense = VoteRequest & {
  account: { id: number; name: string };
  purpose: string;
  category: string;
  recipient_name: string;
  description: string;
  submitter_is_beneficiary: boolean;
  can_pay: boolean;
};

export type Reversal = VoteRequest & { reason: string; entry: LedgerEntry; can_record: boolean };

export type QueueRequest = (Expense & { kind: "expense" }) | (Reversal & { kind: "reversal" });

export const STATUS_LABELS: Record<string, string> = {
  diajukan: "Diajukan",
  disetujui: "Disetujui, belum dibayar",
  ditolak: "Ditolak",
  dibatalkan: "Dibatalkan",
  dibayar: "Dibayar",
  tercatat: "Dibayar dan tercatat",
};

export const PURPOSE_OPTIONS = {
  operasional: "Operasional",
  event: "Event (kas event)",
  produksi_merchandise: "Produksi merchandise (kas merchandise)",
};

/** Satu kunci per isian; kirim ulang karena jaringan memakai kunci yang sama. */
export const newKey = () =>
  globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`;
