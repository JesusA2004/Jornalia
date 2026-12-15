# Kiosco con huella en sucursal (U.are.U 4500 por WebUSB)

Guía para instalar el kiosco web de Mr. Clock como aplicación (PWA) en la PC de la
sucursal y usar el lector DigitalPersona U.are.U 4500 **sin** TimeWork, sin
DigitalPersona Lite Client y sin SDK de pago.

> **Estado:** programado con base en la documentación y el código de referencia
> (libfprint `uru4000`). **Pendiente de prueba física** con el lector: hasta completar
> el checklist de abajo no se declara funcional la captura real.

## Requisitos

| Elemento | Requisito |
|---|---|
| PC | Windows 10/11, puerto USB libre. |
| Navegador | Google Chrome o Microsoft Edge actualizados (WebUSB). Firefox y Safari **no** sirven. |
| Sitio | El sistema en **HTTPS** (WebUSB y el service worker no funcionan en HTTP, salvo `localhost`). |
| Lector | DigitalPersona U.are.U 4500 (USB `05BA:000A`). También 4000B (`05BA:000A`) y 4000 (`05BA:0007`). |
| Permisos web | Para diagnóstico: usuario con `devices.kiosk`. Para registrar huellas: gerente o RH con `fingerprints.enroll`. |

## 1. Controlador WinUSB con Zadig (una vez por PC)

Windows entrega el lector al controlador de DigitalPersona; el navegador sólo puede
usarlo si está en **WinUSB**.

1. Cierra y, si existe, desinstala TimeWork y DigitalPersona Lite Client / One Touch
   (si siguen instalados volverán a tomar el lector).
2. Descarga Zadig desde <https://zadig.akeo.ie/> (GPL-3.0, gratuito). Ejecútalo como
   administrador.
3. Menú **Options › List All Devices**.
4. Elige el dispositivo **U.are.U® 4500 Fingerprint Reader** (USB ID `05BA 000A`).
   Revisa el ID: no cambies el controlador de teclado, ratón u otros dispositivos.
5. En el controlador de destino selecciona **WinUSB** y pulsa **Replace Driver**
   (o **Install Driver**). Espera el mensaje de éxito.
6. Desconecta y vuelve a conectar el lector.

Para regresar al controlador original: Administrador de dispositivos › el lector ›
Actualizar controlador › elegir el de DigitalPersona (o reinstalar su software).

## 2. Diagnóstico del lector

1. Inicia sesión en Mr. Clock con un usuario con `devices.kiosk` y abre
   **`/kiosco/diagnostico-huella`**.
2. Pulsa **Autorizar lector** y elige el U.are.U en la ventana de Chrome/Edge (sólo la
   primera vez; el permiso queda guardado para el sitio).
3. Debe mostrar modelo, producto `05BA:000A`, firmware y hardware, y el estado **Listo**.
4. **Capturar**: coloca el dedo → aparece la imagen con las minucias (azul: terminación,
   ámbar: bifurcación), la calidad, el número de minucias, si llegó cifrada y el tiempo.
5. La imagen sólo vive en esa pantalla: no se envía ni se guarda.

## 3. Instalar la PWA del kiosco

1. En la PC de la sucursal abre **`https://<dominio>/kiosco`** en Chrome o Edge.
2. Activa el kiosco con el código de **Dispositivos › Kioscos** (un solo uso, 48 h).
3. Menú del navegador › **Instalar Mr. Clock Kiosco** (o el ícono de instalar en la
   barra de direcciones). Se abre a pantalla completa y sólo controla `/kiosco`.
4. Al activarse, el kiosco pide su clave de huella (una sola vez por activación), la
   guarda como clave no exportable y descarga las plantillas de **su** sucursal.
5. Recomendado: iniciar la PWA con Windows (Configuración › Aplicaciones › Inicio) y
   desactivar la suspensión del USB (Opciones de energía › Suspensión selectiva de USB).

### Sin internet

- Las páginas del kiosco y sus archivos quedan en la caché del service worker.
- La identificación es local (1:N contra las plantillas de la sucursal en IndexedDB,
  cifradas con AES-GCM).
- Cada marcaje se guarda firmado (HMAC del kiosco) en la cola local y se muestra
  **«N pendientes de sincronizar»**. Al volver la red se envía solo, sin duplicados
  (`client_uuid`). El kiosco nunca muestra «confirmado» sin respuesta del servidor.
- La hora oficial la decide el servidor (`OfficialTimeResolver`): hora del equipo si es
  coherente; si no, recepción y «hora por revisar».

## 4. Registrar huellas (en el kiosco activado)

1. El colaborador escribe su número y NIP y **lee y acepta** el consentimiento de
   huella vigente (Documentos › clave `HUELLA`; si no existe, `BIOMETRIA`).
2. El gerente o RH autoriza con su número y NIP (`fingerprints.enroll`, sucursal a su
   cargo). Nadie autoriza su propio registro.
3. 3 capturas por dedo, 1–2 dedos (se recomienda índice derecho e índice izquierdo).
4. RH revoca o cancela (ARCO) en **Colaboradores › expediente › Huella**
   (`/colaboradores/{id}/huella`). El kiosco quita la huella en su siguiente conexión.

## 5. Checklist de la prueba física (calibración)

Registrar resultados en `docs/PROGRESO_IMPLEMENTACION.md` (fecha, sucursal, PC,
navegador y versión, firmware del lector).

| # | Prueba | Qué medir / esperado |
|---|---|---|
| 1 | Zadig → WinUSB | El lector aparece en Administrador de dispositivos como WinUSB. |
| 2 | Detección | Diagnóstico muestra `05BA:000A`, firmware y **Listo** en < 3 s. |
| 3 | Desconectar / reconectar | Pasa a «Sin lector» y vuelve a «Listo» sin recargar. |
| 4 | Estados | «Coloca el dedo» → «Leyendo…» → «Levanta el dedo» → «Listo». |
| 5 | Imagen | Huella reconocible, crestas oscuras, sin bandas. Anotar si llega **cifrada** y si se ve bien tras descifrar. Si se ve invertida o volteada, anotarlo (ajuste en `protocol.ts`). |
| 6 | Calidad | 10 capturas de 5 personas: calidad y minucias por captura (esperado: calidad ≥ 45 y ≥ 12 minucias con dedo bien colocado). |
| 7 | Tiempo | Captura + extracción < 1.5 s en la PC de sucursal. |
| 8 | Genuinos | «Comparar A y B»: 20 pares del **mismo** dedo (distintas colocaciones). Anotar puntaje y pares. |
| 9 | Impostores | 100+ pares de dedos **distintos** (personas distintas). Anotar el puntaje máximo. |
| 10 | Umbral | Elegir el umbral más bajo con **0 impostores aceptados** en la prueba 9 y margen (FMR objetivo ≈ 1/10 000; con 100 pares sólo se verifica el orden de magnitud, ampliar con el tiempo). Verificar que ≥ 95 % de genuinos lo superan (FNMR ≤ 5 %). |
| 11 | Configurar | Ajustar `DEFAULT_THRESHOLD` / `MIN_PAIRS` (`matcher.ts`), `MIN_QUALITY` / `MIN_MINUTIAE` (`reader.ts`) y en el servidor `FINGERPRINT_MIN_SCORE` (≤ umbral del kiosco). Compilar y desplegar. |
| 12 | Registro | Registrar 2 dedos de 3 colaboradores con consentimiento y autorización. |
| 13 | 1:N | Cada uno marca 5 veces: identificado correctamente; un dedo no registrado no marca. |
| 14 | 4 marcajes | Entrada → salida a comida → regreso → salida propuestos en orden; el 5.º se rechaza. |
| 15 | Sin internet | Desconectar la red: marcar 3 veces, ver «3 pendientes»; reconectar: se envían solos y aparecen en Asistencias con su hora. Reenviar no duplica. |
| 16 | Revocación | Revocar una huella en la web: tras la siguiente sincronización ya no marca. |
| 17 | Reinicio | Reiniciar la PC: la PWA abre, el lector se reconecta sin pedir permiso. |

### Si algo falla

| Síntoma | Causa probable |
|---|---|
| «Windows no permite usar el lector» | Falta WinUSB (Zadig) u otro programa tiene el lector abierto. |
| No aparece en «Autorizar lector» | Navegador sin WebUSB, sitio sin HTTPS o lector en otro controlador. |
| «El lector no encendió» | Reconectar el lector; probar otro puerto USB (no hubs sin alimentación). |
| Imagen con ruido aleatorio | Variante cifrada: revisar el descifrado (anotar firmware) — ver `uru4000-lgpl/protocol.ts`. |
