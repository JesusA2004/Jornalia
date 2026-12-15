import { describe, expect, it } from 'vite-plus/test';
import { importKioskSecret, seal, signHex, unseal } from './crypto';

// 32 bytes 0x01 en base64.
const SECRET = btoa(
    String.fromCharCode(...Array.from({ length: 32 }, () => 1)),
);

describe('claves del kiosco', () => {
    it('firma igual que el servidor (HKDF + HMAC-SHA256)', async () => {
        const keys = await importKioskSecret(SECRET);
        // Vector calculado con PHP: hash_hmac('sha256', 'a|b', hash_hkdf('sha256', 32×0x01, 32, 'mrclock-kiosk-hmac', '')).
        expect(await signHex(keys.hmac, 'a|b')).toBe(
            '9add6234911edf08c8fe4bb82563c2a56c1bf5115446698691b1a9dad26d3745',
        );
    });

    it('las claves no son exportables y cifran/descifran con AES-GCM', async () => {
        const keys = await importKioskSecret(SECRET);
        expect(keys.store.extractable).toBe(false);
        expect(keys.hmac.extractable).toBe(false);
        const sealed = await seal(keys.store, { a: [1, 2, 3] });
        expect(await unseal(keys.store, sealed)).toEqual({ a: [1, 2, 3] });

        const other = await importKioskSecret(
            btoa(String.fromCharCode(...Array.from({ length: 32 }, () => 2))),
        );
        await expect(unseal(other.store, sealed)).rejects.toThrow();
    });
});
