export type RegistrationInvoice = { id: number; number: string; status: string; amount: number };

type Common = {
  id: number;
  status: string;
  organization: { id: number; name: string };
  applicant_name: string;
  city: string;
  submitted_at: string;
  rejection_reason: string | null;
  invoice: RegistrationInvoice | null;
  can_reject: boolean;
  can_cancel: boolean;
};

export type MemberRegistration = Common & {
  type: "anggota_chapter" | "privater";
  periods: number | null;
  member_number: string | null;
  can_approve: boolean;
};

export type ChapterRegistration = Common & {
  name: string;
  region: string;
  mandate_basis: string;
  term_ends_on: string;
  can_screen: boolean;
  can_moderate: boolean;
  can_approve: boolean;
};

export type RegistrationOptions = {
  adart_version: string;
  privater: { amount: number; period_unit: "bulan" | "tahun"; periods: number[] } | null;
};

// Hanya label tampilan. Status, nominal, dan tombol yang boleh ditekan selalu dari server.
export const REGISTRATION_LABELS: Record<string, string> = {
  diajukan: "Diajukan",
  screening: "Screening regional",
  moderasi: "Moderasi pusat",
  menunggu_bayar: "Menunggu bayar",
  menunggu_verifikasi: "Menunggu verifikasi",
  disetujui: "Disetujui",
  ditolak: "Ditolak",
  dibatalkan: "Dibatalkan",
};

/** Kunci kirim ulang: sama selama isi formulir yang sama dicoba lagi. */
export const newKey = () => `${Date.now()}-${Math.random().toString(36).slice(2)}`;
