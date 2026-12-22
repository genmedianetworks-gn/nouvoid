import { StatusBar } from 'expo-status-bar';
import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Pressable, StyleSheet, Text, View } from 'react-native';

import { API_URL, fetchHealth, type Health } from './src/health';

type State = { kind: 'loading' } | { kind: 'done'; health: Health } | { kind: 'error' };

export default function App() {
  const [state, setState] = useState<State>({ kind: 'loading' });
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let active = true;
    fetchHealth().then(
      (health) => active && setState({ kind: 'done', health }),
      () => active && setState({ kind: 'error' }),
    );
    return () => {
      active = false;
    };
  }, [attempt]);

  const retry = useCallback(() => {
    setState({ kind: 'loading' });
    setAttempt((n) => n + 1);
  }, []);

  return (
    <View style={styles.container}>
      <Text style={styles.title}>Status sistem</Text>
      {state.kind === 'loading' && (
        <>
          <ActivityIndicator />
          <Text>Memeriksa koneksi API…</Text>
        </>
      )}
      {state.kind === 'error' && <Text accessibilityRole="alert">Gagal terhubung ke API.</Text>}
      {state.kind === 'done' && (
        <>
          <Text>{state.health.status === 'ok' ? 'API terhubung.' : 'API bermasalah.'}</Text>
          <Text>Database: {state.health.checks.database}</Text>
          <Text>Redis: {state.health.checks.redis}</Text>
        </>
      )}
      <Text style={styles.url}>{API_URL}</Text>
      <Pressable
        accessibilityRole="button"
        disabled={state.kind === 'loading'}
        onPress={retry}
        style={styles.button}
      >
        <Text style={styles.buttonText}>Periksa lagi</Text>
      </Pressable>
      <StatusBar style="dark" />
    </View>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: '#ffffff',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 8,
    padding: 24,
  },
  title: { fontSize: 20, fontWeight: '600', marginBottom: 8 },
  url: { color: '#555555', fontSize: 12 },
  button: { marginTop: 16, minHeight: 48, paddingHorizontal: 24, justifyContent: 'center', backgroundColor: '#1a1a1a', borderRadius: 8 },
  buttonText: { color: '#ffffff', fontWeight: '600' },
});
