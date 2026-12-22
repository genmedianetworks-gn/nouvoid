import { api } from "@/lib/api";

export type Author = { member_id: number; name: string; verified: boolean };
export type Photo = { id: number; alt_text: string | null; variants: Record<"thumb" | "medium" | "full", { url: string }> };
export type Reactions = Record<"suka" | "terima_kasih" | "setuju", number>;

export type Category = { id: number; name: string; visibility: string; organization: { name: string }; can_post: boolean };
export type ThreadSummary = { id: number; title: string; status: string; author: Author; replies_count: number; cover: string | null };

export type Post = {
  id: number;
  parent_id: number | null;
  depth: number;
  hidden: boolean;
  blocked: boolean;
  body: string | null;
  author: Author | null;
  hidden_reason: string | null;
  reactions: Reactions | null;
  my_reaction: string | null;
  can: { reply: boolean; report: boolean; moderate: boolean };
};

export type Thread = {
  id: number;
  title: string;
  body: string;
  status: string;
  author: Author;
  media: Photo[];
  hidden_reason: string | null;
  posts: Post[];
  reactions: Reactions;
  my_reaction: string | null;
  can: { reply: boolean; moderate: boolean; report: boolean };
};

export type Listing = {
  id: number;
  category: string;
  title: string;
  description: string;
  price: number;
  condition: string;
  location: string;
  status: string;
  closed_reason: string | null;
  seller: Author;
  media: Photo[];
  whatsapp_url: string | null;
  hidden: boolean;
  hidden_reason: string | null;
  can: { edit: boolean; sold: boolean; close: boolean; renew: boolean; moderate: boolean; report: boolean };
};

export type Report = {
  id: number;
  target_type: string;
  target_id: number;
  reason: string;
  note: string | null;
  status: string;
  organization_id?: number;
  snapshot?: { title?: string | null; body?: string | null; author_name?: string };
};

export type Rules = { version: string; rules: string[]; accepted: boolean };

export const REPORT_REASONS = [
  "spam", "kasar", "penipuan", "kw_diklaim_original", "duplikat", "clickbait", "tanpa_harga", "foto_tanpa_izin", "tidak_pantas", "lainnya",
];
export const VIOLATIONS = ["kw_diklaim_original", "spam", "duplikat", "clickbait", "tanpa_harga", "foto_tanpa_izin", "lainnya"];
export const label = (code: string) => code.replaceAll("_", " ");

/** Foto diperkecil dan dikompres di perangkat; server tetap mengolah ulang. */
export async function shrink(file: File): Promise<Blob> {
  const bitmap = await createImageBitmap(file);
  const scale = Math.min(1, 1600 / Math.max(bitmap.width, bitmap.height));
  const canvas = document.createElement("canvas");
  canvas.width = Math.round(bitmap.width * scale);
  canvas.height = Math.round(bitmap.height * scale);
  canvas.getContext("2d")!.drawImage(bitmap, 0, 0, canvas.width, canvas.height);

  return new Promise((resolve, reject) =>
    canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error("Foto tidak bisa diolah."))), "image/jpeg", 0.8),
  );
}

export async function uploadPhotos(token: string, files: File[]): Promise<number[]> {
  const ids: number[] = [];
  for (const file of files) {
    const form = new FormData();
    form.set("image", await shrink(file), "foto.jpg");
    const { data } = await api<{ data: Photo }>("/media", { method: "POST", token, body: form });
    ids.push(data.id);
  }
  return ids;
}
