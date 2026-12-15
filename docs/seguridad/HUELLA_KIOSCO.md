# Huella digital en el kiosco de sucursal

Diseño técnico, privacidad y licencias. Instalación y prueba física:
[despliegue/KIOSCO_HUELLA_SUCURSAL.md](../despliegue/KIOSCO_HUELLA_SUCURSAL.md).

**Estado:** backend, API, almacenamiento local, cola sin conexión y PWA probados con
pruebas automatizadas; **captura real con el lector pendiente de prueba física**.

## Flujo

1. **Captura** (navegador, WebUSB): `resources/js/kiosk/fingerprint/uru4000-lgpl/` habla el
   protocolo USB del U.are.U (registros, interrupciones, imagen 384×290, descifrado de la
   variante cifrada). La imagen sólo existe en memoria y se borra tras extraer minucias.
2. **Plantilla** `mrclock-minutiae-v1`: coordenadas, ángulo, tipo y calidad de minucias
   (`template.ts`); no permite reconstruir la imagen.
3. **Registro** (kiosco activado): colaborador (número + NIP) acepta el consentimiento
   vigente (`HUELLA`, o `BIOMETRIA` si no existe); autoriza un usuario con
   `fingerprints.enroll` y la sucursal en su alcance; 3 capturas por dedo, máx. 2 dedos.
   Servidor: `FingerprintEnrollmentService`; plantillas con cast `encrypted:array`
   (APP_KEY), ocultas en serialización; bitácora `biometrics.fingerprint.*`.
4. **Descarga**: `GET /api/v1/kiosk/fingerprints` (token del kiosco) devuelve sólo las
   plantillas activas de colaboradores asignados hoy a la sucursal del kiosco. Es una foto
   completa: lo revocado desaparece en la siguiente conexión.
5. **Clave del kiosco**: `POST /api/v1/kiosk/fingerprints/key` entrega 32 bytes UNA vez por
   activación. El navegador deriva con HKDF-SHA256 dos `CryptoKey` **no exportables**:
   AES-GCM 256 (`mrclock-kiosk-store`, cifra IndexedDB) y HMAC-SHA256
   (`mrclock-kiosk-hmac`, firma marcajes). En servidor el secreto queda cifrado
   (`kiosk_fingerprint_keys`).
6. **Identificación 1:N local** (`identify.ts`, `matcher.ts`): mejor puntaje de las 3
   capturas por dedo; si dos personas superan el umbral el resultado es ambiguo y no marca.
7. **Marcaje**: cola Dexie con `client_uuid`, firma HMAC sobre
   `client_uuid|type|device_time|enrollment_id|kiosk_id|score`. `POST
   /api/v1/kiosk/fingerprints/punches` verifica la firma, el puntaje mínimo
   (`FINGERPRINT_MIN_SCORE`), la vigencia de la huella (revocada: sólo lo capturado sin
   conexión antes de la revocación) y la sucursal, y escribe con `PunchRecorder`
   (`auth_method = kiosk_fingerprint`, secuencia, `DailyPunchLimit`, documentos, cadena de
   integridad, hora oficial con `OfficialTimeResolver`). Idempotente.
8. **Reactivación**: la clave nueva sustituye a la anterior; la cola pendiente se vuelve a
   cifrar con la nueva y lo capturado antes de la reactivación se acepta con la clave
   anterior (sólo si su hora es previa a la activación actual).
9. **Dispositivos**: el kiosco reporta estado del lector, firmware, pendientes y plantillas
   (`POST /api/v1/kiosk/fingerprints/status` → `kiosks.fingerprint_reader`).

Política facial: la huella es prueba biométrica de presencia en el kiosco, por lo que un
marcaje por huella no exige además verificación facial aunque la política la pida.

## Privacidad (LFPDPPP)

- Dato personal sensible: consentimiento expreso con hash del documento aceptado.
- Nunca se guardan imágenes de huella (ni en servidor ni en el kiosco).
- Revocar: estatus `revoked` (la plantilla deja de descargarse).
- **Cancelación ARCO**: se vacía `templates` y se registra `template_erased_at` —
  excepción legal documentada a «nada se borra», igual que la plantilla facial. El
  registro y su bitácora se conservan.
- IndexedDB del kiosco es caché cifrada; revocar el kiosco borra las plantillas locales en
  la siguiente respuesta 401.

## Umbrales (calibrar en la prueba física)

| Parámetro | Valor inicial | Dónde |
|---|---|---|
| Puntaje de coincidencia | 40 (0–100, `100·m/√(n₁·n₂)`) | `matcher.ts` `DEFAULT_THRESHOLD` |
| Pares mínimos | 12 | `matcher.ts` `MIN_PAIRS` |
| Calidad mínima de captura | 45 / 100 | `reader.ts` `MIN_QUALITY` |
| Minucias mínimas | 12 | `reader.ts` `MIN_MINUTIAE`, `FINGERPRINT_MIN_MINUTIAE` |
| Puntaje mínimo en servidor | 30 | `FINGERPRINT_MIN_SCORE` (debe ser ≤ umbral del kiosco) |

Objetivo: FMR ≈ 1/10 000 con FNMR ≤ 5 %. Los valores iniciales sólo se validaron con
imágenes sintéticas (genuina 93 vs. impostora 14); la calibración real está en el
checklist de la guía de despliegue.

## NBIS (WebAssembly)

`wasm/build-nbis.sh` compila NIST mindtct + bozorth3 (dominio público) con Emscripten
(imagen Docker `emscripten/emsdk`) y `wasm/nbis.ts` lo carga si existe
`/build/nbis/nbis.js`. **No compilado**: la PC de desarrollo no tiene Emscripten; mientras
tanto se usa la implementación TypeScript.

## Licencias

| Componente | Uso | Licencia | Notas |
|---|---|---|---|
| libfprint `uru4000.c` (D. Drake, T. Teräs) | Referencia del protocolo USB | LGPL-2.1-or-later | La lógica portada vive en `uru4000-lgpl/` con su `LICENSE` (LGPL-2.1), se carga con `import()` como chunk separado y conserva el aviso `@license`. El resto del kiosco no deriva de él. |
| Extracción y comparación TS (`minutiae.ts`, `matcher.ts`) | Minucias | Propia del proyecto | Implementación original (sin código de NBIS ni libfprint). |
| NIST NBIS (mindtct, bozorth3) | Opcional, WASM | Dominio público (EE. UU.) | Sólo si se compila con `build-nbis.sh`. |
| Dexie.js 4 | IndexedDB | Apache-2.0 | Dependencia de ejecución. |
| vite-plugin-pwa 2 | Generación del service worker | MIT | Sólo de compilación. |
| Workbox 7 (workbox-build / workbox-window) | Runtime del service worker (incrustado) | MIT | |
| Zadig | Instalar WinUSB en la PC | GPL-3.0 | Herramienta externa; no se distribuye. |
| Especificación WebUSB (WICG) | API del navegador | — | Chrome/Edge. |
