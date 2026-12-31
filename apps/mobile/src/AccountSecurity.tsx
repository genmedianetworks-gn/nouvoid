import { useState } from 'react';
import { Text, TextInput, View } from 'react-native';

import { api } from './api';
import { useSend } from './Forum';
import { Button, Card, styles } from './ui';

/** Ganti password (perangkat lain ikut keluar) dan keluar dari semua perangkat. */
export function AccountSecurity({ token, signOut }: { token: string; signOut: (message: string | null) => void }) {
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [changed, setChanged] = useState(false);
  const { busy, error, run } = useSend();

  return (
    <Card title="Keamanan akun">
      <View style={styles.stack}>
        <TextInput accessibilityLabel="Password lama" placeholder="Password lama" secureTextEntry value={current} onChangeText={setCurrent} style={styles.input} />
        <TextInput accessibilityLabel="Password baru" placeholder="Password baru (minimal 8)" secureTextEntry value={next} onChangeText={setNext} style={styles.input} />
        <Button
          label="Ganti password"
          disabled={busy || !current || next.length < 8}
          onPress={async () => {
            setChanged(false);
            const done = await run(() => api('/auth/change-password', { method: 'POST', token, body: { current_password: current, password: next } }));
            if (done) {
              setCurrent('');
              setNext('');
              setChanged(true);
            }
          }}
        />
        {changed && <Text style={styles.text}>Password diganti. Perangkat lain sudah dikeluarkan.</Text>}
        <Button
          secondary label="Keluar dari semua perangkat"
          disabled={busy}
          onPress={async () => {
            if (await run(() => api('/auth/logout-all', { method: 'POST', token }))) signOut(null);
          }}
        />
        {error && (
          <Text style={styles.text} accessibilityRole="alert">
            {error}
          </Text>
        )}
      </View>
    </Card>
  );
}
