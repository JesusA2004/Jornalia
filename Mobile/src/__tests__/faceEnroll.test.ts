import { buildEnrollParts, enrollmentRow, enrollShots } from '@/features/face/faceEnroll';
import { routeForNotification } from '@/features/notifications/routing';
import type { FaceEnrollmentStatus } from '@/types/contracts';

const base: FaceEnrollmentStatus = {
  available: true,
  state: 'none',
  submitted_at: null,
  reviewed_at: null,
  rejection_reason: null,
  consent_document: { id: 7, code: 'BIOMETRIA', title: 'Consentimiento', version: '1.0', body_markdown: 'Texto', sha256: 'a'.repeat(64) },
  min_frames: 3,
  max_frames: 10,
};

describe('registro de rostro desde la app', () => {
  it('toma entre el mínimo del servidor y 4 fotos', () => {
    expect(enrollShots(base)).toBe(4);
    expect(enrollShots({ min_frames: 5, max_frames: 10 })).toBe(5);
    expect(enrollShots({ min_frames: 3, max_frames: 3 })).toBe(3);
  });

  it('arma el multipart con consentimiento y la primera foto de frente', () => {
    const parts = buildEnrollParts('uuid-1', 7, ['file:///a.jpg', 'file:///b.jpg', 'file:///c.jpg']);
    expect(parts.slice(0, 3)).toEqual([
      ['client_uuid', 'uuid-1'],
      ['consent_document_id', '7'],
      ['consent', '1'],
    ]);
    expect(parts.filter(([k]) => k === 'frames[]')).toHaveLength(3);
    expect(parts[3]).toEqual(['frames[]', { uri: 'file:///a.jpg', name: 'rostro-1.jpg', type: 'image/jpeg' }]);
  });

  it('describe cada estado en una línea', () => {
    expect(enrollmentRow(base)).toMatchObject({ title: 'Registrar mi rostro', canRegister: true });
    expect(enrollmentRow({ ...base, state: 'pending_review' })).toMatchObject({ subtitle: 'En revisión de RH', tone: 'warning' });
    expect(enrollmentRow({ ...base, state: 'rejected', rejection_reason: 'Foto borrosa' })).toMatchObject({ tone: 'danger', canRegister: true });
    expect(enrollmentRow({ ...base, state: 'active' })).toMatchObject({ subtitle: 'Registrado', tone: 'success' });
    expect(enrollmentRow({ ...base, available: false })).toMatchObject({ subtitle: 'No disponible', canRegister: false });
  });

  it('el aviso de revisión abre la pantalla del rostro', () => {
    expect(routeForNotification('face.approved', { enrollment_id: '3', status: 'approved' })).toEqual({ pathname: '/registrar-rostro' });
    expect(routeForNotification('face.rejected', {})).toEqual({ pathname: '/registrar-rostro' });
  });
});
