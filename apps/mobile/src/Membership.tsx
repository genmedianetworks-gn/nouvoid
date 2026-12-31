import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Text, View } from 'react-native';

import { api, ApiError } from './api';
import { rupiah } from './finance';
import { DUE_LABELS, type Membership } from './membership-types';
import { newKey } from './registration-types';
import { Button, Card, styles } from './ui';

/** `changed` memuat ulang tagihan setelah perpanjangan dibuat. */
export function MyMembership({ token, changed }: { token: string; changed: () => void }) {
  const [data, setData] = useState<{ membership: Membership | null } | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    setError(null);
    api<{ data: Membership | null }>('/me/membership', { token }).then(
      (response) => setData({ membership: response.data }),
      (e: ApiError) => setError(e.message),
    );
  }, [token]);

  useEffect(load, [load]);

  const membership = data?.membership;

  return (
    <Card title="Status keanggotaan saya">
      {error ? (
        <>
          <Text style={styles.text} accessibilityRole="alert">
            {error}
          </Text>
          <Button secondary label="Coba lagi" onPress={load} />
        </>
      ) : data === null ? (
        <ActivityIndicator />
      ) : !membership ? (
        <Text style={styles.text}>Akun ini belum menjadi anggota.</Text>
      ) : (
        <>
          <Text style={styles.text}>
            {membership.type === 'privater' ? 'Privater' : 'Anggota chapter'} ·{' '}
            {membership.organization?.name ?? '-'} · {membership.status}
          </Text>
          {membership.features_locked && (
            <Text style={styles.text} accessibilityRole="alert">
              {membership.status_reason}
            </Text>
          )}
          {membership.paid_until && (
            <Text style={styles.text}>
              Terbayar sampai {membership.paid_until}
              {membership.reminder_due ? ' · segera perpanjang' : ''}
            </Text>
          )}
          {membership.renewals.map((renewal) => (
            <Text key={renewal.id} style={styles.muted}>
              Iuran {renewal.year} · {rupiah(renewal.amount)} ·{' '}
              {DUE_LABELS[renewal.status] ?? renewal.status}
            </Text>
          ))}
          {membership.can_renew && (
            <Renew
              token={token}
              options={membership.options}
              changed={() => {
                load();
                changed();
              }}
            />
          )}
        </>
      )}
    </Card>
  );
}

function Renew({
  token,
  options,
  changed,
}: {
  token: string;
  options: Membership['options'];
  changed: () => void;
}) {
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  // Kunci per pilihan, baru diganti setelah berhasil: kirim ulang tidak menggandakan tagihan.
  const [keys, setKeys] = useState<Record<number, string>>({});

  async function renew(periods: number) {
    const key = keys[periods] ?? newKey();
    setKeys({ ...keys, [periods]: key });
    setBusy(true);
    setMessage(null);
    try {
      await api('/me/privater-renewals', {
        method: 'POST',
        token,
        body: { periods },
        idempotencyKey: key,
      });
      setKeys({});
      setMessage('Tagihan dibuat. Unggah bukti di Tagihan iuran saya.');
      changed();
    } catch (e) {
      setMessage((e as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>Perpanjang</Text>
      {options.map((option) => (
        <Button
          key={option.periods}
          label={`${option.periods} ${option.unit} · ${rupiah(option.amount)}`}
          disabled={busy}
          onPress={() => renew(option.periods)}
        />
      ))}
      {message && (
        <Text style={styles.text} accessibilityRole="alert">
          {message}
        </Text>
      )}
    </View>
  );
}
