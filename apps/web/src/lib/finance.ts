export type Payment = {
  id: number;
  amount: number;
  excess_amount: number;
  status: "menunggu_verifikasi" | "terverifikasi" | "ditolak";
  transferred_on: string;
  bank_reference: string | null;
  rejection_reason: string | null;
  can_verify: boolean;
};

export type Invoice = {
  id: number;
  number: string;
  purpose: string;
  status: "terbit" | "sebagian" | "lunas" | "batal" | "kedaluwarsa";
  amount: number;
  paid_amount: number;
  outstanding: number;
  allows_partial: boolean;
  due_at: string;
  organization: { id: number; name: string };
  payer_name: string;
  has_pending_payment: boolean;
  can_pay: boolean;
};

export type InvoiceDetail = Invoice & {
  account: { bank_name: string; account_number: string; account_holder: string };
  payments: Payment[];
};

export type QueueItem = Payment & { invoice: Invoice };

// Hanya label tampilan. Status dan nominal selalu dari server.
export const PURPOSE_LABELS: Record<string, string> = {
  registrasi_member: "Registrasi anggota",
  registrasi_chapter: "Registrasi chapter",
  perpanjangan: "Perpanjangan",
  iuran_tahunan_chapter: "Iuran tahunan chapter",
  iuran_bulanan_regional: "Iuran bulanan regional",
  langganan_mitra: "Langganan mitra",
  pesanan: "Pesanan",
};

export const PAYMENT_LABELS = {
  menunggu_verifikasi: "Menunggu verifikasi",
  terverifikasi: "Terverifikasi",
  ditolak: "Ditolak",
};

export const rupiah = (value: number) => `Rp${value.toLocaleString("id-ID")}`;
