# Progreso de implementación — estado real

Actualizado: 2026-11-24 (fase 2 de la Revisión RH, rama `cierre/revision-rh`). Sólo se marca «probado» lo que se ejecutó de verdad. Requerimiento por requerimiento: [Trazabilidad](cierre/TRAZABILIDAD_REVISION_RH.md). Pendientes y aprobaciones: [Cierre técnico](cierre/CIERRE_TECNICO.md).

## Correcciones de RH para la puesta en marcha (4-dic-2026)

Origen: reporte «Mr. Clock: correcciones para la puesta en marcha» (Gerencia de RH, 2-dic-2026). Sólo pruebas puntuales por módulo (sin suite completa); **las pantallas no se han revisado aún en navegador contra las capturas**.

| Ficha | Qué se hizo | Pruebas puntuales (resultado real) |
|---|---|---|
| Marca | Sistema renombrado a «Mr. Clock»; barra lateral con logos Mr. Lana + mr.clock; reportes (PDF y Excel) sólo con el logotipo de Mr. Clock (15-dic); tipografía Inter. | — (build ok) |
| Roles | Rol «Administrador general» con todos los permisos (única excepción a la separación de funciones). | `GeneralAdminTest`, `RolesAndAccessTest`: 14/14 |
| 01–02 | «Nueva incidencia»: incapacidad (folio IMSS, ST-7 en riesgo de trabajo), permisos por hora con hora autorizada (justifica retardo/salida sin tocar marcajes), falta justificada, falta por sanción (acta, máx. 8 días), omisión → rectificación con firma. Persona que autoriza obligatoria. | `IncidenceCaptureTest` 9/9, `IncidencesTest` 7/7, `ApprovalsTest` 10/10, `AttendanceEngineEdgeCasesTest` 10/10 |
| 03 | Colaboradores: pestañas con conteo, departamento/grupo, filtros, alta con subdepartamento/área/grupo, edición en grupo con bitácora, «Cargar desde People» con vista previa. | `EmployeesFicha03Test` 5/5 + 58 relacionadas |
| 04 | Asistencias › Por colaborador: hoja por día, horario y políticas, resumen, «+ Capturar incidencia». | `AttendanceByEmployeeTest` 4/4 |
| 05–06 | Reportes: 7 tarjetas, filtros comunes, «Entradas y salidas del día», «Lista semanal para firma» (PDF por lote, folio y sello, control de firma con escaneo), «Reporte para inspección laboral»; NOI con festivo laborado. | `tests/Feature/Reports` + `ReportsAndDashboardTest`: 48 pasan, 1 omitida |
| Reportes | «Registro de asistencia» (formato TimeWork de RH): PDF carta por colaborador con pares entrada/salida, estado, tiempo, saldo, retardo y salida anticipada, totales, % asistencia, firma y leyenda; paginación por colaborador. Revisado contra los PDF de referencia (15-dic). | `AttendanceRecordTest` 3/3, `ReportsIndexF05Test` 6/6, `WeeklySheetTest`, `ReportsModuleTest` |
| 07 | Configuración › Días festivos: carga LFT art. 74, «Por confirmar», aplicar por sucursal, alerta de Cumplimiento al 1-dic. | `HolidaysOfficialLoadTest` 4/4 y festivos 7/7 |
| API | Integraciones › Sistemas conectados: tokens por sistema con scopes, webhooks firmados. Ver [api/INTEGRACIONES.md](api/INTEGRACIONES.md). | `tests/Feature/Api/Integrations`: 26/26 |

Pendientes: revisión visual contra capturas; calendario web muestra el permiso por hora como día completo; alerta de listas semanales sin firmar en Cumplimiento (hoy sólo en el reporte); firma electrónica de la lista desde la app (fase siguiente).

## Huella en el kiosco de sucursal (15-dic-2026)

Lector DigitalPersona U.are.U 4500 por WebUSB en el kiosco web instalado como PWA, sin TimeWork ni SDK. Diseño y licencias: [seguridad/HUELLA_KIOSCO.md](seguridad/HUELLA_KIOSCO.md); instalación y checklist: [despliegue/KIOSCO_HUELLA_SUCURSAL.md](despliegue/KIOSCO_HUELLA_SUCURSAL.md).

| Parte | Estado | Pruebas (resultado real) |
|---|---|---|
| Backend: registro con consentimiento y autorización (`fingerprints.enroll`), plantillas cifradas y ocultas, descarga sólo de la sucursal, clave del kiosco, marcaje firmado e idempotente, revocación, ARCO, estado del lector | Probado | `KioskFingerprintTest` 13/13 (MariaDB `jornalia_test_huella`) |
| Extracción y comparación de minucias (TS), plantilla, identificación 1:N, secuencia de 4 marcajes, HKDF/HMAC igual al servidor, AES-GCM | Probado con imágenes **sintéticas** | `vp test resources/js/kiosk`: 15/15 |
| PWA (manifiesto y service worker sólo en `/kiosco`), cola Dexie y sincronización | Compila (`npm run build`); sin prueba en navegador | — |
| **Captura real con el lector (protocolo uru4000 por WebUSB, descifrado)** | **Pendiente de prueba física** (no hay lector en desarrollo) | Diagnóstico en `/kiosco/diagnostico-huella` |
| Umbrales (FMR ≈ 1/10 000) | **Pendiente de calibrar** en sucursal | Checklist de la guía |
| NBIS (mindtct/bozorth3) a WebAssembly | Script listo, **no compilado** (sin Emscripten) | — |
| Integración en la pantalla del kiosco (`pages/kiosco/Index.vue`) | **Pendiente** (zona del kiosco web): listos `useFingerprintKiosk` (registra la PWA), `FingerprintPunch.vue` y `FingerprintEnroll.vue` en `resources/js/kiosk/fingerprint/components/`; falta agregar el botón «Con huella», «Registrar huella» y el contador de pendientes | Tipos y lint ok |

## Verificación final (fase 2)

<!-- RESULTADOS -->
<!-- El arquitecto registra aquí, con fecha, commit y base de datos usada:
     | Verificación | Resultado |
     Pest (suite completa, MariaDB real con triggers) · PHPStan · Pint · vue-tsc · vp check · npm run build ·
     Playwright (1440 y 390 px, claro y oscuro) · Jest · tsc / expo lint / expo-doctor · pytest (services/face) ·
     compilación Android (APK) e instalación en teléfono real. No escribir números estimados. -->

### Verificación anterior (histórica, 2026-11-17, antes de la Revisión RH)

Corresponde al commit `f26d36f`; no refleja los cambios de la fase 1.

| Verificación | Resultado |
|---|---|
| Backend Pest (BD limpia, MariaDB real con triggers) | 312 pasan, 0 fallan, 2 omitidas |
| Microservicio facial (pytest) | 26 pasan |
| App móvil (Jest) | 59 pasan · `tsc` y `expo lint` limpios · `expo-doctor` 20/20 |
| Web: `vue-tsc`, `vp check`, `npm run build`, Pint | limpios |
| Web E2E (Playwright, 1440 y 390 px, claro/oscuro) | 174 pasan (dev) · 80 pasan (build de producción) |

## Módulos

«Fase 1» = verificado por el agente responsable al cerrar su commit (24-nov). «17-nov» = verificación anterior a la Revisión RH. La columna «Pruebas» indica los archivos que lo cubren; el resultado consolidado de la suite se registra arriba.

| Módulo | Implementado | Pruebas | Último resultado conocido | Pendientes |
|---|---|---|---|---|
| Base de datos MariaDB (InnoDB forzado) | Sí | Migraciones + suite | 17-nov: OK (corrige el error 1071 original) | Ver `arquitectura/BASE_DE_DATOS.md` |
| Multiempresa y alcance por sucursal/supervisor | Sí | `Domain/TenancyIsolationTest`, `RouteBindingIsolationTest`, `Web/Operacion/IsolationTest` | 17-nov: OK | — |
| Sin marcajes automáticos (salida automática eliminada) | Sí | `Domain/NoAutomaticPunchesTest` | Fase 1: OK | Recalcular proyecciones al actualizar producción |
| Registro inalterable (triggers + HMAC encadenado + anclas) | Sí | `Domain/AttendanceLedgerTest` | 17-nov: OK | Anclas en almacenamiento WORM |
| Hora oficial: dispositivo, sincronización y recepción; alerta `clock_skew` > 10 min | Sí | `Api/ClockSkewTest`, `Mobile offlineAudit.test` | Fase 1: OK | — |
| Omisiones de checada, origen del marcaje, exportación de marcajes originales | Sí | `Web/Operacion/AttendanceOmissionsTest` | Fase 1: OK | — |
| Panel conforme a RH (por firmar, tiempo extra, sin conexión, por resolver, por sucursal) | Sí | `AttendanceOmissionsTest`, `ReportsAndDashboardTest` | Fase 1: OK | Etiqueta «Excedente» residual en el resumen personal |
| Motor legal versionado (48→40 h, 9→12 h extra) | Sí | `Domain/LegalEngineTest`, `WeeklyOvertimeTest` | Fase 1: OK | Puntos «requiere criterio jurídico» |
| Normativa sólo RH, «Verificada por RH» real, historial | Sí | `Web/Admin/LegalVersionsTest` | Fase 1: OK | Validación de la tabla 2027 por Jurídico (hoy «Sin verificar») |
| Horas extra por colaborador y semana; menores de 18 bloqueados | Sí | `Domain/WeeklyOvertimeTest` | Fase 1: OK | — |
| Festivos art. 74 precargados por año | Sí | `Domain/HolidayPreloadTest` | Fase 1: OK | Los oficiales no se editan desde la web |
| Rectificaciones en 5 pasos con evidencia, plazo en días hábiles, extemporáneas | Sí | `Rectifications/RectificationWorkflowTest`, `Web/Operacion/ApprovalsTest` | Fase 1: OK | Plazo y cierre de nómina por confirmar con RH |
| Firma electrónica encadenada (NIP o biometría), convenio y aviso | Sí | `Rectifications/SignaturesTest`, `Api/ContractTest`, `Mobile signatureFlow.test`, `documentsGate.test` | Fase 1: OK | Textos del convenio y del aviso los publica RH/Jurídico |
| Incidencias: catálogo cerrado, evidencia y autorización por tipo, cancelación con motivo | Sí | `Rectifications/IncidencesTest`, `Web/Admin/SettingsTest` | Fase 1: OK | Leyenda común no aplicada en la pantalla |
| Recepción de incidencias de People | Sí (sin conexión productiva) | `IncidencesTest` (fuente en memoria) | Fase 1: OK | Credenciales y contrato de People |
| API de personal genérica (contrato de People) configurable por organización: URL, token cifrado, probar conexión; antigüedad reconocida y saldo inicial de vacaciones idempotente | Sí (sin conexión productiva) | `PersonnelApiTest` 6/6 (Http::fake) + 65 relacionadas | 15-dic: OK | Capturar URL y token reales en Integraciones |
| Vacaciones (LFT art. 76); en la web es una pestaña de Incidencias | Sí | `Api/RequestsTest`, `ApprovalsTest` | 17-nov: OK | — |
| Roles mínimos, separación de funciones, autoridad laboral con vigencia, revisión trimestral | Sí | `Web/Admin/RolesAndAccessTest`, `UsersAndImportTest` | Fase 1: OK | — |
| Doble factor obligatorio para roles administrativos | Sí | `Web/Admin/TwoFactorRequiredTest` | Fase 1: OK | — |
| Colaboradores: alta de registro incompleta, convenio adjunto, baja con revocación, importación validada | Sí | `TerminationRevokesAccessTest`, `UsersAndImportTest`, `SignaturesTest` | Fase 1: OK | Sin prueba específica de `RegistrationStatus`; fecha de nacimiento opcional en alta manual |
| Horarios: validación legal; cambios programados sólo a futuro con RH | Sí | `Web/Admin/SchedulesTest`, `ScheduleChangesTest` | Fase 1: OK | — |
| Dispositivos: 1 teléfono por colaborador, pendiente hasta RH, señales de integridad | Sí | `Api/DeviceBindingTest`, `DevicePendingTest`, `KioskTest` | Fase 1: OK | Sin prueba de `device_tampered` desde la app |
| Kiosco de sucursal (código de activación, número + NIP, cola offline, rostro opcional) | Sí | `Api/KioskTest`, `Mobile kiosk.test` | Fase 1: OK | Prueba en tableta real |
| Reportes institucionales (4, catálogo reducido el 1-dic), PDF/XLSX/CSV, folio, bitácora, NOI | Sí | `Reports/ReportsModuleTest`, `ReportSamplesTest`, `ReportsAndDashboardTest` | Fase 1: OK | Plantilla comercial; claves NOI; pausa de comida; worker de cola |
| Cumplimiento con pestañas; integridad diaria con alerta crítica; bitácora con valor anterior y nuevo | Sí | `Web/Operacion/ComplianceModuleTest` | Fase 1: OK | Anclaje externo WORM |
| Configuración: datos fiscales, paleta, correo de privacidad, aviso PDF, ubicación, sistema | Sí | `Web/Admin/ConfigurationB2Test`, `OrganizationOfficialDataTest`, `SettingsTest` | Fase 1: OK | Correo real y PDF del aviso los captura RH |
| Ubicación por puesto, pausa en descanso, corte de contingencia, depuración legal | Sí | `Api/LocationTrackingTest`, `LocationTest`, `Web/Operacion/LocationTest`, `Mobile trackingCycle.test`, `location.test` | Fase 1: OK | Plazo de 90 días por validar; puestos de campo por definir; prueba caminando en segundo plano |
| Acuse obligatorio de marcaje y confirmación de lectura | Sí | `Notifications/ReceiptsAndConfirmationTest`, `AnnouncementsTest` | Fase 1: OK (bandeja) | Push real requiere Firebase |
| Push FCM | Sí (sin credenciales) | `Notifications/FcmPushTest` (simulado) | 17-nov: OK simulado | Firebase en Android; iOS no operativo |
| App móvil: login, biometría del SO + firma HMAC, offline y sincronización | Sí | `Mobile punchFlow`, `queue`, `offlineAudit`, `signature`, `state` | 17-nov: OK en teléfono real (S20 FE); fase 1: Jest | Re-probar en teléfono real con la versión nueva |
| Verificación facial open source (YuNet + SFace + MiniFASNet) | Sí | `services/face/tests`, `Biometrics/*`, `Mobile face.test` | 17-nov: OK con imagen pública | Enrolar rostro real y calibrar umbrales; no certificado ISO 30107-3 |
| Registro de rostro desde la app con revisión remota de RH (consentimiento BIOMETRIA, prueba de vida pasiva, aprobar/rechazar en el expediente) | Sí | `Biometrics/FaceSelfEnrollmentTest`, `Mobile faceEnroll.test` | 15-dic: pruebas automatizadas OK | Probar en teléfono real; RH debe publicar el consentimiento BIOMETRIA |
| Constancia PDF del convenio de registro (Browsershot con respaldo Dompdf; casilla «Acepto», firma electrónica y recuadro de firma autógrafa), individual y por lote | Sí | `Web/Admin/AgreementCertificateTest` | 15-dic: pruebas OK con Dompdf | Instalar Chromium en el VPS (`docs/despliegue/PDF_BROWSERSHOT.md`) y revisar el diseño impreso |
| «Usa kiosco» para quien no acepta el convenio (RH en el expediente o rechazo desde la app `POST /documents/{id}/decline`): app/web rechazan `kiosk_only`; en kiosco marca sin convenio | Sí (servidor) | `Api/KioskOnlyChannelTest`, `Api/KioskRollCallTest` | 15-dic: pruebas OK | Botón «No acepto» en la app pendiente del agente móvil |
| Kiosco web `/kiosco` (rostro, código número+NIP, lista del gerente con aviso de responsabilidad, `kiosk.roll_call`) | Sí | `Api/KioskRollCallTest` | 15-dic: pruebas automatizadas OK | Probar en tableta/PC de sucursal con cámara real |
| Identidad institucional (#225C54 / #AF8B51) | Configuración, reportes y app: sí; web: en integración (fase 2) | Revisión visual | Fase 1: app y reportes | Ícono adaptativo de Android aún en el verde del manual |

## Requiere credenciales o infraestructura externa

- **Firebase** (push): alta de `mx.mrlana.asistencias` (y variantes) y `google-services.json`; cuenta de servicio en el servidor. iOS: Apple Developer y APNs.
- **EAS, Google Play y App Store**: cuentas para builds firmados y publicación.
- **Servidor de producción** (Ubuntu + Nginx + PHP 8.4-FPM + MariaDB), workers (Supervisor) y cron del scheduler.
- **Claves de integridad** custodiadas fuera del servidor y almacenamiento WORM para las anclas.
- **API de personal** (Mr. Lana People u otra con el mismo contrato): URL y token, capturables en Integraciones (`docs/api/API_PERSONAL_EXTERNA.md`).

## Requiere revisión jurídica

Ver `docs/legal/MATRIZ_CUMPLIMIENTO.md` §4 y `docs/cierre/CIERRE_TECNICO.md` §4 (normativa 2027 y STPS, conservación, aviso de privacidad, convenio de registro, plazo de firma).
