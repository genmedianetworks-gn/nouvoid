export type MemberRegistration = {
  id: number;
  type: 'anggota_chapter' | 'privater';
  status: string;
  organization: { name: string };
  member_number: string | null;
  rejection_reason: string | null;
  invoice: { number: string; status: string; amount: number } | null;
  can_cancel: boolean;
};

export type RegistrationOptions = {
  adart_version: string;
  privater: { amount: number; period_unit: 'bulan' | 'tahun'; periods: number[] } | null;
};

// Hanya label tampilan. Status, nominal, dan pilihan periode selalu dari server.
export const STATUS_LABELS: Record<string, string> = {
  diajukan: 'Diajukan',
  menunggu_bayar: 'Menunggu bayar',
  menunggu_verifikasi: 'Menunggu verifikasi',
  disetujui: 'Disetujui',
  ditolak: 'Ditolak',
  dibatalkan: 'Dibatalkan',
};

/** Kunci kirim ulang: sama selama pengajuan yang sama dicoba lagi. */
export const newKey = () => `${Date.now()}-${Math.random().toString(36).slice(2)}`;
