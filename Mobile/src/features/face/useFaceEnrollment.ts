import { useQuery } from '@/hooks/useQuery';
import { api } from '@/services/container';

/** GET /face-enrollment: estado del registro de rostro desde la app. */
export function useFaceEnrollment(enabled = true) {
  return useQuery(() => api.faceEnrollment.status(), [], { enabled });
}
