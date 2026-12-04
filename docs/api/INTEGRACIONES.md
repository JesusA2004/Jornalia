# API de integración — Mr. Clock

API para que **otros sistemas de Mr. Lana** (nómina, People, BI, mesa de ayuda…) consulten la asistencia, carguen colaboradores y registren incidencias. Es independiente de la API de la app móvil (`/api/v1`).

- Base: `https://<servidor>/api/integraciones/v1`
- Formato: JSON UTF-8. Fechas-hora ISO-8601 UTC con `Z`; fechas civiles `YYYY-MM-DD` (zona de la organización); duraciones en **minutos enteros**; cantidades de nómina como texto decimal.
- Código: `Web/routes/api.php` (grupo `integraciones/v1`), `Web/app/Http/Controllers/Api/Integrations/`, `Web/app/Domain/Integrations/Clients/`. Pruebas: `Web/tests/Feature/Api/Integrations/`.

## Reglas que la API no rompe

1. **Marcajes intocables.** No existe ningún endpoint para crear, editar ni borrar marcajes (`POST/PUT/PATCH/DELETE /marcajes` responde 405). Sólo se leen.
2. **La API nunca aprueba ni aplica.** Una incidencia registrada por API entra **pendiente** por el flujo normal de autorización. Las omisiones de checada no se reciben: se resuelven con una rectificación firmada por el colaborador.
3. **El token no puede más que su responsable.** Cada sistema tiene un usuario responsable; un scope sólo funciona si ese usuario tiene el permiso equivalente, y los datos se limitan a su alcance (sucursales). Si el responsable se desactiva, el token deja de funcionar.
4. **Sin borrado físico.** Un sistema se revoca o reactiva con motivo; las bajas de colaboradores son lógicas.
5. **Auditoría.** Altas, cambios, revocaciones, rotaciones, escrituras y lecturas sensibles quedan en la bitácora (`audit_logs`).

## Alta de un sistema

En la web: **Administración › Integraciones › Sistemas conectados › Conectar sistema** (permiso `api_clients.manage`, con doble factor). Se capturan nombre, responsable, permisos (scopes), IP permitidas (opcional, admite CIDR), límite por minuto (opcional) y vigencia (opcional).

- El token (`mrc_xxxxxxxx_…`) **se muestra una sola vez**. En la base sólo queda su SHA-256 y el prefijo visible.
- **Rotar** emite uno nuevo y anula el anterior de inmediato. **Reactivar** también emite uno nuevo.
- Quien da de alta sólo puede otorgar scopes cuyo permiso tenga él mismo.

Permisos del módulo: `api_clients.view`, `api_clients.manage` (Administrador general, Administrador de plataforma y Administrador RH).

## Autenticación

```
Authorization: Bearer mrc_ab12cd34_XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX
```

Guarda el token en el gestor de secretos del sistema que lo usa; nunca en el código.

## Scopes

| Scope | Permite | Permiso del responsable |
|---|---|---|
| `employees:read` | Consultar colaboradores y su asignación | `employees.view` |
| `employees:sensitive` | Además, CURP, RFC, NSS y fecha de nacimiento con `?include=sensitive` (se audita) | `employees.view_sensitive` |
| `employees:write` | Altas, cambios de datos y de asignación, reingresos y bajas lógicas | `employees.create` (+ `employees.update` / `employees.terminate` por acción) |
| `catalogs:read` | Sucursales, departamentos, áreas, grupos, puestos y horarios | `employees.view` |
| `attendance:read` | Jornadas calculadas y resumen por periodo | `punches.view` |
| `punches:read` | Marcajes originales (sólo lectura, sin coordenadas) | `punches.view` |
| `incidences:read` | Tipos e incidencias | `incidences.view` |
| `incidences:write` | Registrar incidencias (quedan pendientes) | `incidences.create` |
| `holidays:read` | Días festivos por año | `calendar.view` |
| `vacations:read` | Saldos y solicitudes de vacaciones | `vacations.view` |
| `payroll:read` | Movimientos para NOI | `reports.export` |

## Endpoints

| Método y ruta | Scope | Notas |
|---|---|---|
| `GET /health` | — (sin token) | `{ data: { status: "ok" } }` |
| `GET /me` | cualquiera | Sistema, scopes, límite, responsable |
| `GET /colaboradores` | `employees:read` | Filtros `status` (active\|inactive\|terminated), `branch_code`, `updated_since`; `include=sensitive` |
| `GET /colaboradores/{numero}` | `employees:read` | 404 si no existe o no está en el alcance |
| `POST /colaboradores` | `employees:write` | Lote `{ "employees": [ … ] }` (máx. 200); resultado por registro |
| `PUT /colaboradores/{numero}` | `employees:write` | Un registro; 201 alta, 200 cambio, 422/404 error |
| `GET /catalogos/{catalogo}` | `catalogs:read` | `sucursales`, `departamentos`, `areas`, `grupos`, `puestos`, `horarios` |
| `GET /jornadas` | `attendance:read` | `desde`, `hasta` (obligatorios, máx. 62 días), `employee_number`, `status` |
| `GET /jornadas/resumen` | `attendance:read` | Totales por colaborador (máx. 400 días) |
| `GET /marcajes` | `punches:read` | `desde`, `hasta`, `employee_number` |
| `GET /tipos-incidencia` | `incidences:read` | Incluye `api_submittable` |
| `GET /incidencias` · `GET /incidencias/{id}` | `incidences:read` | `desde`/`hasta` (traslape), `status`, `employee_number`, `updated_since` |
| `POST /incidencias` | `incidences:write` | Multipart si lleva archivo. Ver abajo |
| `GET /festivos?anio=2027` | `holidays:read` | Oficiales y propios; `pending_confirmation` = «Por confirmar» |
| `GET /vacaciones/saldos` | `vacations:read` | Saldo vigente (LFT art. 76 + política) por colaborador activo |
| `GET /vacaciones/solicitudes` | `vacations:read` | `desde`/`hasta`, `status`, `updated_since` |
| `GET /nomina/noi` | `payroll:read` | `desde`, `hasta` (máx. 62 días), `branch_code`. Se audita |

### Paginación y filtros

Las listas usan **cursor**: `?per_page=100` (máx. 200) y `?cursor=<meta.next_cursor>`; cuando `next_cursor` es `null` no hay más páginas.

```json
{ "data": [ … ], "meta": { "per_page": 100, "next_cursor": "eyJpZCI6…", "prev_cursor": null } }
```

Para sincronizar cambios, guarda la hora de tu última consulta y envía `updated_since=2026-12-01T06:00:00Z`.

### Carga de colaboradores

Campos por registro (todos texto): `employee_number` (obligatorio), `action` (`upsert` por omisión o `terminate`), `first_name`, `last_name`, `second_last_name`, `email`, `phone`, `birth_date`, `curp`, `rfc`, `nss`, `external_id`, `starts_on`, `contract_type` (`indefinite`, `fixed_term`, `seasonal`, `trial`, `training`), `work_modality` (`onsite`, `remote`, `hybrid`, `field`), `branch_code`, `department_code`, `subdepartment_code`, `area_code`, `position_code`, `group_code`, `schedule_code`, `effective_from`, `ends_on` y `reason` (baja).

- Número nuevo → **alta** (exige nombre, apellido paterno y `starts_on`).
- Número existente → actualiza datos; si cambian claves de asignación, registra un **movimiento** con vigencia `effective_from` (hoy por omisión; nunca retroactivo).
- Dado de baja + `starts_on` → **reingreso**.
- `action: "terminate"` + `ends_on` + `reason` → **baja lógica** (revoca el acceso a la app el día de la baja).

```json
{ "data": [
    { "index": 0, "employee_number": "0119", "status": "created", "employee_status": "active" },
    { "index": 1, "employee_number": "0120", "status": "error", "code": "validation_failed", "message": "Datos inválidos.", "errors": { "branch_code": ["No existe la clave «X» en el catálogo de sucursal."] } }
  ],
  "meta": { "summary": { "total": 2, "created": 1, "updated": 0, "unchanged": 0, "terminated": 0, "rehired": 0, "errors": 1 } } }
```

### Alta de incidencias

`POST /incidencias` (multipart): `employee_number`, `type_code` (de `GET /tipos-incidencia`), `starts_on`, `ends_on`, `reason`, `folio` (incapacidades IMSS), `authorized_arrival` / `authorized_departure` (`HH:MM`, permisos por hora), `evidence[]` (PDF o imagen, 10 MB) y `st7` (riesgo de trabajo). Si el tipo exige evidencia y no viene archivo → 422. Respuesta 201 con `status: "pending"`.

### Idempotencia

En `POST`/`PUT` envía `Idempotency-Key: <tu-id-único>` (hasta 100 caracteres). Repetir la misma clave con el mismo contenido devuelve la respuesta original con `Idempotent-Replayed: true` sin repetir la operación (24 h); con otro contenido → 422 `idempotency_key_reused`.

## Errores

Mismo formato que la API v1: `{ "message": string, "code": string, "errors"?: { campo: string[] } }`.

| HTTP | `code` | Cuándo |
|---|---|---|
| 401 | `unauthenticated` · `client_revoked` · `token_expired` | Token ausente, inválido, revocado o vencido |
| 403 | `insufficient_scope` · `ip_not_allowed` · `responsible_inactive` | Falta scope (cabecera `X-MrClock-Required-Scope`), IP no permitida o responsable inactivo |
| 404 | `not_found` | No existe o está fuera del alcance |
| 405 | — | Método no permitido (p. ej. escribir marcajes) |
| 409 | `idempotency_in_progress` | Otra petición con la misma clave en curso |
| 422 | `validation_failed` · `idempotency_key_reused` | Datos inválidos |
| 429 | `rate_limited` | Límite superado; respeta `Retry-After` |

## Límites

120 peticiones por minuto por sistema (`INTEGRATIONS_RATE_LIMIT`; ajustable por sistema hasta 600). Cada respuesta trae `X-RateLimit-Limit` y `X-RateLimit-Remaining`. El uso se acumula por día (`integration_client_usage`) y se ve en el detalle del sistema; no se guarda el detalle de cada petición, por lo que no hay depuración que programar.

## Webhooks salientes

Opcionales por sistema: URL `https://`, eventos suscritos y un **secreto de firma** (`whsec_…`, se muestra una sola vez; se puede regenerar). Cada evento exige el scope de lectura correspondiente.

| Evento | Scope | `data` |
|---|---|---|
| `punch.recorded` | `punches:read` | `uuid`, `employee_number`, `type`, `source`, `server_time`, `local_date` |
| `incidence.approved` · `incidence.cancelled` | `incidences:read` | `id`, `employee_number`, `type_code`, `starts_on`, `ends_on`, `status` |
| `employee.updated` | `employees:read` | `employee_number`, `external_id`, `status`, `updated_at` |
| `rectification.applied` | `attendance:read` | `id`, `employee_number`, `date`, `applied_at` |
| `holiday.changed` | `holidays:read` | `id`, `date`, `name`, `kind`, `pending_confirmation`, `active` |

Cuerpo:

```json
{ "id": "9b1f…", "event": "punch.recorded", "occurred_at": "2026-12-04T15:02:11Z", "test": false, "data": { … } }
```

Cabeceras: `X-MrClock-Event`, `X-MrClock-Delivery` (= `id`, úsalo para descartar duplicados), `X-MrClock-Timestamp` y `X-MrClock-Signature: t=<unix>,v1=<hex>`, donde `v1 = HMAC-SHA256(secreto, "<t>.<cuerpo crudo>")`.

Responde **2xx** en menos de 10 s. Si no, se reintenta a los 30 s, 2 min, 10 min, 30 min y 2 h (`integraciones:webhooks`, cada minuto); después queda como fallida. Los avisos sólo llevan identificadores: consulta el detalle con el token. **Enviar prueba** manda `test.ping`.

### Verificar la firma — PHP

```php
$secret = getenv('MRCLOCK_WEBHOOK_SECRET');
$body = file_get_contents('php://input');
parse_str(str_replace(',', '&', $_SERVER['HTTP_X_MRCLOCK_SIGNATURE'] ?? ''), $sig);

$fresh = isset($sig['t']) && abs(time() - (int) $sig['t']) <= 300;
$expected = hash_hmac('sha256', ($sig['t'] ?? '').'.'.$body, $secret);

if (! $fresh || ! hash_equals($expected, $sig['v1'] ?? '')) {
    http_response_code(401);
    exit;
}
$event = json_decode($body, true);
http_response_code(204);
```

### Verificar la firma — Node.js

```js
import crypto from 'node:crypto';
import express from 'express';

const app = express();
app.post('/webhooks/mrclock', express.raw({ type: 'application/json' }), (req, res) => {
    const header = req.get('X-MrClock-Signature') ?? '';
    const sig = Object.fromEntries(header.split(',').map((p) => p.split('=')));
    const expected = crypto
        .createHmac('sha256', process.env.MRCLOCK_WEBHOOK_SECRET)
        .update(`${sig.t}.${req.body}`)
        .digest('hex');
    const fresh = Math.abs(Date.now() / 1000 - Number(sig.t)) <= 300;
    const valid =
        fresh &&
        sig.v1?.length === expected.length &&
        crypto.timingSafeEqual(Buffer.from(sig.v1), Buffer.from(expected));
    if (!valid) return res.sendStatus(401);

    const event = JSON.parse(req.body);
    res.sendStatus(204);
});
```

## Ejemplos

```bash
curl -H "Authorization: Bearer $MRCLOCK_TOKEN" \
  "https://<servidor>/api/integraciones/v1/jornadas?desde=2026-11-23&hasta=2026-11-29&per_page=100"

curl -X POST -H "Authorization: Bearer $MRCLOCK_TOKEN" -H "Idempotency-Key: inc-0119-20261201" \
  -F employee_number=0119 -F type_code=INCAPACIDAD_EG -F starts_on=2026-12-01 -F ends_on=2026-12-03 \
  -F folio=AB123456 -F "evidence[]=@incapacidad.pdf" \
  "https://<servidor>/api/integraciones/v1/incidencias"
```

## Configuración

`Web/config/integrations.php`: límite base (`INTEGRATIONS_RATE_LIMIT`, 120), página por omisión/máxima (50/200), lote máximo (200), vigencia de idempotencia (24 h), rango máximo (62 días) y reintentos de webhooks. `INTEGRATIONS_WEBHOOKS_ALLOW_HTTP` sólo para pruebas locales.
