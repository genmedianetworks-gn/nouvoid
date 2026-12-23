// Bentuk jawaban API paket tiket dan doorprize. Harga, stok, batas waktu, dan hak undi dihitung server.

export type BundleItem = {
  id: number;
  product_id: number;
  product_name: string;
  color: string | null;
  quantity: number;
  unit_price: number;
  variants: { id: number; size: string | null; sleeve: string | null; price: number; remaining: number | null }[];
};

export type GoodsLine = {
  bundle_item_id: number;
  variant_id: number;
  product_name: string;
  sku: string;
  size: string | null;
  sleeve: string | null;
  color: string | null;
  quantity: number;
};

export type SizeRecap = {
  data: { variant_id: number; product_name: string; sku: string; size: string | null; sleeve: string | null; color: string | null; paid: number; waiting: number }[];
  deadline_at: string | null;
  final: boolean;
};

export type Winner = { draw_id: number | null; unit_no: number; outcome: string; name: string };

export type Prize = {
  id: number;
  name: string;
  quantity: number;
  source: "sponsor" | "panitia" | "sumbangan";
  source_name: string | null;
  estimated_value: number | null;
  draw_method: "aplikasi" | "manual";
  status: string;
  winners: Winner[];
  expense_id?: number | null;
};

export type PrizeList = { data: Prize[]; can_manage: boolean; can_draw: boolean; eligible_count: number | null };

export type Draw = {
  id: number;
  prize: string;
  unit_no: number;
  attempt: number;
  method: string;
  outcome: string;
  eligible_count: number;
  drawn_at: string;
  redraw_reason: string | null;
  winner: { registration_id: number; name: string };
  seed: string | null;
  eligible: { registration_id: number; name: string }[];
};

export const GOODS_STATUS: Record<string, string> = { menunggu: "Belum diserahkan", diambil: "Sudah diambil", dikirim: "Sudah dikirim" };
export const PRIZE_STATUS: Record<string, string> = { siap: "Siap diundi", sudah_diundi: "Sudah diundi", diterima: "Diterima", gugur: "Gugur" };
export const PRIZE_SOURCE: Record<string, string> = { sponsor: "Sponsor (barang)", panitia: "Dibeli panitia", sumbangan: "Sumbangan" };
export const DRAW_OUTCOME: Record<string, string> = { menunggu: "Menunggu hadir", diterima: "Diterima", tidak_hadir: "Tidak hadir" };

export const goodsText = (line: GoodsLine) =>
  [line.product_name, line.size, line.sleeve && `lengan ${line.sleeve}`, line.color, `× ${line.quantity}`].filter(Boolean).join(" ");
