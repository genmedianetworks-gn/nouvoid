export type Grant = {
  organization: { id: number; type: string; name: string };
  unit: string | null;
  position: string;
  // Kosong untuk pengurus sementara selama pemilihan.
  term: { id: number; name: string; ends_on: string } | null;
  permissions: { code: string; scope: 'sendiri' | 'anak' | 'turunan' }[];
};

// Hanya label tampilan. Izin selalu diputuskan server.
export const PERMISSION_LABELS: Record<string, string> = {
  'org.view_status_reason': 'Lihat alasan status',
  'units.manage': 'Kelola unit',
  'positions.manage': 'Kelola jabatan',
  'terms.manage': 'Kelola periode',
  'assignments.manage': 'Kelola pengurus',
  'chapter_heads.recognize': 'Akui ketua chapter',
  'members.manage': 'Kelola anggota',
  'payments.verify': 'Verifikasi pembayaran',
  'cash.record': 'Input kas',
  'reports.publish': 'Terbitkan laporan',
  'partners.review_documents': 'Periksa berkas mitra',
  'partners.approve_material': 'Setujui materi mitra',
  'org_bills.pay': 'Bayar tagihan organisasi',
  'dues.manage': 'Kelola iuran',
  'chapter_heads.screen': 'Periksa klaim ketua chapter',
  'chapter_heads.moderate': 'Moderasi klaim ketua chapter',
  'documents.manage': 'Kelola dokumen organisasi',
  'decisions.record': 'Catat keputusan',
  'appeals.review': 'Tinjau banding',
  'elections.organize': 'Atur pemilihan',
  'member_registrations.decide': 'Putuskan pendaftaran anggota',
  'chapter_registrations.screen': 'Periksa pendaftaran chapter',
  'chapter_registrations.moderate': 'Moderasi pendaftaran chapter',
  'members.view': 'Lihat daftar anggota',
  'content.moderate': 'Moderasi konten',
  'forum_categories.manage': 'Kelola kategori Threads',
  'partners.local_input': 'Input mitra lokal',
  'partners.revoke': 'Cabut status mitra',
  'events.manage': 'Kelola event',
  'merchandise.sell': 'Jual merchandise',
  'events.approve_paid': 'Setujui event berbayar',
};

export const SCOPE_LABELS = {
  sendiri: 'organisasi ini',
  anak: 'organisasi di bawahnya',
  turunan: 'semua di bawahnya',
};
