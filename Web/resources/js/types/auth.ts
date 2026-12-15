export type User = {
    id: number;
    name: string;
    /** `null` para quien entra con usuario «Nombre Apellido». */
    email: string | null;
    username?: string | null;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
};
