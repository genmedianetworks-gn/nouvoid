export type Term = { id: number; name: string; starts_on: string; ends_on: string };

export type Board = {
  term: Term | null;
  assignments: {
    id: number;
    position: string;
    unit: string | null;
    member_name: string;
  }[];
};

export type Grant = {
  organization: { id: number; type: string; name: string };
  unit: string | null;
  position: string;
  term: { id: number; name: string; ends_on: string };
  permissions: { code: string; scope: "sendiri" | "anak" | "turunan" }[];
};

// Hanya label tampilan. Izin selalu diputuskan server.
export const PERMISSION_LABELS: Record<string, string> = {
  "org.view_status_reason": "Lihat alasan status",
  "units.manage": "Kelola unit",
  "positions.manage": "Kelola jabatan",
  "terms.manage": "Kelola periode",
  "assignments.manage": "Kelola pengurus",
  "chapter_heads.recognize": "Akui ketua chapter",
  "members.manage": "Kelola anggota",
  "payments.verify": "Verifikasi pembayaran",
  "cash.record": "Input kas",
  "reports.publish": "Terbitkan laporan",
  "partners.review_documents": "Periksa berkas mitra",
  "partners.approve_material": "Setujui materi mitra",
  "org_bills.pay": "Bayar tagihan organisasi",
  "dues.manage": "Kelola iuran",
};

export const SCOPE_LABELS = {
  sendiri: "organisasi ini",
  anak: "organisasi di bawahnya",
  turunan: "semua di bawahnya",
};
