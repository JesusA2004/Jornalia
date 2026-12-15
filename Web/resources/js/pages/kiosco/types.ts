/**
 * Tipos del kiosco web. Reflejan `Kiosk*` de packages/contracts/src/api.ts
 * (la web no importa el paquete de contratos).
 */
export type PunchType = 'clock_in' | 'break_start' | 'break_end' | 'clock_out';

export type KioskStatus = {
    id: string;
    name: string;
    status: 'pending' | 'active' | 'revoked';
    branch: { id: number; name: string } | null;
    organization: {
        id: number;
        name: string | null;
        timezone: string | null;
    };
    server_time: string;
};

export type KioskIdentity = {
    employee_name: string;
    next_type: PunchType;
    next_label: string;
    allowed: PunchType[];
    face_required: boolean;
};

export type KioskRollCallRoster = {
    manager_name: string;
    notice: { text: string; sha256: string; version: string | null };
    employees: {
        id: number;
        employee_number: string;
        name: string;
        next_type: PunchType;
        next_label: string;
        allowed: PunchType[];
    }[];
};

export type KioskPunchReceipt = {
    id: string;
    client_uuid: string;
    type: PunchType;
    server_time: string;
    status: string;
    employee_name: string;
    duplicate: boolean;
    recorded_by_manager?: boolean;
};

export type FaceChallenge = {
    id: string;
    steps: { code: string; label: string }[];
    expires_at: string;
};

/** Credenciales de quien se identifica en el kiosco (colaborador o gerente). */
export type KioskCredentials = { employee_number: string; pin: string };

/**
 * Marcaje listo para enviar. Lleva su propio `client_uuid` (idempotencia) para
 * poder reintentarse o encolarse sin duplicar.
 */
export type PendingPunch =
    | {
          kind: 'self';
          client_uuid: string;
          device_time: string;
          timezone: string;
          type: PunchType;
          credentials: KioskCredentials;
          face_verification_id?: string | null;
      }
    | {
          kind: 'roll_call';
          client_uuid: string;
          device_time: string;
          timezone: string;
          type: PunchType;
          credentials: KioskCredentials;
          employee_id: number;
          notice_sha256: string;
      };

export const PUNCH_LABELS: Record<PunchType, string> = {
    clock_in: 'Entrada',
    break_start: 'Salida a comida',
    break_end: 'Regreso de comida',
    clock_out: 'Salida',
};

export const PUNCH_ORDER: PunchType[] = [
    'clock_in',
    'break_start',
    'break_end',
    'clock_out',
];
