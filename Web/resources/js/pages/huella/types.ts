export type FingerprintRow = {
    id: number;
    finger: number;
    finger_label: string;
    status: 'active' | 'revoked';
    active: boolean;
    capture_count: number;
    minutiae: number[];
    consent_at: string;
    consent_document: string | null;
    authorized_by: string | null;
    revoked_at: string | null;
    revoked_by: string | null;
    revocation_reason: string | null;
    template_erased_at: string | null;
};

export type FingerprintPageProps = {
    employee: {
        id: number;
        full_name: string;
        employee_number: string;
        branch: string | null;
    };
    consentDocument: { title: string; version: string | null } | null;
    enrollments: FingerprintRow[];
};
