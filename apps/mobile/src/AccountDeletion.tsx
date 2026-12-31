import { useEffect, useState } from 'react';
import { ActivityIndicator, Text, TextInput, View } from 'react-native';

import { api, ApiError } from './api';
import { rupiah } from './finance';
import { useSend } from './Forum';
import { Button, Card, styles } from './ui';

type Deletion = {
  scheduled_for: string | null;
  wait_days: number;
  blockers: string[];
  invoices: { number: string; amount: number }[];
};

const date = (iso: string) => new Date(iso).toLocaleDateString('id-ID', { dateStyle: 'long' });

/** Ajukan atau batalkan hapus akun. Aturannya seluruhnya di server. */
export function AccountDeletion({ token }: { token: string }) {
  const [open, setOpen] = useState(false);

  return (
    <Card title="Hapus akun">
      {open ? <Status token={token} /> : <Button secondary label="Lihat pilihan hapus akun" onPress={() => setOpen(true)} />}
    </Card>
  );
}

function Status({ token }: { token: string }) {
  const [version, setVersion] = useState(0);
  const [data, setData] = useState<Deletion | null>(null);
  const [failed, setFailed] = useState<string | null>(null);
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [sent, setSent] = useState(false);
  const { busy, error, run } = useSend();

  useEffect(() => {
    api<{ data: Deletion }>('/me/deletion', { token }).then(
      (result) => {
        setFailed(null);
        setData(result.data);
      },
      (e: ApiError) => setFailed(e.message),
    );
  }, [token, version]);

  const reload = () => setVersion((n) => n + 1);

  if (failed) {
    return (
      <>
        <Text style={styles.text} accessibilityRole="alert">
          {failed}
        </Text>
        <Button secondary label="Coba lagi" onPress={reload} />
      </>
    );
  }
  if (!data) return <ActivityIndicator />;

  const alert = error && (
    <Text style={styles.text} accessibilityRole="alert">
      {error}
    </Text>
  );

  if (data.scheduled_for) {
    return (
      <View style={styles.stack}>
        <Text style={styles.text}>
          Akun ini akan dihapus pada {date(data.scheduled_for)}. Sampai tanggal itu Anda bisa membaca, tetapi tidak bisa
          membuat apa pun.
        </Text>
        {alert}
        <Button
          secondary label="Batalkan penghapusan"
          disabled={busy}
          onPress={async () => {
            if (await run(() => api('/me/deletion', { method: 'DELETE', token }))) reload();
          }}
        />
      </View>
    );
  }

  return (
    <View style={styles.stack}>
      <Text style={styles.text}>
        Berlaku {data.wait_days} hari setelah diajukan dan bisa dibatalkan selama itu. Data pribadi Anda dihapus, tulisan tetap
        ada atas nama “Akun dihapus”, dan catatan pembayaran, jabatan, serta suara tetap disimpan.
      </Text>
      {data.invoices.map((invoice) => (
        <Text key={invoice.number} style={styles.text}>
          Akan dibatalkan: {invoice.number}, {rupiah(invoice.amount)}
        </Text>
      ))}
      {data.blockers.length > 0 ? (
        <>
          <Text style={styles.subheading}>Belum bisa dihapus. Selesaikan dulu:</Text>
          {data.blockers.map((blocker) => (
            <Text key={blocker} style={styles.text}>
              • {blocker}
            </Text>
          ))}
        </>
      ) : (
        <>
          <TextInput accessibilityLabel="Password" placeholder="Password" secureTextEntry value={password} onChangeText={setPassword} style={styles.input} />
          {sent && (
            <TextInput accessibilityLabel="Kode 6 angka dari email" placeholder="Kode 6 angka dari email" keyboardType="number-pad" maxLength={6} value={code} onChangeText={setCode} style={styles.input} />
          )}
          {alert}
          <Button
            label={sent ? 'Hapus akun saya' : 'Kirim kode ke email'}
            disabled={busy || !password || (sent && code.length !== 6)}
            onPress={async () => {
              if (!sent) {
                if (await run(() => api('/me/deletion/code', { method: 'POST', token, body: { password } }))) setSent(true);
                return;
              }
              if (await run(() => api('/me/deletion', { method: 'POST', token, body: { password, code } }))) reload();
            }}
          />
        </>
      )}
    </View>
  );
}
