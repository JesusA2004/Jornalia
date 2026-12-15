import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins } from 'vite-plus';
import { VitePWA } from 'vite-plugin-pwa';

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            refresh: true,
            fonts: [
                // Interfaz Mr. Clock (diseño aprobado por RH): Inter (OFL)
                // para texto, títulos y cifras tabulares.
                bunny('Inter', {
                    weights: [400, 500, 600, 700],
                    subsets: ['latin', 'latin-ext'],
                    display: 'swap',
                }),
            ],
        }),
        inertia(),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        wayfinder({
            formVariants: true,
        }),
        // PWA SÓLO del kiosco de sucursal: Laravel sirve el SW en /kiosco-sw.js con
        // alcance /kiosco (routes/kiosco-pwa.php); el manifiesto lo agrega
        // resources/js/kiosk/pwa.ts. Sin precarga del panel: caché en ejecución.
        VitePWA({
            injectRegister: false,
            manifest: false,
            strategies: 'generateSW',
            filename: 'kiosk-sw.js',
            workbox: {
                inlineWorkboxRuntime: true,
                globPatterns: [],
                navigateFallback: null,
                cleanupOutdatedCaches: true,
                clientsClaim: true,
                skipWaiting: true,
                runtimeCaching: [
                    {
                        // Pantalla del kiosco (pública, sin sesión): red primero,
                        // copia local sin internet. Las páginas con sesión
                        // (p. ej. el diagnóstico) no se guardan.
                        urlPattern: ({ request, url }) =>
                            request.mode === 'navigate' &&
                            url.pathname === '/kiosco',
                        handler: 'NetworkFirst',
                        options: {
                            cacheName: 'mrclock-kiosco-paginas',
                            networkTimeoutSeconds: 4,
                            expiration: { maxEntries: 10 },
                        },
                    },
                    {
                        // JS/CSS/fuentes con hash: inmutables.
                        urlPattern: ({ url }) =>
                            url.pathname.startsWith('/build/assets/'),
                        handler: 'CacheFirst',
                        options: {
                            cacheName: 'mrclock-kiosco-recursos',
                            expiration: {
                                maxEntries: 300,
                                maxAgeSeconds: 60 * 60 * 24 * 30,
                            },
                        },
                    },
                    {
                        urlPattern: ({ url }) =>
                            url.pathname === '/kiosco.webmanifest' ||
                            url.pathname.startsWith('/brand/') ||
                            url.pathname === '/apple-touch-icon.png',
                        handler: 'StaleWhileRevalidate',
                        options: { cacheName: 'mrclock-kiosco-marca' },
                    },
                ],
            },
        }),
    ]),
    server: {
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/vendor/**',
                // Artefactos de Playwright (capturas, trazas, sesión): no deben recargar la app.
                '**/tests/e2e/.*/**',
            ],
        },
    },
    lint: {
        ignorePatterns: [
            'vendor/**',
            'node_modules/**',
            'public/**',
            'bootstrap/ssr/**',
            'tests/e2e/.*/**',
            'tailwind.config.js',
            'resources/js/actions/**',
            'resources/js/components/ui/*',
            'resources/js/routes/**',
            'resources/js/wayfinder/**',
        ],
        options: {
            denyWarnings: true,
            typeAware: true,
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: 'css',
        ignorePatterns: [
            '.github/**',
            'composer.json',
            'resources/js/components/ui/*',
            'resources/views/mail/*',
        ],
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            stylesheet: 'resources/css/app.css',
        },
    },
});
