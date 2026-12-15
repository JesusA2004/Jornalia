export type FaceEnrollmentRow = {
    id: number;
    status: 'active' | 'revoked' | 'pending' | 'rejected';
    active: boolean;
    provider: string;
    template_version: string | null;
    consent_at: string | null;
    consent_document: string | null;
    consent_document_sha256: string | null;
    identity_verified_by: string | null;
    revoked_at: string | null;
    revoked_by: string | null;
    revocation_reason: string | null;
    template_erased_at: string | null;
    liveness_score: number | null;
    source: 'web' | 'app';
    reviewed_by: string | null;
    reviewed_at: string | null;
    rejection_reason: string | null;
};

/** Registro enviado desde la app, en espera de revisión remota. */
export type FaceReview = {
    id: number;
    submitted_at: string | null;
    device: string | null;
    liveness_score: number | null;
    has_photo: boolean;
    /** Motivo por el que el usuario actual no puede revisar (p. ej. su propio rostro). */
    blocker: string | null;
};

export type FaceEnrollmentPageProps = {
    employee: {
        id: number;
        full_name: string;
        employee_number: string;
        branch: string | null;
        position: string | null;
    };
    review: FaceReview | null;
    service: { available: boolean; provider: string | null };
    consentDocument: {
        id: number;
        title: string;
        version: string;
        sha256: string;
    } | null;
    enrollments: FaceEnrollmentRow[];
    limits: { min_frames: number; max_frames: number };
};
