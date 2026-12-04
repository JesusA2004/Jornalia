/**
 * Identidad oficial MR LANA (docs/identidad/GUIA_MARCA_DIGITAL.md) y del
 * sistema Mr. Clock (logotipo mr.clock entregado por RH, dic-2026).
 *
 * Los archivos de `public/brand/` son recursos oficiales: el logotipo se usa
 * TAL CUAL (sin recolorear, rotar, distorsionar, sombras ni contornos).
 */
export const BRAND = {
    name: 'Mr. Clock',
    /** Nombre del sistema. */
    product: 'Mr. Clock',
    /** Logotipo del sistema mr.clock (único logo de la interfaz). */
    logoUrl: '/brand/mrclock.png',
    /** Proporción ancho/alto del logotipo. */
    logoRatio: 900 / 315,
    /** Ícono cuadrado (reloj de mr.clock) para la barra contraída. */
    iconMarkUrl: '/brand/mrclock-icon.png',
    /** Logotipo de la empresa (sólo documentos y reportes). */
    companyLogoUrl: '/brand/logo.svg',
    /** Logotipo del sistema mr.clock (PNG transparente, sin modificar). */
    clockLogoUrl: '/brand/mrclock.png',
    /** Proporción ancho/alto del logotipo mr.clock. */
    clockLogoRatio: 900 / 315,
    /** Ícono oficial: logotipo sobre el degradado de marca. */
    iconUrl: '/brand/icon-512.png',
    iconSmallUrl: '/brand/favicon-64.png',
    /** Personaje (uso moderado: login, estados vacíos, bienvenida). */
    mascotGreetingUrl: '/brand/personaje-saludo.webp',
    mascotPresentingUrl: '/brand/personaje-presenta.webp',
} as const;

export const APP_TITLE = BRAND.product;
