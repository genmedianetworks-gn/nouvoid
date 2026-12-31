import * as ImagePicker from 'expo-image-picker';
import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Image, Text, TextInput, View } from 'react-native';

import { api, ApiError, type Page } from './api';
import { rupiah, uploadProof, type Invoice, type InvoiceDetail, type Proof } from './finance';
import { Button, Card, styles } from './ui';

/** Hari ini menurut jam ponsel, format YYYY-MM-DD. */
function today() {
  const now = new Date();
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

export function MyBills({
  token,
  path = '/me/invoices',
  title = 'Tagihan saya',
}: {
  token: string;
  path?: string;
  title?: string;
}) {
  const [bills, setBills] = useState<Invoice[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [selected, setSelected] = useState<number | null>(null);

  const load = useCallback(() => {
    setError(null);
    api<Page<Invoice>>(path, { token }).then(
      // Tagihan mitra (pembelian digital) tidak ditampilkan di aplikasi, lihat aturan toko.
      ({ data }) => setBills(data.filter((bill) => !bill.purpose.endsWith('_mitra'))),
      (e: ApiError) => setError(e.message),
    );
  }, [token, path]);

  useEffect(load, [load]);

  return (
    <Card title={title}>
      {error ? (
        <>
          <Text style={styles.text} accessibilityRole="alert">
            {error}
          </Text>
          <Button secondary label="Coba lagi" onPress={load} />
        </>
      ) : bills === null ? (
        <ActivityIndicator />
      ) : bills.length === 0 ? (
        <Text style={styles.text}>Belum ada tagihan.</Text>
      ) : (
        bills.map((bill) => (
          <View key={bill.id}>
            <Text style={styles.subheading}>
              {bill.number} · {rupiah(bill.amount)}
            </Text>
            <Text style={styles.muted}>
              {bill.payer_name} ke {bill.organization.name} · {bill.status}
              {bill.has_pending_payment ? ' · menunggu verifikasi' : ''}
            </Text>
            <Button
              secondary label={selected === bill.id ? 'Tutup' : 'Detail'}
              onPress={() => setSelected(selected === bill.id ? null : bill.id)}
            />
            {selected === bill.id && <Detail token={token} id={bill.id} changed={load} />}
          </View>
        ))
      )}
    </Card>
  );
}

function Detail({ token, id, changed }: { token: string; id: number; changed: () => void }) {
  const [detail, setDetail] = useState<InvoiceDetail | null>(null);
  const [amount, setAmount] = useState('');
  const [date, setDate] = useState(today);
  const [proof, setProof] = useState<Proof | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    api<{ data: InvoiceDetail }>(`/invoices/${id}`, { token }).then(
      ({ data }) => {
        setDetail(data);
        setAmount(String(data.outstanding));
      },
      (e: ApiError) => setError(e.message),
    );
  }, [token, id]);

  useEffect(load, [load]);

  async function pick() {
    const result = await ImagePicker.launchImageLibraryAsync({ mediaTypes: ['images'], quality: 0.8 });
    if (result.canceled) return;
    const asset = result.assets[0];
    const type = asset.mimeType ?? 'image/jpeg';
    setProof({ uri: asset.uri, type, name: asset.fileName ?? `bukti.${type.split('/')[1]}` });
  }

  async function submit() {
    if (!proof) return;
    setBusy(true);
    setError(null);
    try {
      await uploadProof(token, id, { amount, transferred_on: date }, proof);
      setProof(null);
      load();
      changed();
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'Unggahan gagal.');
    }
    setBusy(false);
  }

  if (!detail) {
    return error ? <Text style={styles.text}>{error}</Text> : <ActivityIndicator />;
  }

  return (
    <View style={styles.stack}>
      <Text style={styles.text}>Sisa {rupiah(detail.outstanding)}</Text>
      <Text style={styles.text}>Jatuh tempo {detail.due_at.slice(0, 10)}</Text>
      <Text style={styles.text}>
        Transfer ke {detail.account.bank_name} {detail.account.account_number} a.n.{' '}
        {detail.account.account_holder}
      </Text>
      {detail.payments.map((p) => (
        <Text key={p.id} style={styles.muted}>
          {rupiah(p.amount)} · {p.status}
          {p.excess_amount > 0 ? ` · lebih bayar ${rupiah(p.excess_amount)}` : ''}
          {p.rejection_reason ? ` · ${p.rejection_reason}` : ''}
        </Text>
      ))}
      {detail.can_pay && (
        <>
          <TextInput
            accessibilityLabel="Nominal yang ditransfer"
            keyboardType="number-pad"
            onChangeText={setAmount}
            style={styles.input}
            value={amount}
          />
          <TextInput
            accessibilityLabel="Tanggal transfer (YYYY-MM-DD)"
            onChangeText={setDate}
            style={styles.input}
            value={date}
          />
          <Button secondary label={proof ? 'Ganti bukti' : 'Pilih bukti dari galeri'} onPress={pick} />
          {proof && <Image source={{ uri: proof.uri }} style={styles.preview} resizeMode="contain" />}
          <Button
            label={busy ? 'Mengunggah…' : 'Unggah bukti'}
            disabled={busy || !proof || !amount}
            onPress={submit}
          />
        </>
      )}
      {error && (
        <Text style={styles.text} accessibilityRole="alert">
          {error}
        </Text>
      )}
    </View>
  );
}
