export type DueRow = {
  id: number;
  organization: { id: number; name: string };
  period: string;
  amount: number;
  status: string;
  due_at: string;
  proof_pending: boolean;
  reminder_due: boolean;
  waiver_reason: string | null;
  can_waive: boolean;
};

export type Renewal = {
  id: number;
  year: number;
  amount: number;
  status: string;
  due_at: string;
  member_name?: string;
  member_number?: string;
};

export type Membership = {
  type: "anggota_chapter" | "privater";
  member_number: string | null;
  status: string;
  organization: { id: number; name: string } | null;
  features_locked: boolean;
  status_reason: string | null;
  paid_until: string | null;
  grace_until: string | null;
  reminder_due: boolean;
  can_renew: boolean;
  options: { periods: number; unit: "bulan" | "tahun"; amount: number }[];
  renewals: Renewal[];
};

export type OrgStatus = {
  status: string;
  status_reason: string | null;
  has_voting_right: boolean | null;
  overdue: { period: string; due_at: string }[];
};

// Hanya label tampilan. Status, nominal, dan tombol yang boleh ditekan selalu dari server.
export const DUE_LABELS: Record<string, string> = {
  belum_bayar: "Belum bayar",
  lunas: "Lunas",
  menunggak: "Menunggak",
  dibebaskan: "Dibebaskan",
  kedaluwarsa: "Lewat tenggat",
};
