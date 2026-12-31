import { useState } from 'react';
import { ActivityIndicator, Image, Text, TextInput, View } from 'react-native';

import { api, type Page } from './api';
import { pickPhoto, uploadPhoto, type Listing, type Photo } from './community';
import { rupiah } from './finance';
import { Failed, useData, useSend } from './Forum';
import { newKey } from './registration-types';
import { Button, Card, styles } from './ui';

export function MyListings({ token }: { token: string }) {
  const list = useData<Page<Listing>>('/me/listings', token);

  return (
    <Card title="Listing saya">
      {list.error ? (
        <Failed message={list.error} retry={list.reload} />
      ) : !list.data ? (
        <ActivityIndicator />
      ) : (
        <>
          {list.data.data.length === 0 && <Text style={styles.text}>Belum ada listing.</Text>}
          {list.data.data.map((listing) => (
            <Row key={listing.id} token={token} listing={listing} changed={list.reload} />
          ))}
          <NewListing token={token} changed={list.reload} />
        </>
      )}
    </Card>
  );
}

function Row({ token, listing, changed }: { token: string; listing: Listing; changed: () => void }) {
  const { busy, error, run } = useSend();

  async function act(action: string) {
    if (await run(() => api(`/listings/${listing.id}/${action}`, { method: 'POST', token }))) changed();
  }

  return (
    <View style={{ gap: 8 }}>
      <Text style={styles.subheading}>{listing.title}</Text>
      <Text style={styles.muted}>
        {rupiah(listing.price)} · {listing.location} · {listing.status}
        {listing.closed_reason ? ` (${listing.closed_reason})` : ''}
      </Text>
      {listing.hidden_reason && <Text style={styles.text}>Disembunyikan: {listing.hidden_reason}</Text>}
      {listing.can.sold && <Button label="Tandai terjual" disabled={busy} onPress={() => act('sold')} />}
      {listing.can.close && <Button secondary label="Tutup listing" disabled={busy} onPress={() => act('close')} />}
      {listing.can.renew && <Button label="Perpanjang" disabled={busy} onPress={() => act('renew')} />}
      {error && <Failed message={error} />}
    </View>
  );
}

function NewListing({ token, changed }: { token: string; changed: () => void }) {
  const [category, setCategory] = useState('sparepart');
  const [condition, setCondition] = useState('bekas');
  const [title, setTitle] = useState('');
  const [description, setDescription] = useState('');
  const [price, setPrice] = useState('');
  const [location, setLocation] = useState('');
  const [photo, setPhoto] = useState<Photo | null>(null);
  const [key, setKey] = useState(newKey);
  const { busy, error, run } = useSend();
  const complete = title.trim() && description.trim() && Number(price) > 0 && location.trim();

  async function choose() {
    await run(async () => setPhoto(await pickPhoto()));
  }

  async function submit() {
    const done = await run(async () => {
      const media_ids = photo ? [await uploadPhoto(token, photo)] : [];
      await api('/listings', {
        method: 'POST',
        token,
        idempotencyKey: key,
        body: {
          category,
          condition,
          title: title.trim(),
          description: description.trim(),
          price: Number(price),
          location: location.trim(),
          media_ids,
        },
      });
    });
    if (done) {
      setTitle('');
      setDescription('');
      setPrice('');
      setPhoto(null);
      setKey(newKey());
      changed();
    }
  }

  return (
    <View style={styles.stack}>
      <Text style={styles.subheading}>Pasang listing</Text>
      <View style={styles.chips}>
        {['motor', 'sparepart', 'aksesori'].map((c) => (
          <Button key={c} secondary={category !== c} label={c} onPress={() => setCategory(c)} />
        ))}
      </View>
      <View style={styles.chips}>
        {['bekas', 'baru'].map((c) => (
          <Button key={c} secondary={condition !== c} label={c} onPress={() => setCondition(c)} />
        ))}
      </View>
      <TextInput accessibilityLabel="Judul" onChangeText={setTitle} placeholder="Judul" style={styles.input} value={title} />
      <TextInput accessibilityLabel="Keterangan" multiline onChangeText={setDescription} placeholder="Keterangan" style={styles.input} value={description} />
      <TextInput accessibilityLabel="Harga" keyboardType="number-pad" onChangeText={setPrice} placeholder="Harga (Rp)" style={styles.input} value={price} />
      <TextInput accessibilityLabel="Lokasi" onChangeText={setLocation} placeholder="Lokasi (kota)" style={styles.input} value={location} />
      <Button label="Pilih foto" disabled={busy} onPress={choose} />
      {photo && <Image accessibilityLabel="Foto terpilih" source={{ uri: photo.uri }} style={styles.preview} resizeMode="contain" />}
      {error && <Failed message={error} />}
      <Button label={busy ? 'Mengirim…' : 'Pasang'} disabled={busy || !complete} onPress={submit} />
    </View>
  );
}
