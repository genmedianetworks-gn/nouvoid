export type Term = { id: number; name: string; starts_on: string; ends_on: string };

export type Board = {
  term: Term | null;
  assignments: {
    id: number;
    position: string;
    unit: string | null;
    member_name: string;
    supervisory: boolean;
  }[];
};

export type Grant = {
  organization: { id: number; type: string; name: string };
  unit: string | null;
  position: string;
  // Kosong untuk pengurus sementara selama pemilihan.
  term: { id: number; name: string; ends_on: string } | null;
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
  "chapter_heads.screen": "Periksa klaim ketua chapter",
  "chapter_heads.moderate": "Moderasi klaim ketua chapter",
  "documents.manage": "Kelola dokumen organisasi",
  "decisions.record": "Catat keputusan",
  "appeals.review": "Tinjau banding",
  "elections.organize": "Atur pemilihan",
  "member_registrations.decide": "Putuskan pendaftaran anggota",
  "chapter_registrations.screen": "Periksa pendaftaran chapter",
  "chapter_registrations.moderate": "Moderasi pendaftaran chapter",
  "members.view": "Lihat daftar anggota",
  "content.moderate": "Moderasi konten",
  "forum_categories.manage": "Kelola kategori Threads",
  "partners.local_input": "Input mitra lokal",
  "partners.revoke": "Cabut status mitra",
  "events.manage": "Kelola event",
  "merchandise.sell": "Jual merchandise",
  "events.approve_paid": "Setujui event berbayar",
};

export const SCOPE_LABELS = {
  sendiri: "organisasi ini",
  anak: "organisasi di bawahnya",
  turunan: "semua di bawahnya",
};

export type ManagedTerm = Term & { status: "draf" | "pemilihan" | "aktif" | "selesai" };
export type Position = { id: number; name: string; level: "inti" | "divisi"; org_unit_id: number | null; status: string };
export type Unit = { id: number; name: string; function: string; status: string };
export type Role = { id: number; name: string; is_head: boolean; unit_function: string | null };

type OrgRef = { id: number; type: string; name: string };

export type HeadClaim = {
  id: number;
  status: string;
  organization: OrgRef;
  member_name: string;
  mandate_basis: string;
  term_name: string;
  term_starts_on: string;
  term_ends_on: string;
  rejection_reason: string | null;
  has_evidence: boolean;
  can_screen: boolean;
  can_moderate: boolean;
  can_cancel: boolean;
};

export type OrgDocument = {
  id: number;
  type: string;
  title: string;
  version: string;
  number: string | null;
  issued_on: string;
  valid_until: string | null;
  visibility: string;
  status: string;
  organization: OrgRef;
  can_publish: boolean;
};

export type Decision = {
  id: number;
  type: string;
  organization: OrgRef;
  subject_label: string;
  basis: string;
  decided_at: string;
  has_evidence: boolean;
  appeal_deadline_at: string;
  appeal: { id: number; status: string } | null;
  can_appeal: boolean;
};

export type Appeal = {
  id: number;
  status: string;
  reason: string;
  review_note: string | null;
  restoration: string | null;
  decision: { id: number; type: string; subject_label: string; basis: string; organization: OrgRef };
  can_decide: boolean;
};

export const DOCUMENT_TYPES: Record<string, string> = {
  ad_art: "AD/ART",
  akta_legalitas: "Akta dan legalitas",
  izin_ormas: "Izin ormas",
  imi: "Keanggotaan IMI",
  sk: "SK",
  lainnya: "Lainnya",
};

export const DECISION_TYPES: Record<string, string> = {
  penolakan_ketua: "Penolakan ketua chapter",
  penangguhan: "Penangguhan",
  pencabutan_mitra: "Pencabutan mitra",
  hasil_pemilihan: "Hasil pemilihan",
  lainnya: "Lainnya",
};

export const CLAIM_STATUS: Record<string, string> = {
  screening: "Diperiksa regional",
  moderasi: "Dimoderasi pusat",
  disetujui: "Disetujui",
  ditolak: "Ditolak",
  dibatalkan: "Dibatalkan",
};

export const APPEAL_STATUS: Record<string, string> = {
  diajukan: "Menunggu peninjau",
  dikabulkan: "Dikabulkan",
  ditolak: "Ditolak",
};
