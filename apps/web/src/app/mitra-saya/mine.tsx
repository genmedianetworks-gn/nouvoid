"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { api } from "@/lib/api";
import { rupiah } from "@/lib/finance";
import { DOCUMENT_TYPES, sendImage, type OwnPartner, type Package, type Stats } from "@/lib/partners";
import { newKey } from "@/lib/registration";
import { Card, Loaded } from "../bukti/proof";
import { useLoad } from "../bukti/use-load";
import styles from "../bukti/proof.module.css";
import { Gallery, useSend } from "../komunitas/parts";
import { Shell } from "../registrasi/shell";

export function MyPartners() {
  return <Shell title="Mitra saya" links={false}>{(token) => <Mine token={token} />}</Shell>;
}

function Mine({ token }: { token: string }) {
  const [version, setVersion] = useState(0);
  const changed = () => setVersion((n) => n + 1);
  const partners = useLoad(`mine-${version}`, () => api<{ data: OwnPartner[] }>("/me/partners", { token }));

  return (
    <>
      <p className={styles.subnav}>
        <Link href="/paket">Paket mitra</Link>  <Link href="/mitra">Direktori</Link>  <Link href="/screening">Screening</Link>
      </p>
      <Loaded {...partners}>
        {({ data }) => (
          <>
            {data.map((partner) => (
              <Partner key={partner.id} token={token} partner={partner} version={version} changed={changed} />
            ))}
            {data.length < 2 && <Apply token={token} changed={changed} />}
          </>
        )}
      </Loaded>
    </>
  );
}

function Apply({ token, changed }: { token: string; changed: () => void }) {
  const regions = useLoad("regions", () => api<{ data: { id: number; name: string }[] }>("/partner-regions", { token }));
  const { busy, error, send } = useSend(token, changed);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    await send("/me/partners", { ...form, regional_id: Number(form.regional_id), maps_url: form.maps_url || null });
  }

  return (
    <Card title="Ajukan mitra bengkel atau toko">
      <form onSubmit={submit} className={styles.form}>
        <label>
          Jenis usaha
          <select name="kind">
            <option value="bengkel">Bengkel</option>
            <option value="toko">Toko</option>
          </select>
        </label>
        <label>
          Wilayah
          <select name="regional_id" required>
            {regions.state.kind === "done" &&
              regions.state.data.data.map((region) => (
                <option key={region.id} value={region.id}>
                  {region.name}
                </option>
              ))}
          </select>
        </label>
        {[
          ["business_name", "Nama usaha"],
          ["address", "Alamat"],
          ["whatsapp", "Nomor WhatsApp utama"],
          ["maps_url", "Tautan peta (https)"],
          ["hours", "Jam buka"],
          ["services", "Layanan"],
        ].map(([name, text]) => (
          <label key={name}>
            {text}
            <input name={name} required={["business_name", "address", "whatsapp"].includes(name)} />
          </label>
        ))}
        {error && <p role="alert">{error}</p>}
        <button type="submit" disabled={busy}>
          Simpan data usaha
        </button>
      </form>
    </Card>
  );
}

function Partner({ token, partner, version, changed }: { token: string; partner: OwnPartner; version: number; changed: () => void }) {
  const { busy, error, send, run } = useSend(token, changed);
  const base = `/me/partners/${partner.id}`;
  const current = partner.subscription;

  return (
    <Card title={`${partner.business_name} (${partner.kind})`}>
      <p>
        Status: {partner.status}
        {partner.badge ? ` · ${partner.badge.label} · Berbayar` : ""}
        {partner.badge_held ? " · label ditahan sampai verifikasi ulang" : ""}
      </p>
      {partner.rejection_reason && <p role="status">Ditolak: {partner.rejection_reason}</p>}
      {partner.revoke_reason && <p role="status">Dicabut: {partner.revoke_reason}</p>}
      {current && (
        <p>
          Paket {current.package.name}, berakhir {current.ends_at?.slice(0, 10)}
          {partner.reminder_due ? ` · pengingat: kurang dari ${partner.reminder_due} hari lagi` : ""}
        </p>
      )}
      {partner.pending && (
        <p role="status">
          Pengajuan {partner.pending.package.name}: {partner.pending.status} · {rupiah(partner.pending.amount_due)}
          {partner.pending.invoice_id && (
            <>
              {" "}
              · <Link href="/pembayaran">unggah bukti transfer untuk tagihan</Link>
            </>
          )}
        </p>
      )}
      {partner.can.cancel && (
        <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`${base}/cancel`)}>
          Batalkan pengajuan
        </button>
      )}

      <Documents token={token} partner={partner} changed={changed} />
      {(partner.can.subscribe || partner.can.renew) && <Choose token={token} partner={partner} changed={changed} />}
      {partner.upgrades.map((upgrade) => (
        <button
          key={upgrade.package_code}
          type="button"
          disabled={busy}
          onClick={() => send(`${base}/upgrade`, { package_code: upgrade.package_code, terms_accepted: true }, "POST", newKey())}
        >
          Naik ke {upgrade.name}: bayar selisih {rupiah(upgrade.amount)} ({upgrade.remaining_days} hari tersisa)
        </button>
      ))}
      {partner.can.claim_guarantee && (
        <button type="button" className={styles.secondary} disabled={busy} onClick={() => send(`${base}/guarantee-claims`)}>
          Klaim garansi awal
        </button>
      )}
      {partner.guarantee_claim && (
        <p>
          Klaim garansi: {partner.guarantee_claim.status}, {rupiah(partner.guarantee_claim.refund_amount)}
        </p>
      )}
      {partner.rating_downgrade && (
        <>
          <p>
            Penurunan karena rating: {partner.rating_downgrade.status}, banding sampai{" "}
            {partner.rating_downgrade.appeal_deadline_at.slice(0, 10)}
          </p>
          {partner.rating_downgrade.status === "diusulkan" && (
            <button type="button" disabled={busy} onClick={() => send(`${base}/rating-appeals`, { reason: "Mohon ditinjau ulang." })}>
              Ajukan banding
            </button>
          )}
        </>
      )}
      {error && <p role="alert">{error}</p>}

      {partner.quotas && <Placements token={token} partner={partner} changed={changed} />}
      {partner.features.vouchers && <VoucherForm token={token} partner={partner} changed={changed} />}
      {current && <ListingForm token={token} partner={partner} changed={changed} />}
      {partner.features.highlights && (
        <label>
          Unggah highlight promo
          <input
            type="file"
            accept="image/*"
            onChange={(e) => {
              const file = e.target.files?.[0];
              if (file) run(() => sendImage(token, `${base}/highlights`, "images[]", file, { title: "promo" }));
            }}
          />
        </label>
      )}
      {partner.features.showcases && partner.listings.length > 0 && (
        <button
          type="button"
          className={styles.secondary}
          disabled={busy}
          onClick={() => send(`${base}/showcases`, { name: "Andalan", listing_ids: partner.listings.map((l) => l.id) })}
        >
          Buat etalase &quot;Andalan&quot; dari semua listing
        </button>
      )}
      {partner.features.stats_level && <Statistics token={token} id={partner.id} version={version} />}
      {partner.leads.length > 0 && (
        <p>Leads: {partner.leads.map((lead) => `${lead.name} (${lead.type})`).join(", ")}</p>
      )}
      {partner.inquiries.map((inquiry) => (
        <form
          key={inquiry.id}
          className={styles.form}
          onSubmit={(e) => {
            e.preventDefault();
            const body = new FormData(e.currentTarget).get("body");
            send(`/inquiries/${inquiry.id}/messages`, { body });
          }}
        >
          <label>
            {inquiry.type}: {inquiry.preview} {inquiry.replied ? "(sudah dibalas)" : "(belum dibalas)"}
            <input name="body" required maxLength={1000} />
          </label>
          <button type="submit" disabled={busy}>
            Balas
          </button>
        </form>
      ))}
    </Card>
  );
}

function Documents({ token, partner, changed }: { token: string; partner: OwnPartner; changed: () => void }) {
  const { busy, error, run } = useSend(token, changed);

  return (
    <details open={partner.status !== "lolos"}>
      <summary>Berkas verifikasi ({partner.documents.length})</summary>
      {DOCUMENT_TYPES[partner.kind].map((type) => (
        <label key={type}>
          {type.replace("_", " ")} {partner.documents.some((d) => d.type === type) ? "✓" : ""}
          <input
            type="file"
            accept="image/*"
            disabled={busy}
            onChange={(e) => {
              const file = e.target.files?.[0];
              if (file) run(() => sendImage(token, `/me/partners/${partner.id}/documents`, "image", file, { type }));
            }}
          />
        </label>
      ))}
      {error && <p role="alert">{error}</p>}
    </details>
  );
}

function Choose({ token, partner, changed }: { token: string; partner: OwnPartner; changed: () => void }) {
  const packages = useLoad("packages", () => api<{ data: Package[] }>("/partner-packages"));
  const { busy, error, send } = useSend(token, changed);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    await send(
      `/me/partners/${partner.id}/subscriptions`,
      { package_code: form.get("package_code"), terms_accepted: form.get("terms") === "on" },
      "POST",
      newKey(),
    );
  }

  return (
    <form onSubmit={submit} className={styles.form}>
      <label>
        {partner.can.renew ? "Perpanjang dengan paket" : "Pilih paket"}
        <select name="package_code">
          {packages.state.kind === "done" &&
            packages.state.data.data.map((item) => (
              <option key={item.code} value={item.code}>
                {item.name}: {rupiah(item.price_yearly)}/tahun
              </option>
            ))}
        </select>
      </label>
      <label>
        <input type="checkbox" name="terms" required /> Saya setuju aturan mitra
      </label>
      {error && <p role="alert">{error}</p>}
      <button type="submit" disabled={busy}>
        Ajukan
      </button>
    </form>
  );
}

function Placements({ token, partner, changed }: { token: string; partner: OwnPartner; changed: () => void }) {
  const { busy, error, send, run } = useSend(token, changed);
  const base = `/me/partners/${partner.id}`;
  const quotas = partner.quotas!;

  async function pin(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const buy = form.get("source") === "satuan";
    const thread_id = Number(form.get("thread_id"));
    await send(`${base}/${buy ? "placement-purchases" : "pins"}`, buy ? { type: "pin_thread", thread_id } : { thread_id }, "POST", newKey());
  }

  async function banner(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const fields: Record<string, string> = { type: String(form.get("type")), starts_at: String(form.get("starts_at")) };
    if (fields.type === "banner_kategori") fields.forum_category_id = String(form.get("forum_category_id"));
    await run(() => sendImage(token, `${base}/banners`, "image", form.get("image") as File, fields));
  }

  return (
    <details>
      <summary>Pin dan banner</summary>
      <p>
        Jatah bulan ini: pin {quotas.pin_thread.used}/{quotas.pin_thread.limit}, banner kategori {quotas.banner_kategori.used}/
        {quotas.banner_kategori.limit}. Tidak terbawa ke bulan berikutnya.
      </p>
      <form onSubmit={pin} className={styles.form}>
        <label>
          Nomor thread milik Anda
          <input name="thread_id" type="number" min={1} required />
        </label>
        <label>
          Sumber
          <select name="source">
            <option value="jatah">Jatah paket</option>
            <option value="satuan">Beli satuan</option>
          </select>
        </label>
        <button type="submit" disabled={busy}>
          Pin 3 hari
        </button>
      </form>
      <form onSubmit={banner} className={styles.form}>
        <label>
          Jenis banner
          <select name="type">
            <option value="banner_kategori">Kategori (7 hari)</option>
            <option value="banner_home">Home bergiliran</option>
          </select>
        </label>
        <label>
          Kategori
          <select name="forum_category_id">
            {partner.banner_categories.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </select>
        </label>
        <label>
          Mulai tayang (WIB)
          <input name="starts_at" type="datetime-local" required />
        </label>
        <label>
          Gambar
          <input name="image" type="file" accept="image/*" required />
        </label>
        <button type="submit" disabled={busy}>
          Ajukan banner
        </button>
      </form>
      {error && <p role="alert">{error}</p>}
      <ul className={styles.list}>
        {partner.placements.map((p) => (
          <li key={p.id}>
            {p.type} · {p.status} · {p.source} · {p.starts_at.slice(0, 10)}
            <Gallery photos={p.media} />
          </li>
        ))}
      </ul>
    </details>
  );
}

function VoucherForm({ token, partner, changed }: { token: string; partner: OwnPartner; changed: () => void }) {
  const { busy, error, send } = useSend(token, changed);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    await send(`/me/partners/${partner.id}/vouchers`, { ...form, quota: Number(form.quota) });
  }

  return (
    <details>
      <summary>Voucher ({partner.vouchers.length})</summary>
      <ul className={styles.list}>
        {partner.vouchers.map((v) => (
          <li key={v.id}>
            {v.title} · {v.status} · diklaim {v.claimed}/{v.quota}
          </li>
        ))}
      </ul>
      <form onSubmit={submit} className={styles.form}>
        <label>
          Judul
          <input name="title" required maxLength={120} />
        </label>
        <label>
          Syarat
          <input name="terms" required maxLength={1000} />
        </label>
        <label>
          Berlaku dari
          <input name="valid_from" type="date" required />
        </label>
        <label>
          Sampai
          <input name="valid_until" type="date" required />
        </label>
        <label>
          Kuota
          <input name="quota" type="number" min={1} required />
        </label>
        {error && <p role="alert">{error}</p>}
        <button type="submit" disabled={busy}>
          Ajukan voucher
        </button>
      </form>
    </details>
  );
}

function ListingForm({ token, partner, changed }: { token: string; partner: OwnPartner; changed: () => void }) {
  const { busy, error, send } = useSend(token, changed);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    await send(`/me/partners/${partner.id}/listings`, { ...form, price: Number(form.price) }, "POST", newKey());
  }

  return (
    <details>
      <summary>Listing usaha ({partner.listings.length})</summary>
      <ul className={styles.list}>
        {partner.listings.map((l) => (
          <li key={l.id}>
            {l.title} · {rupiah(l.price)}
          </li>
        ))}
      </ul>
      <form onSubmit={submit} className={styles.form}>
        <label>
          Judul
          <input name="title" required maxLength={120} />
        </label>
        <label>
          Deskripsi
          <input name="description" required />
        </label>
        <label>
          Harga
          <input name="price" type="number" min={1} required />
        </label>
        <label>
          Lokasi
          <input name="location" required maxLength={100} />
        </label>
        <input type="hidden" name="category" value="sparepart" />
        <input type="hidden" name="condition" value="baru" />
        {error && <p role="alert">{error}</p>}
        <button type="submit" disabled={busy}>
          Tambah listing
        </button>
      </form>
    </details>
  );
}

function Statistics({ token, id, version }: { token: string; id: number; version: number }) {
  const stats = useLoad(`stats-${id}-${version}`, () => api<{ data: Stats }>(`/me/partners/${id}/stats`, { token }));

  return (
    <details open>
      <summary>Statistik 30 hari</summary>
      <Loaded {...stats}>
        {({ data }) => (
          <>
            <p>
              Kunjungan profil {data.totals.profile_views} · lihat listing {data.totals.listing_views} · klik WhatsApp sah{" "}
              {data.totals.whatsapp_clicks}
            </p>
            <ul className={styles.list}>
              {data.daily.map((day) => (
                <li key={day.date}>
                  {day.date}: {day.profile_views} kunjungan, {day.whatsapp_clicks} klik
                </li>
              ))}
            </ul>
            {data.sources && <p>Sumber: {data.sources.map((s) => `${s.source} ${s.profile_views}`).join(", ")}</p>}
            {data.top_listings && data.top_listings.length > 0 && (
              <p>Listing teratas: {data.top_listings.map((l) => `${l.title} (${l.views})`).join(", ")}</p>
            )}
          </>
        )}
      </Loaded>
    </details>
  );
}
