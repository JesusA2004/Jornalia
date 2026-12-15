import type { SelectOption } from '@/types';

/** Estado mostrado de un sistema conectado. */
export type ClientStatus = 'active' | 'expired' | 'revoked';

export type WebhookDelivery = {
    id: number;
    event: string;
    status: 'pending' | 'delivered' | 'failed';
    attempts: number;
    response_status: number | null;
    error: string | null;
    is_test: boolean;
    created_at: string;
};

export type ApiClientRow = {
    id: number;
    name: string;
    description: string | null;
    status: ClientStatus;
    scopes: string[];
    token_prefix: string;
    token_rotated_at: string | null;
    allowed_ips: string[];
    rate_limit_per_minute: number | null;
    effective_rate_limit: number;
    expires_at: string | null;
    last_used_at: string | null;
    last_used_ip: string | null;
    request_count: number;
    responsible: { id: number; name: string } | null;
    created_by: string | null;
    created_at: string;
    revoked_at: string | null;
    revoked_by: string | null;
    revoke_reason: string | null;
    webhook: {
        enabled: boolean;
        url: string | null;
        events: string[];
        has_secret: boolean;
    };
    deliveries: WebhookDelivery[];
    usage: { date: string; requests: number; errors: number }[];
};

export type ScopeGroup = {
    group: string;
    label: string;
    scopes: {
        value: string;
        label: string;
        write: boolean;
        sensitive: boolean;
    }[];
};

export type WebhookEventOption = {
    value: string;
    label: string;
    scope: string;
};

export type ApiClientsProps = {
    can: { manage: boolean };
    clients: ApiClientRow[];
    scopes: ScopeGroup[];
    events: WebhookEventOption[];
    responsible_options: SelectOption[];
    default_rate_limit: number;
    base_url: string;
    token: { client_id: number; name: string; token: string } | null;
    webhook_secret: { client_id: number; name: string; secret: string } | null;
};

/** API de personal (contrato de People). El token nunca llega al navegador. */
export type PersonnelApiStatus = {
    configured: boolean;
    /** `organization` = guardada desde la web; `environment` = .env del servidor. */
    origin: 'organization' | 'environment' | null;
    base_url: string | null;
    has_token: boolean;
    is_active: boolean;
    updated_at: string | null;
    last_test: {
        at: string;
        ok: boolean;
        message: string | null;
        count: number | null;
        fields: string[];
    } | null;
    accepted_fields: string[];
};
