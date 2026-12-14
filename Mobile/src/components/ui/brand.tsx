import { Image } from 'expo-image';
import { LinearGradient } from 'expo-linear-gradient';
import type { ReactNode } from 'react';
import type { StyleProp, ViewStyle } from 'react-native';

import { brand } from '@/theme/tokens';

const LOGO = require('../../../assets/brand/mrclock.png');
const LOGO_RATIO = 900 / 315;

/** Logotipo oficial Mr. Clock (sin modificaciones). */
export function Logo({ width = 160 }: { width?: number }) {
  return (
    <Image
      source={LOGO}
      style={{ width, height: width / LOGO_RATIO }}
      contentFit="contain"
      accessibilityRole="image"
      accessibilityLabel="Mr. Clock"
    />
  );
}

/**
 * Mr. Clock usa sólo el logotipo en la interfaz (sin personaje), igual que la
 * web. Se conserva la firma de `Mascot` para no romper las pantallas que la
 * importan; no dibuja nada.
 */
export function Mascot(_props?: { pose?: 'saludo' | 'presenta'; height?: number }) {
  return null;
}

/** Degradado institucional #225C54 (texto blanco). Usar con mesura: encabezados y botón de marcaje. */
export function BrandGradient({ children, style }: { children?: ReactNode; style?: StyleProp<ViewStyle> }) {
  return (
    <LinearGradient colors={brand.gradient} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={style}>
      {children}
    </LinearGradient>
  );
}
