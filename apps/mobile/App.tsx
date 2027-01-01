import { AlbertSans_400Regular, AlbertSans_500Medium, AlbertSans_600SemiBold, useFonts } from '@expo-google-fonts/albert-sans';
import { StatusBar } from 'expo-status-bar';
import { ActivityIndicator } from 'react-native';

import ProofScreen from './src/ProofScreen';
import { styles } from './src/ui';

export default function App() {
  const [loaded, failed] = useFonts({ AlbertSans_400Regular, AlbertSans_500Medium, AlbertSans_600SemiBold });

  // Kalau huruf gagal dimuat, aplikasi tetap jalan dengan huruf bawaan.
  if (!loaded && !failed) return <ActivityIndicator style={styles.screen} />;

  return (
    <>
      <ProofScreen />
      <StatusBar style="light" />
    </>
  );
}
