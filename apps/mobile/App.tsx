import { Barlow_400Regular, Barlow_600SemiBold, Barlow_700Bold, useFonts } from '@expo-google-fonts/barlow';
import { BarlowSemiCondensed_700Bold } from '@expo-google-fonts/barlow-semi-condensed';
import { StatusBar } from 'expo-status-bar';
import { ActivityIndicator } from 'react-native';

import ProofScreen from './src/ProofScreen';
import { styles } from './src/ui';

export default function App() {
  const [loaded, failed] = useFonts({ Barlow_400Regular, Barlow_600SemiBold, Barlow_700Bold, BarlowSemiCondensed_700Bold });

  // Kalau huruf gagal dimuat, aplikasi tetap jalan dengan huruf bawaan.
  if (!loaded && !failed) return <ActivityIndicator style={styles.screen} />;

  return (
    <>
      <ProofScreen />
      <StatusBar style="light" />
    </>
  );
}
