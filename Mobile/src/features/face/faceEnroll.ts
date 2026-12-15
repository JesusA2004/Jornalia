import type { FaceEnrollmentStatus } from '@/types/contracts';

import type { IconName } from '@/components/ui/Icon';

/**
 * Registro del rostro desde la app (revisión remota de RH). Lógica pura:
 * cuántas fotos tomar, armado del multipart y presentación del estado.
 * La app no decide nada: el servidor valida la prueba de vida y RH aprueba.
 */

/** Fotos a tomar: la primera de frente (es la que ve RH). */
export function enrollShots(status: Pick<FaceEnrollmentStatus, 'min_frames' | 'max_frames'>): number {
  return Math.max(status.min_frames, Math.min(4, status.max_frames));
}

export type EnrollPart = [name: string, value: string | { uri: string; name: string; type: string }];

/** Partes de POST /face-enrollment: client_uuid, consent_document_id, consent, frames[]. */
export function buildEnrollParts(clientUuid: string, consentDocumentId: number, uris: string[]): EnrollPart[] {
  const parts: EnrollPart[] = [
    ['client_uuid', clientUuid],
    ['consent_document_id', String(consentDocumentId)],
    ['consent', '1'],
  ];
  uris.forEach((uri, i) => parts.push(['frames[]', { uri, name: `rostro-${i + 1}.jpg`, type: 'image/jpeg' }]));
  return parts;
}

export function enrollFormData(parts: EnrollPart[]): FormData {
  const form = new FormData();
  // React Native acepta { uri, name, type } como archivo.
  for (const [k, v] of parts) form.append(k, v as unknown as Blob);
  return form;
}

export type EnrollTone = 'success' | 'warning' | 'danger' | 'neutral' | 'info';

/** Texto corto e ícono para la fila de Perfil. */
export function enrollmentRow(status: FaceEnrollmentStatus | null | undefined): { title: string; subtitle: string; icon: IconName; tone: EnrollTone; canRegister: boolean } {
  if (!status) return { title: 'Mi rostro', subtitle: '…', icon: 'face', tone: 'neutral', canRegister: false };
  if (status.state === 'active') return { title: 'Mi rostro', subtitle: 'Registrado', icon: 'face', tone: 'success', canRegister: status.available };
  if (status.state === 'pending_review') return { title: 'Mi rostro', subtitle: 'En revisión de RH', icon: 'pending', tone: 'warning', canRegister: status.available };
  if (!status.available) return { title: 'Mi rostro', subtitle: 'No disponible', icon: 'face', tone: 'neutral', canRegister: false };
  if (status.state === 'rejected') return { title: 'Registrar mi rostro', subtitle: 'Rechazado: vuelve a intentarlo', icon: 'face', tone: 'danger', canRegister: true };
  return { title: 'Registrar mi rostro', subtitle: 'Para marcar con tu cara', icon: 'face', tone: 'info', canRegister: true };
}
