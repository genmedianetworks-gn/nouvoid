import { api } from "@/lib/api";
import { shrink, type Photo } from "@/lib/community";

export type Benefit = { key: string; label: string; value: number | string | boolean | null; included: boolean };
export type Package = {
  code: string;
  name: string;
  price_yearly: number;
  price_monthly_equivalent: number;
  highlight_label: string | null;
  benefits: Benefit[];
};
export type Badge = { label: string; paid: boolean; package: string } | null;
export type PartnerCard = {
  id: number;
  kind: "bengkel" | "toko";
  business_name: string;
  regional: { id: number; name: string };
  address: string;
  badge: Badge;
  fast_response: boolean;
  rating: { count: number; average: number | null };
};
export type ProfileListing = { id: number; title: string; price: number; cover: string | null };
export type Highlight = { id: number; title: string; media: Photo[] };
export type Showcase = { id: number; name: string; listing_ids: number[] };
export type PartnerDetail = PartnerCard & {
  maps_url: string | null;
  hours: string | null;
  services: string | null;
  highlights: Highlight[];
  showcases: Showcase[];
  listings: ProfileListing[];
  can: { contact: boolean; review: boolean; leads: boolean };
};
export type Review = {
  id: number;
  rating: number;
  body: string;
  author: { name: string };
  reply: string | null;
  can_report: boolean;
};
export type Subscription = {
  status: string;
  package: { code: string; name: string };
  amount_due: number;
  invoice_id: number | null;
  ends_at: string | null;
};
export type Placement = {
  id: number;
  type: string;
  status: string;
  source: string;
  invoice_id: number | null;
  starts_at: string;
  media: Photo[];
  partner_id?: number;
};
export type Voucher = {
  id: number;
  partner: { id: number; name: string };
  title: string;
  terms: string;
  valid_until: string;
  quota: number;
  claimed: number;
  status?: string;
  code?: string | null;
};
export type Claim = { id: number; partner_id: number; status: string; refund_amount: number };
export type Downgrade = { id: number; partner_id: number; status: string; appeal_deadline_at: string };
export type Document = { id: number; type: string; media: Photo[] };
export type OwnPartner = PartnerCard & {
  status: string;
  badge_held: boolean;
  rejection_reason: string | null;
  revoke_reason: string | null;
  subscription: Subscription | null;
  pending: Subscription | null;
  reminder_due: number | null;
  days_left: number | null;
  quotas: Record<"pin_thread" | "banner_kategori", { limit: number; used: number }> | null;
  features: { stats_level: string | null; highlights: boolean | null; showcases: boolean | null; vouchers: boolean | null };
  banner_categories: { id: number; name: string }[];
  documents: Document[];
  placements: Placement[];
  vouchers: (Voucher & { status: string })[];
  listings: ProfileListing[];
  leads: { id: number; type: string; name: string }[];
  inquiries: { id: number; type: string; replied: boolean; preview: string }[];
  guarantee_claim: Claim | null;
  rating_downgrade: Downgrade | null;
  can: { subscribe: boolean; renew: boolean; upgrade: boolean; cancel: boolean; claim_guarantee: boolean };
  upgrades: { name: string; package_code: string; amount: number; remaining_days: number }[];
};
export type Stats = {
  level: string;
  totals: { profile_views: string; listing_views: string; whatsapp_clicks: string };
  daily: { date: string; profile_views: string; listing_views: string; whatsapp_clicks: string }[];
  sources?: { source: string; whatsapp_clicks: string; profile_views: string }[];
  top_listings?: { id: number; title: string; views: number }[];
};
export type Application = PartnerCard & {
  status: string;
  owner_name: string;
  owner_is_member: boolean;
  services: string | null;
  regional_note: string | null;
  badge_held: boolean;
  pending: Subscription | null;
  documents: Document[];
  reports: { id: number; reason: string; note: string | null }[];
};
export type Queue = {
  applications: Application[];
  placements: Placement[];
  vouchers: Voucher[];
  claims: Claim[];
  downgrades: Downgrade[];
  can: { review: boolean; approve_material: boolean; record_refund: boolean; local_input: boolean };
};

export const DOCUMENT_TYPES = {
  bengkel: ["ktp", "tampak_depan", "area_kerja", "papan_nama"],
  toko: ["ktp", "stok", "bukti_toko"],
} as const;

/** Unggah satu gambar bersama isian lain; foto diperkecil dulu di perangkat. */
export async function sendImage(token: string, path: string, field: string, file: File, fields: Record<string, string> = {}, key?: string) {
  const form = new FormData();
  Object.entries(fields).forEach(([name, value]) => form.set(name, value));
  form.set(field, await shrink(file), "foto.jpg");
  await api(path, { method: "POST", token, body: form, idempotencyKey: key });
}
