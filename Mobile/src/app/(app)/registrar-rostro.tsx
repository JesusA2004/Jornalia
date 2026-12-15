import { CameraView, useCameraPermissions } from 'expo-camera';
import * as Crypto from 'expo-crypto';
import { router } from 'expo-router';
import { useCallback, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Linking, Modal, Pressable, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { ApiRequestError, describeError } from '@/api/errors';
import { HelpButton } from '@/components/help';
import { Markdown } from '@/components/Markdown';
import { Icon, type IconName } from '@/components/ui/Icon';
import { AppText, Banner, Button, Card, EmptyState, ErrorState, LoadingState } from '@/components/ui/primitives';
import { Screen } from '@/components/ui/Screen';
import { buildEnrollParts, enrollFormData, enrollShots } from '@/features/face/faceEnroll';
import { pickPictureSize } from '@/features/face/faceVerify';
import { useFaceEnrollment } from '@/features/face/useFaceEnrollment';
import { api } from '@/services/container';
import { useTheme } from '@/theme/ThemeProvider';
import { brand, radius, spacing } from '@/theme/tokens';
import type { FaceEnrollmentStatus } from '@/types/contracts';

/**
 * «Registrar mi rostro»: consentimiento → cámara frontal → envío. RH lo revisa a
 * distancia; hasta que lo apruebe no sirve para marcar. Las fotos no se espejan.
 */

type Phase = 'intro' | 'consent' | 'camera' | 'sending' | 'sent';

const TIPS: { icon: IconName; text: string }[] = [
  { icon: 'sun', text: 'Buena luz, de frente' },
  { icon: 'glasses', text: 'Sin lentes oscuros ni gorra' },
  { icon: 'person', text: 'Sólo tú en la foto' },
];

const wait = (ms: number) => new Promise((r) => setTimeout(r, ms));

function leave() {
  if (router.canGoBack()) router.back();
  else router.replace('/perfil');
}

export default function RegisterFaceScreen() {
  const status = useFaceEnrollment();
  const { colors } = useTheme();
  const [phase, setPhase] = useState<Phase>('intro');
  const [accepted, setAccepted] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [result, setResult] = useState<FaceEnrollmentStatus | null>(null);
  // Un uuid por intento de envío (idempotencia ante reintentos de red).
  const clientUuid = useRef(Crypto.randomUUID());

  const send = useCallback(
    async (uris: string[]) => {
      const s = status.data;
      if (!s?.consent_document) return;
      setPhase('sending');
      try {
        const r = await api.faceEnrollment.submit(enrollFormData(buildEnrollParts(clientUuid.current, s.consent_document.id, uris)));
        setResult(r);
        clientUuid.current = Crypto.randomUUID();
        setPhase('sent');
      } catch (e) {
        // Sólo un error del servidor cierra el intento; sin red se reintenta con el mismo uuid.
        if (e instanceof ApiRequestError) clientUuid.current = Crypto.randomUUID();
        if (e instanceof ApiRequestError && e.status === 409) await status.refresh();
        setError(describeError(e));
        setPhase('intro');
      }
    },
    [status],
  );

  if (status.loading) return <LoadingState />;
  if (!status.data) return <ErrorState message={status.error ?? 'No se pudo cargar'} onRetry={() => void status.refresh()} />;
  const s = status.data;

  if (phase === 'sent' || phase === 'sending') {
    return (
      <Screen edges={['bottom']}>
        <View style={styles.hero}>
          {phase === 'sending' ? (
            <>
              <ActivityIndicator size="large" color={colors.primary} />
              <AppText variant="title">Enviando…</AppText>
            </>
          ) : (
            <>
              <View style={[styles.bigIcon, { backgroundColor: colors.goldSoft }]}>
                <Icon name="pending" size={56} color={colors.goldStrong} />
              </View>
              <AppText variant="title" style={styles.centerText}>
                Enviado a RH
              </AppText>
              <AppText variant="body" color="textMuted" style={styles.centerText}>
                {result?.state === 'pending_review' ? 'Te avisaremos cuando lo aprueben.' : 'Listo.'}
              </AppText>
            </>
          )}
        </View>
        {phase === 'sent' ? <Button title="Listo" icon="check" size="lg" onPress={leave} /> : null}
      </Screen>
    );
  }

  if (!s.available || !s.consent_document) {
    return <EmptyState icon="face" title="No disponible por ahora" message="Tu empresa aún no habilita el registro desde la app." />;
  }

  if (phase === 'consent') {
    return (
      <Screen edges={['bottom']}>
        <View style={{ gap: 2 }}>
          <AppText variant="heading">{s.consent_document.title}</AppText>
          <AppText variant="caption" color="textMuted">
            Versión {s.consent_document.version}
          </AppText>
        </View>
        <Card>
          <Markdown source={s.consent_document.body_markdown} />
        </Card>
        <Pressable
          onPress={() => setAccepted((a) => !a)}
          accessibilityRole="checkbox"
          accessibilityState={{ checked: accepted }}
          style={{ flexDirection: 'row', gap: spacing.md, alignItems: 'flex-start' }}>
          <View
            style={[
              styles.check,
              { borderColor: accepted ? colors.primary : colors.borderStrong, backgroundColor: accepted ? colors.primary : 'transparent' },
            ]}>
            {accepted ? <Icon name="check" size={16} color={colors.onPrimary} /> : null}
          </View>
          <AppText variant="body" style={{ flex: 1 }}>
            Acepto que se use mi rostro para verificar mis marcajes.
          </AppText>
        </Pressable>
        <Button title="Abrir cámara" icon="camera" size="lg" disabled={!accepted} onPress={() => setPhase('camera')} />
      </Screen>
    );
  }

  return (
    <Screen edges={['bottom']}>
      <View style={styles.hero}>
        <View style={[styles.bigIcon, { backgroundColor: colors.goldSoft }]}>
          <Icon name="face" size={64} color={colors.goldStrong} />
        </View>
        <AppText variant="title" style={styles.centerText}>
          {s.state === 'pending_review' ? 'En revisión' : 'Registra tu rostro'}
        </AppText>
        <HelpButton topic="rostro" />
      </View>

      {s.state === 'rejected' && s.rejection_reason ? <Banner tone="danger" icon="warning" title="Rechazado" message={s.rejection_reason} /> : null}
      {s.state === 'pending_review' ? <Banner tone="warning" icon="pending" title="RH aún no lo revisa" message="Puedes enviarlo de nuevo." /> : null}
      {error ? <Banner tone="danger" title="No se pudo" message={error} /> : null}

      <Card style={{ gap: spacing.lg }}>
        {TIPS.map((t) => (
          <View key={t.icon} style={{ flexDirection: 'row', alignItems: 'center', gap: spacing.lg }}>
            <View style={[styles.tipIcon, { backgroundColor: colors.surfaceMuted }]}>
              <Icon name={t.icon} size={28} color={colors.text} />
            </View>
            <AppText variant="heading" style={{ flex: 1 }}>
              {t.text}
            </AppText>
          </View>
        ))}
      </Card>

      <Button
        title={s.state === 'active' ? 'Actualizar mi rostro' : 'Comenzar'}
        icon="face"
        size="lg"
        onPress={() => {
          setError(null);
          setAccepted(false);
          setPhase('consent');
        }}
      />

      <Modal visible={phase === 'camera'} animationType="slide" presentationStyle="fullScreen" onRequestClose={() => setPhase('intro')}>
        <CaptureView shots={enrollShots(s)} onCancel={() => setPhase('intro')} onDone={(uris) => void send(uris)} />
      </Modal>
    </Screen>
  );
}

function CaptureView({ shots, onCancel, onDone }: { shots: number; onCancel: () => void; onDone: (uris: string[]) => void }) {
  const [permission, requestPermission] = useCameraPermissions();
  const camera = useRef<CameraView>(null);
  const [ready, setReady] = useState(false);
  const [pictureSize, setPictureSize] = useState<string | undefined>(undefined);
  const [taken, setTaken] = useState(0);
  const [failed, setFailed] = useState(false);
  const running = useRef(false);
  const cancelled = useRef(false);

  useEffect(
    () => () => {
      cancelled.current = true;
    },
    [],
  );

  const capture = useCallback(async () => {
    if (running.current || !camera.current) return;
    running.current = true;
    setFailed(false);
    setTaken(0);
    const uris: string[] = [];
    try {
      await wait(1200);
      for (let i = 0; i < shots; i++) {
        if (cancelled.current || !camera.current) return;
        const photo = await camera.current.takePictureAsync({ quality: 0.7, shutterSound: false });
        if (photo?.uri) uris.push(photo.uri);
        setTaken(uris.length);
        if (i < shots - 1) await wait(450);
      }
      if (uris.length < shots) {
        setFailed(true);
        return;
      }
      onDone(uris);
    } catch {
      setFailed(true);
    } finally {
      running.current = false;
    }
  }, [shots, onDone]);

  const onReady = useCallback(async () => {
    try {
      const sizes = (await camera.current?.getAvailablePictureSizesAsync()) ?? [];
      setPictureSize(pickPictureSize(sizes));
    } catch {
      // tamaño por omisión
    }
    setReady(true);
  }, []);

  useEffect(() => {
    if (!ready) return;
    const id = setTimeout(() => void capture(), 300);
    return () => clearTimeout(id);
  }, [ready, capture]);

  if (!permission) return <View style={styles.black} />;

  if (!permission.granted) {
    return (
      <SafeAreaView style={[styles.black, styles.center, { padding: spacing.xxl, gap: spacing.lg }]}>
        <Icon name="camera" size={64} color="#FFFFFF" />
        <AppText variant="title" style={styles.white}>
          Permite la cámara
        </AppText>
        <Button
          title={permission.canAskAgain ? 'Permitir cámara' : 'Abrir Ajustes'}
          icon="camera"
          size="lg"
          onPress={() => void (permission.canAskAgain ? requestPermission() : Linking.openSettings())}
          style={{ alignSelf: 'stretch' }}
        />
        <Button title="Cancelar" variant="ghost" onPress={onCancel} />
      </SafeAreaView>
    );
  }

  return (
    <View style={styles.black}>
      <CameraView ref={camera} style={StyleSheet.absoluteFill} facing="front" mirror={false} pictureSize={pictureSize} onCameraReady={() => void onReady()} />
      <SafeAreaView edges={['top', 'bottom']} style={styles.overlay}>
        <View style={styles.top}>
          <Pressable onPress={onCancel} accessibilityRole="button" accessibilityLabel="Cerrar" style={styles.round} hitSlop={10}>
            <Icon name="close" size={24} color="#FFFFFF" />
          </Pressable>
          <View style={styles.progressTrack} accessibilityRole="progressbar" accessibilityValue={{ min: 0, max: shots, now: taken }}>
            <View style={[styles.progressFill, { width: `${(taken / shots) * 100}%` }]} />
          </View>
        </View>

        <View style={styles.oval} pointerEvents="none" />

        <View style={styles.bottom}>
          {failed ? (
            <View style={styles.failCard}>
              <Icon name="refresh" size={44} color={brand.gold} />
              <AppText variant="heading" style={[styles.white, styles.centerText]}>
                No se tomaron las fotos
              </AppText>
              <Button title="Intentar de nuevo" icon="refresh" size="lg" onPress={() => void capture()} style={{ alignSelf: 'stretch' }} />
            </View>
          ) : (
            <>
              <Icon name="face" size={56} color="#FFFFFF" />
              <AppText variant="title" style={[styles.white, styles.centerText]} accessibilityLiveRegion="assertive">
                Mira al frente y no te muevas
              </AppText>
            </>
          )}
        </View>
      </SafeAreaView>
    </View>
  );
}

const styles = StyleSheet.create({
  hero: { alignItems: 'center', gap: spacing.md, paddingVertical: spacing.xl },
  bigIcon: { width: 120, height: 120, borderRadius: 60, alignItems: 'center', justifyContent: 'center' },
  tipIcon: { width: 52, height: 52, borderRadius: 26, alignItems: 'center', justifyContent: 'center' },
  centerText: { textAlign: 'center' },
  check: { width: 24, height: 24, borderRadius: 6, borderWidth: 2, alignItems: 'center', justifyContent: 'center' },
  black: { flex: 1, backgroundColor: '#000000' },
  center: { alignItems: 'center', justifyContent: 'center' },
  white: { color: '#FFFFFF' },
  overlay: { flex: 1, justifyContent: 'space-between', alignItems: 'center' },
  top: { flexDirection: 'row', alignItems: 'center', gap: spacing.md, paddingHorizontal: spacing.lg, paddingTop: spacing.sm, alignSelf: 'stretch' },
  round: { width: 48, height: 48, borderRadius: 24, backgroundColor: 'rgba(0,0,0,0.5)', alignItems: 'center', justifyContent: 'center' },
  progressTrack: { flex: 1, height: 10, borderRadius: 5, backgroundColor: 'rgba(255,255,255,0.3)', overflow: 'hidden' },
  progressFill: { height: 10, borderRadius: 5, backgroundColor: brand.gold },
  oval: { width: 250, height: 330, borderRadius: 165, borderWidth: 5, borderColor: brand.gold },
  bottom: { alignItems: 'center', gap: spacing.md, paddingHorizontal: spacing.xl, paddingBottom: spacing.xl, minHeight: 180, alignSelf: 'stretch', justifyContent: 'flex-end' },
  failCard: {
    alignSelf: 'stretch',
    alignItems: 'center',
    gap: spacing.md,
    backgroundColor: 'rgba(0,0,0,0.75)',
    borderRadius: radius.xl,
    padding: spacing.xl,
  },
});
