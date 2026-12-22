export type Membership = {
  type: 'anggota_chapter' | 'privater';
  status: string;
  organization: { name: string } | null;
  features_locked: boolean;
  status_reason: string | null;
  paid_until: string | null;
  reminder_due: boolean;
  can_renew: boolean;
  options: { periods: number; unit: 'bulan' | 'tahun'; amount: number }[];
  renewals: { id: number; year: number; amount: number; status: string; due_at: string }[];
};

// Hanya label tampilan. Status dan nominal selalu dari server.
export const DUE_LABELS: Record<string, string> = {
  belum_bayar: 'Belum bayar',
  lunas: 'Lunas',
  kedaluwarsa: 'Lewat tenggat',
};
