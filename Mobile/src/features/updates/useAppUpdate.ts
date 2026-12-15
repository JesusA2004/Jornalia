import * as Updates from 'expo-updates';
import { useCallback, useState } from 'react';
import { Alert } from 'react-native';

/**
 * Actualización por EAS Update: busca una versión nueva publicada en el
 * canal del build, la descarga y reinicia la app para aplicarla.
 */
export type UpdateState = 'idle' | 'checking' | 'downloading';

export function useAppUpdate() {
  const [state, setState] = useState<UpdateState>('idle');

  const check = useCallback(async () => {
    if (!Updates.isEnabled) {
      Alert.alert('No disponible', 'Esta versión de la app no recibe actualizaciones.');
      return;
    }
    try {
      setState('checking');
      const result = await Updates.checkForUpdateAsync();
      if (!result.isAvailable) {
        Alert.alert('Todo al día', 'Ya tienes la versión más reciente.');
        return;
      }
      setState('downloading');
      await Updates.fetchUpdateAsync();
      Alert.alert('Actualización lista', 'La app se reiniciará para aplicarla.', [
        { text: 'Reiniciar', onPress: () => void Updates.reloadAsync() },
      ]);
    } catch {
      Alert.alert('No se pudo actualizar', 'Revisa tu conexión e inténtalo de nuevo.');
    } finally {
      setState('idle');
    }
  }, []);

  return { state, check, updateId: Updates.updateId, channel: Updates.channel };
}
