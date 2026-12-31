import { CameraView, useCameraPermissions } from 'expo-camera';
import { useRef, useState } from 'react';
import { Text, TextInput, View } from 'react-native';

import { api, type Page } from './api';
import type { Attendee, EventDetail } from './event-api';
import { Failed, useSend } from './Forum';
import { goodsText } from './ticket-api';
import { Button, styles } from './ui';

/** Check-in panitia: pindai QR, atau pilih nama bila QR hilang. */
export function CheckIn({ token, event }: { token: string; event: EventDetail }) {
  const [permission, requestPermission] = useCameraPermissions();
  const [scanning, setScanning] = useState(false);
  const [search, setSearch] = useState('');
  const [found, setFound] = useState<Attendee[]>([]);
  const [message, setMessage] = useState('');
  // Kamera memanggil berkali-kali untuk QR yang sama; satu kiriman saja.
  const locked = useRef(false);
  const { busy, error, run } = useSend();

  if (event.status !== 'berjalan') {
    return <Text style={styles.muted}>Check-in hanya saat event berjalan.</Text>;
  }

  async function checkIn(body: { code: string } | { registration_id: number }) {
    await run(async () => {
      const { data } = await api<{ data: Attendee }>(`/events/${event.id}/check-ins`, { method: 'POST', token, body });
      const goods = data.goods.length ? ` Barang (${data.goods_status}): ${data.goods.map(goodsText).join(', ')}.` : '';
      setMessage((data.already_checked_in ? `${data.name} sudah check-in sebelumnya.` : `${data.name} tercatat hadir.`) + goods);
      setFound((rows) => rows.map((row) => (row.id === data.id ? data : row)));
    });
  }

  async function find() {
    await run(async () => {
      const result = await api<Page<Attendee>>(`/events/${event.id}/registrations?q=${encodeURIComponent(search)}`, { token });
      setFound(result.data);
    });
  }

  async function scan() {
    const result = permission?.granted ? permission : await requestPermission();
    if (!result.granted) {
      setMessage('Izin kamera ditolak. Pilih nama di bawah.');
      return;
    }
    locked.current = false;
    setMessage('');
    setScanning(true);
  }

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>Check-in (panitia)</Text>
      {scanning ? (
        <>
          <CameraView
            style={styles.preview}
            barcodeScannerSettings={{ barcodeTypes: ['qr'] }}
            onBarcodeScanned={({ data }) => {
              if (locked.current) return;
              locked.current = true;
              setScanning(false);
              checkIn({ code: data });
            }}
          />
          <Button secondary label="Tutup kamera" onPress={() => setScanning(false)} />
        </>
      ) : (
        <Button label="Pindai QR" disabled={busy} onPress={scan} />
      )}
      {message !== '' && (
        <Text style={styles.text} accessibilityRole="alert">
          {message}
        </Text>
      )}
      <TextInput
        accessibilityLabel="Cari peserta"
        placeholder="Nama atau 4 angka terakhir HP"
        style={styles.input}
        value={search}
        onChangeText={setSearch}
      />
      <Button label="Cari di daftar hadir" disabled={busy} onPress={find} />
      {found.map((row) => (
        <View key={row.id}>
          <Text style={styles.text}>
            {row.name} {row.is_member ? '(anggota)' : `(HP …${row.phone_last4 ?? ''})`}
          </Text>
          {row.status === 'terdaftar' || row.status === 'lunas' ? (
            <Button label={`Tandai ${row.name} hadir`} disabled={busy} onPress={() => checkIn({ registration_id: row.id })} />
          ) : (
            <Text style={styles.muted}>{row.status === 'hadir' ? 'Sudah hadir' : 'Batal'}</Text>
          )}
        </View>
      ))}
      {error && <Failed message={error} />}
    </View>
  );
}
