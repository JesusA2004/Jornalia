# API de personal externa

Mr. Clock **consume** la API de personal (nómina / RH) de cada empresa para cargar
colaboradores, estructura, bajas, incidencias y vacaciones aprobadas. El contrato es el de
Mr. Lana People; cualquier empresa que publique los mismos endpoints y campos se conecta sin
cambios de código.

## Configuración

Integraciones › **API de personal** (permiso `integrations.sync`):

| Dato | Notas |
|---|---|
| URL base | p. ej. `https://personal.empresa.com/api` (sin `/` final). |
| Token | Bearer de sólo lectura. Se guarda cifrado con `APP_KEY` (`personnel_api_connections.token`, cast `encrypted`); nunca se devuelve al navegador ni a la bitácora. Vacío al guardar = se conserva el actual. |
| Activa | Desactivada = «Sin configurar» (no se usa el respaldo del `.env`). |
| Probar conexión | `GET {url}/employees?page=1` (8 s). Muestra registros recibidos y los campos, resaltando los aceptados. |

Una conexión por organización. Si la organización no tiene conexión guardada, se usan
`PEOPLE_API_URL` / `PEOPLE_API_TOKEN` del `.env` (compatibilidad). Cambios y pruebas quedan en
la bitácora (`integrations.personnel_api_saved` / `integrations.personnel_api_tested`) sin el
token.

## Transporte y paginación

- `Authorization: Bearer <token>`, `Accept: application/json`, HTTPS.
- `GET {url}/{recurso}?page=N` (N desde 1) responde `{ "data": [ … ], "next_page_url": "…" | null }`.
- 20 s por petición, 2 reintentos; máximo 200 páginas por recurso.

## Recursos

| Recurso | Uso | Detalle |
|---|---|---|
| `GET /employees` | Altas y datos de expediente | Campos abajo. |
| `GET /branches`, `/departments`, `/positions` | Catálogos | `id`, `code`, `name`, `active` (+ ver `docs/integraciones/PEOPLE.md`). |
| `GET /areas`, `/groups` | Catálogos opcionales | 404 = no se publican. |
| `GET /terminations?since=AAAA-MM-DD` | Bajas | `employee_id` o `employee_number`, `ends_on`, `reason`. |
| `GET /incidences?status=approved&since=AAAA-MM-DD` | Incidencias y vacaciones aprobadas | `kind` = `incidence` \| `vacation`; ver `docs/integraciones/PEOPLE_INCIDENCIAS.md`. |

## Campos de `/employees`

| Campo | Obligatorio | Notas |
|---|---|---|
| `external_id` | recomendado | Llave estable de idempotencia. |
| `employee_number`, `first_name`, `last_name` | sí | |
| `starts_on` | sí (alta) | AAAA-MM-DD o DD/MM/AAAA. |
| `second_last_name`, `email`, `phone`, `birth_date`, `curp`, `rfc`, `nss` | no | |
| `branch_code`, `department_code`, `subdepartment_code`, `area_code`, `group_code`, `position_code`, `schedule_code` | no | Claves de catálogo existentes. |
| `contract_type`, `work_modality` | no | `indefinite`, `fixed_term`…; `onsite`, `remote`, `hybrid`, `field` (o equivalentes en español). |
| `seniority_starts_on` | no | Antigüedad reconocida. Si llega, es la fecha de antigüedad de la relación laboral (no puede ser futura ni posterior a `starts_on`). |
| `vacation_days_used` | no | Entero 0–366: días ya disfrutados en el año de servicio en curso antes de usar Mr. Clock. |

## Vacaciones

- Sin datos de la API, el saldo se calcula solo: LFT art. 76 por antigüedad
  (`employments.seniority_starts_on`) + política de la empresa + ajustes.
- `vacation_days_used` se registra como `vacation_adjustments` negativo del año de servicio
  vigente, con motivo «Saldo inicial: días ya disfrutados…». Es idempotente: si el valor se
  repite no se registra nada; si cambia, se agrega sólo la diferencia (los ajustes no se
  editan ni se borran).
- Las solicitudes de vacaciones aprobadas en el sistema de personal llegan por `/incidences`
  con `kind = vacation`, con todo y colaborador.
- La vista previa de «Cargar desde API» muestra la antigüedad y los días recibidos antes de
  confirmar. Las mismas columnas (`fecha_antiguedad`, `vacaciones_disfrutadas`) se aceptan en
  la carga por archivo.

## Compatibilidad

Los datos conservan `external_source = people` y las clases `App\Domain\Integrations\People\*`;
el nombre en la interfaz es neutro («API de personal»).
