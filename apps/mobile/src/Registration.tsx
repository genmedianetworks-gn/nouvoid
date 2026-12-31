import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Pressable, Text, TextInput, View } from 'react-native';

import { api, ApiError, type Organization, type Page } from './api';
import { rupiah } from './finance';
import { newKey, STATUS_LABELS, type MemberRegistration, type RegistrationOptions } from './registration-types';
import { Button, Card, styles, fonts } from './ui';

type Data = {
  rows: MemberRegistration[];
  rules: RegistrationOptions;
  chapters: Organization[];
};

/** `changed` memuat ulang tagihan dan profil setelah ada pengajuan atau pembatalan. */
export function MyRegistration({ token, changed }: { token: string; changed: () => void }) {
  const [data, setData] = useState<Data | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    setError(null);
    Promise.all([
      api<Page<MemberRegistration>>('/me/member-registrations', { token }),
      api<{ data: RegistrationOptions }>('/membership/registration-options'),
      api<Page<Organization>>('/organizations?type=chapter&per_page=100'),
    ]).then(
      ([mine, rules, chapters]) =>
        setData({ rows: mine.data, rules: rules.data, chapters: chapters.data }),
      (e: ApiError) => setError(e.message),
    );
  }, [token]);

  useEffect(load, [load]);

  const refresh = () => {
    load();
    changed();
  };

  return (
    <Card title="Registrasi anggota">
      {error ? (
        <>
          <Text style={styles.text} accessibilityRole="alert">
            {error}
          </Text>
          <Button secondary label="Coba lagi" onPress={load} />
        </>
      ) : data === null ? (
        <ActivityIndicator />
      ) : (
        <>
          {data.rows.map((row) => (
            <Row key={row.id} token={token} row={row} changed={refresh} />
          ))}
          <Form token={token} rules={data.rules} chapters={data.chapters} changed={refresh} />
        </>
      )}
    </Card>
  );
}

function Row({ token, row, changed }: { token: string; row: MemberRegistration; changed: () => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function cancel() {
    setBusy(true);
    setError(null);
    try {
      await api(`/member-registrations/${row.id}/cancel`, { method: 'POST', token });
      changed();
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <View>
      <Text style={styles.subheading}>
        {row.type === 'privater' ? 'Privater' : 'Anggota'} · {row.organization.name}
      </Text>
      <Text style={styles.muted}>
        {STATUS_LABELS[row.status] ?? row.status}
        {row.member_number ? ` · ${row.member_number}` : ''}
        {row.rejection_reason ? ` · ${row.rejection_reason}` : ''}
      </Text>
      {row.invoice && (
        <Text style={styles.text}>
          {row.invoice.number} · {rupiah(row.invoice.amount)} · {row.invoice.status}. Bayar lewat
          Tagihan saya.
        </Text>
      )}
      {error && (
        <Text style={styles.text} accessibilityRole="alert">
          {error}
        </Text>
      )}
      {row.can_cancel && <Button secondary label="Batalkan" disabled={busy} onPress={cancel} />}
    </View>
  );
}

function Choice({ label, selected, onPress }: { label: string; selected: boolean; onPress: () => void }) {
  return (
    <Pressable
      accessibilityRole="radio"
      accessibilityState={{ checked: selected }}
      onPress={onPress}
      style={styles.input}
    >
      <Text style={[styles.text, { lineHeight: 44 }, selected && { fontFamily: fonts.bold }]}>
        {selected ? '● ' : '○ '}
        {label}
      </Text>
    </Pressable>
  );
}

function Form({
  token,
  rules,
  chapters,
  changed,
}: {
  token: string;
  rules: RegistrationOptions;
  chapters: Organization[];
  changed: () => void;
}) {
  const [type, setType] = useState<MemberRegistration['type']>('anggota_chapter');
  const [chapterId, setChapterId] = useState<number | null>(null);
  const [periods, setPeriods] = useState(1);
  const [fullName, setFullName] = useState('');
  const [city, setCity] = useState('');
  const [accepted, setAccepted] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // Kunci kirim ulang tetap sama sampai pengajuan berhasil.
  const [key, setKey] = useState(newKey);
  const privater = type === 'privater';
  const complete =
    fullName.trim() && city.trim() && accepted && (privater ? rules.privater : chapterId);

  async function submit() {
    setBusy(true);
    setError(null);
    try {
      await api('/me/member-registrations', {
        method: 'POST',
        token,
        idempotencyKey: key,
        body: {
          type,
          ...(privater ? { periods } : { chapter_id: chapterId }),
          full_name: fullName.trim(),
          city: city.trim(),
          adart_version: rules.adart_version,
          adart_accepted: true,
        },
      });
      setKey(newKey());
      setAccepted(false);
      changed();
    } catch (e) {
      setError((e as ApiError).message);
    } finally {
      setBusy(false);
    }
  }

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>Daftar</Text>
      <Choice label="Anggota chapter" selected={!privater} onPress={() => setType('anggota_chapter')} />
      <Choice label="Privater (tanpa chapter)" selected={privater} onPress={() => setType('privater')} />
      {!privater ? (
        <>
          <Text style={styles.muted}>Chapter tujuan</Text>
          {chapters.map((c) => (
            <Choice key={c.id} label={c.name} selected={chapterId === c.id} onPress={() => setChapterId(c.id)} />
          ))}
        </>
      ) : rules.privater ? (
        <>
          <Text style={styles.muted}>
            {rupiah(rules.privater.amount)} per {rules.privater.period_unit}. Bayar untuk:
          </Text>
          {rules.privater.periods.map((n) => (
            <Choice
              key={n}
              label={`${n} ${rules.privater!.period_unit}`}
              selected={periods === n}
              onPress={() => setPeriods(n)}
            />
          ))}
        </>
      ) : (
        <Text style={styles.text}>Tarif privater belum diatur.</Text>
      )}
      <TextInput
        accessibilityLabel="Nama lengkap"
        onChangeText={setFullName}
        placeholder="Nama lengkap"
        style={styles.input}
        value={fullName}
      />
      <TextInput
        accessibilityLabel="Kota"
        onChangeText={setCity}
        placeholder="Kota"
        style={styles.input}
        value={city}
      />
      <Pressable
        accessibilityRole="checkbox"
        accessibilityState={{ checked: accepted }}
        onPress={() => setAccepted(!accepted)}
        style={styles.input}
      >
        <Text style={[styles.text, { lineHeight: 44 }]}>
          {accepted ? '☑' : '☐'} Saya menyetujui AD/ART versi {rules.adart_version}
        </Text>
      </Pressable>
      {error && (
        <Text style={styles.text} accessibilityRole="alert">
          {error}
        </Text>
      )}
      <Button label={busy ? 'Mengirim…' : 'Ajukan'} disabled={busy || !complete} onPress={submit} />
    </View>
  );
}
