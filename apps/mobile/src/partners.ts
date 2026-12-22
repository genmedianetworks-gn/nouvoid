export type Partner = {
  id: number;
  kind: 'bengkel' | 'toko';
  business_name: string;
  regional: { name: string };
  address: string;
  status: string;
  badge: { label: string; package: string } | null;
  fast_response: boolean;
  rating: { count: number; average: number | null };
  rejection_reason: string | null;
  subscription: { package: { name: string }; ends_at: string | null } | null;
  pending: { package: { name: string }; status: string; amount_due: number } | null;
  reminder_due: number | null;
  documents: { id: number; type: string }[];
  features: { stats_level: string | null };
  can: { subscribe: boolean; renew: boolean };
};

export type Review = { id: number; rating: number; body: string; author: { name: string }; reply: string | null };

export type Stats = { totals: { profile_views: string; listing_views: string; whatsapp_clicks: string } };

export type PackageOption = { code: string; name: string; price_yearly: number; price_monthly_equivalent: number };

export const DOCUMENT_TYPES = {
  bengkel: ['ktp', 'tampak_depan', 'area_kerja', 'papan_nama'],
  toko: ['ktp', 'stok', 'bukti_toko'],
} as const;
