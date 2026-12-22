import { useState } from 'react';
import { ActivityIndicator, Text, TextInput, View } from 'react-native';

import { api, type Page } from './api';
import { pickPhoto, uploadPhoto } from './community';
import { rupiah } from './finance';
import { Failed, useData, useSend } from './Forum';
import { DOCUMENT_TYPES, type PackageOption, type Partner, type Review, type Stats } from './partners';
import { newKey } from './registration-types';
import { Button, Card, styles } from './ui';

export function MyPartners({ token }: { token: string }) {
  const list = useData<{ data: Partner[] }>('/me/partners', token);

  return (
    <Card title="Mitra saya">
      {list.error ? (
        <Failed message={list.error} retry={list.reload} />
      ) : !list.data ? (
        <ActivityIndicator />
      ) : (
        <>
          {list.data.data.map((partner) => (
            <Profile key={partner.id} token={token} partner={partner} changed={list.reload} />
          ))}
          {list.data.data.length < 2 && <Apply token={token} changed={list.reload} />}
        </>
      )}
    </Card>
  );
}

function Apply({ token, changed }: { token: string; changed: () => void }) {
  const regions = useData<{ data: { id: number; name: string }[] }>('/partner-regions', token);
  const [kind, setKind] = useState<'bengkel' | 'toko'>('bengkel');
  const [region, setRegion] = useState<number | null>(null);
  const [form, setForm] = useState({ business_name: '', address: '', whatsapp: '' });
  const { busy, error, run } = useSend();

  async function submit() {
    const done = await run(() =>
      api('/me/partners', { method: 'POST', token, body: { ...form, kind, regional_id: region } }),
    );
    if (done) changed();
  }

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>Ajukan mitra</Text>
      <Button label={`Jenis usaha: ${kind} (ketuk untuk ganti)`} onPress={() => setKind(kind === 'bengkel' ? 'toko' : 'bengkel')} />
      {regions.data?.data.map((item) => (
        <Button key={item.id} label={`${region === item.id ? '✓ ' : ''}${item.name}`} onPress={() => setRegion(item.id)} />
      ))}
      {(
        [
          ['business_name', 'Nama usaha'],
          ['address', 'Alamat'],
          ['whatsapp', 'Nomor WhatsApp'],
        ] as const
      ).map(([name, label]) => (
        <TextInput
          key={name}
          accessibilityLabel={label}
          placeholder={label}
          style={styles.input}
          value={form[name]}
          onChangeText={(value) => setForm({ ...form, [name]: value })}
        />
      ))}
      {error && <Failed message={error} />}
      <Button label="Simpan data usaha" disabled={busy || !region || !form.business_name} onPress={submit} />
    </View>
  );
}

function Profile({ token, partner, changed }: { token: string; partner: Partner; changed: () => void }) {
  const { busy, error, run } = useSend();

  async function upload(type: string) {
    const photo = await pickPhoto();
    if (!photo) return;
    const done = await run(() => uploadPhoto(token, photo, `/me/partners/${partner.id}/documents`, { type }));
    if (done) changed();
  }

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>
        {partner.business_name} ({partner.kind})
      </Text>
      <Text style={styles.text}>
        Status: {partner.status}
        {partner.badge ? ` · ${partner.badge.label} · Berbayar · ${partner.badge.package}` : ''}
        {partner.fast_response ? ' · Fast Response' : ''}
      </Text>
      <Text style={styles.muted}>
        {partner.regional.name} · {partner.address}
      </Text>
      {partner.rejection_reason && <Text style={styles.text}>Ditolak: {partner.rejection_reason}</Text>}
      {partner.subscription && (
        <Text style={styles.text}>
          Paket {partner.subscription.package.name} sampai {partner.subscription.ends_at?.slice(0, 10)}
          {partner.reminder_due ? ` (kurang dari ${partner.reminder_due} hari)` : ''}
        </Text>
      )}
      {partner.pending && (
        <Text style={styles.text}>
          Pengajuan {partner.pending.package.name}: {partner.pending.status} · {rupiah(partner.pending.amount_due)}. Bayar lewat
          bagian Tagihan saya.
        </Text>
      )}
      {partner.status !== 'lolos' &&
        DOCUMENT_TYPES[partner.kind].map((type) => (
          <Button
            key={type}
            label={`${partner.documents.some((d) => d.type === type) ? '✓ ' : ''}Unggah ${type.replace('_', ' ')}`}
            disabled={busy}
            onPress={() => upload(type)}
          />
        ))}
      {error && <Failed message={error} />}
      {(partner.can.subscribe || partner.can.renew) && <Choose token={token} partner={partner} changed={changed} />}
      <Reviews token={token} id={partner.id} status={partner.status} />
      {partner.features.stats_level && <Statistics token={token} id={partner.id} />}
    </View>
  );
}

function Choose({ token, partner, changed }: { token: string; partner: Partner; changed: () => void }) {
  const packages = useData<{ data: PackageOption[] }>('/partner-packages', token);
  const { busy, error, run } = useSend();

  async function choose(code: string) {
    const done = await run(() =>
      api(`/me/partners/${partner.id}/subscriptions`, {
        method: 'POST',
        token,
        body: { package_code: code, terms_accepted: true },
        idempotencyKey: newKey(),
      }),
    );
    if (done) changed();
  }

  return (
    <>
      <Text style={styles.muted}>Dengan memilih paket, Anda menyetujui aturan mitra.</Text>
      {packages.data?.data.map((item) => (
        <Button
          key={item.code}
          label={`${item.name}: ${rupiah(item.price_yearly)}/tahun (${rupiah(item.price_monthly_equivalent)}/bulan)`}
          disabled={busy}
          onPress={() => choose(item.code)}
        />
      ))}
      {error && <Failed message={error} />}
    </>
  );
}

function Reviews({ token, id, status }: { token: string; id: number; status: string }) {
  if (status !== 'lolos') return null;

  return <ReviewList token={token} id={id} />;
}

function ReviewList({ token, id }: { token: string; id: number }) {
  const reviews = useData<Page<Review>>(`/partners/${id}/reviews`, token);

  return (
    <>
      <Text style={styles.subheading}>Ulasan</Text>
      {reviews.error && <Failed message={reviews.error} retry={reviews.reload} />}
      {reviews.data?.data.length === 0 && <Text style={styles.text}>Belum ada ulasan.</Text>}
      {reviews.data?.data.map((review) => (
        <ReviewRow key={review.id} token={token} review={review} changed={reviews.reload} />
      ))}
    </>
  );
}

function ReviewRow({ token, review, changed }: { token: string; review: Review; changed: () => void }) {
  const [reply, setReply] = useState('');
  const { busy, error, run } = useSend();

  async function send() {
    const done = await run(() => api(`/partner-reviews/${review.id}/reply`, { method: 'POST', token, body: { reply } }));
    if (done) changed();
  }

  return (
    <View style={styles.stack}>
      <Text style={styles.text}>
        {review.rating}/5 · {review.author.name}: {review.body}
      </Text>
      {review.reply ? (
        <Text style={styles.muted}>Balasan: {review.reply}</Text>
      ) : (
        <>
          <TextInput accessibilityLabel="Balasan" placeholder="Balas ulasan" style={styles.input} value={reply} onChangeText={setReply} />
          <Button label="Kirim balasan" disabled={busy || !reply} onPress={send} />
        </>
      )}
      {error && <Failed message={error} />}
    </View>
  );
}

/** Anggota membuka mitra dari direktori dan menulis ulasan; server yang menentukan boleh atau tidak. */
export function PartnerDirectory({ token }: { token: string }) {
  const list = useData<Page<Partner>>('/partners', token);
  const [open, setOpen] = useState<number | null>(null);

  return (
    <Card title="Ulasan mitra">
      {list.error && <Failed message={list.error} retry={list.reload} />}
      {list.data?.data.length === 0 && <Text style={styles.text}>Belum ada mitra.</Text>}
      {list.data?.data.map((partner) => (
        <View key={partner.id} style={styles.stack}>
          <Button label={`${partner.business_name} (${partner.kind})`} onPress={() => setOpen(open === partner.id ? null : partner.id)} />
          {open === partner.id && <WriteReview token={token} id={partner.id} />}
        </View>
      ))}
    </Card>
  );
}

function WriteReview({ token, id }: { token: string; id: number }) {
  const detail = useData<{ data: { can: { review: boolean } } }>(`/partners/${id}`, token);
  const reviews = useData<Page<Review>>(`/partners/${id}/reviews`, token);
  const [rating, setRating] = useState(5);
  const [body, setBody] = useState('');
  const { busy, error, run } = useSend();

  async function send() {
    const done = await run(() => api(`/partners/${id}/reviews`, { method: 'POST', token, body: { rating, body } }));
    if (done) {
      setBody('');
      detail.reload();
      reviews.reload();
    }
  }

  return (
    <>
      {reviews.data?.data.map((review) => (
        <Text key={review.id} style={styles.text}>
          {review.rating}/5 · {review.author.name}: {review.body}
        </Text>
      ))}
      {detail.data?.data.can.review && (
        <>
          <Button label={`Bintang: ${rating} (ketuk untuk ganti)`} onPress={() => setRating((rating % 5) + 1)} />
          <TextInput accessibilityLabel="Ulasan" placeholder="Tulis ulasan" style={styles.input} value={body} onChangeText={setBody} />
          <Button label="Kirim ulasan" disabled={busy || !body} onPress={send} />
        </>
      )}
      {error && <Failed message={error} />}
    </>
  );
}

function Statistics({ token, id }: { token: string; id: number }) {
  const stats = useData<{ data: Stats }>(`/me/partners/${id}/stats`, token);

  if (stats.error) return <Failed message={stats.error} retry={stats.reload} />;
  if (!stats.data) return <ActivityIndicator />;

  return (
    <>
      <Text style={styles.subheading}>Statistik 30 hari</Text>
      <Text style={styles.text}>
        Kunjungan profil {stats.data.data.totals.profile_views} · lihat listing {stats.data.data.totals.listing_views} · klik
        WhatsApp {stats.data.data.totals.whatsapp_clicks}
      </Text>
    </>
  );
}
