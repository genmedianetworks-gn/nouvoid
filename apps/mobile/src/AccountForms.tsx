import { useState } from 'react';
import { Text, TextInput, View } from 'react-native';

import { api, tokenStore } from './api';
import { useSend } from './Forum';
import { Button, styles } from './ui';

/** Buat akun dan lupa password: minta kode, lalu masukkan kode. */
export function AccountForms({ onToken }: { onToken: (token: string) => void }) {
  const [mode, setMode] = useState<'daftar' | 'reset' | null>(null);
  const [sent, setSent] = useState(false);
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [agreed, setAgreed] = useState(false);
  const [opened] = useState(() => Date.now());
  const { busy, error, run } = useSend();

  const open = (next: 'daftar' | 'reset') => {
    setMode(next);
    setSent(false);
    setCode('');
  };

  const request = () =>
    run(async () => {
      await api(mode === 'daftar' ? '/auth/register' : '/auth/forgot-password', {
        method: 'POST',
        body: mode === 'daftar' ? { name, email: email.trim(), password, privacy_accepted: agreed, form_ms: Date.now() - opened } : { email: email.trim() },
      });
      setSent(true);
    });

  const confirm = () =>
    run(async () => {
      const { data } = await api<{ data: { token: string } }>(mode === 'daftar' ? '/auth/verify-email' : '/auth/reset-password', {
        method: 'POST',
        body: { email: email.trim(), code, device_name: 'mobile', ...(mode === 'reset' ? { password } : {}) },
      });
      await tokenStore.set(data.token);
      onToken(data.token);
    });

  return (
    <View style={styles.stack}>
      <Button secondary label="Buat akun baru" onPress={() => open('daftar')} />
      <Button secondary label="Lupa password" onPress={() => open('reset')} />
      {mode && !sent && (
        <>
          {mode === 'daftar' && <TextInput accessibilityLabel="Nama" placeholder="Nama" value={name} onChangeText={setName} style={styles.input} />}
          <TextInput accessibilityLabel="Email akun" placeholder="Email akun" autoCapitalize="none" keyboardType="email-address" value={email} onChangeText={setEmail} style={styles.input} />
          {mode === 'daftar' && (
            <>
              <TextInput accessibilityLabel="Password baru" placeholder="Password (minimal 8)" secureTextEntry value={password} onChangeText={setPassword} style={styles.input} />
              <Button
                label={`${agreed ? '☑' : '☐'} Saya setuju data saya dipakai untuk akun dan pesanan`}
                onPress={() => setAgreed(!agreed)}
              />
            </>
          )}
          <Button
            label={busy ? 'Mengirim…' : 'Kirim kode'}
            disabled={busy || !email || (mode === 'daftar' && (!name || password.length < 8 || !agreed))}
            onPress={request}
          />
        </>
      )}
      {mode && sent && (
        <>
          <Text style={styles.text}>Bila bisa diproses, kode 6 angka sudah dikirim ke {email}.</Text>
          <TextInput accessibilityLabel="Kode" placeholder="Kode" keyboardType="number-pad" maxLength={6} autoComplete="one-time-code" value={code} onChangeText={setCode} style={styles.input} />
          {mode === 'reset' && (
            <TextInput accessibilityLabel="Password baru" placeholder="Password baru" secureTextEntry value={password} onChangeText={setPassword} style={styles.input} />
          )}
          <Button label={busy ? 'Memeriksa…' : 'Lanjutkan'} disabled={busy || code.length !== 6 || (mode === 'reset' && password.length < 8)} onPress={confirm} />
        </>
      )}
      {error && <Text style={styles.text} accessibilityRole="alert">{error}</Text>}
    </View>
  );
}
