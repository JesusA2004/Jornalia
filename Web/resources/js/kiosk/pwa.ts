/**
 * PWA del kiosco: agrega el manifiesto y registra el service worker SÓLO en las
 * páginas del kiosco (alcance `/kiosco`). El resto del panel no se instala ni se
 * cachea. El service worker lo genera vite-plugin-pwa (Workbox) y Laravel lo sirve
 * en `/kiosco-sw.js` (routes/kiosco-pwa.php).
 */
export const KIOSK_SCOPE = '/kiosco';

export function installKioskPwa(): void {
    if (
        typeof window === 'undefined' ||
        !window.location.pathname.startsWith(KIOSK_SCOPE)
    ) {
        return;
    }
    if (!document.querySelector('link[rel="manifest"]')) {
        const link = document.createElement('link');
        link.rel = 'manifest';
        link.href = '/kiosco.webmanifest';
        document.head.appendChild(link);
    }
    if (!document.querySelector('meta[name="theme-color"]')) {
        const meta = document.createElement('meta');
        meta.name = 'theme-color';
        meta.content = '#000000';
        document.head.appendChild(meta);
    }
    if (
        'serviceWorker' in navigator &&
        window.isSecureContext &&
        import.meta.env.PROD
    ) {
        void navigator.serviceWorker
            .register('/kiosco-sw.js', { scope: KIOSK_SCOPE })
            .catch(() => undefined);
    }
}
