<?php

/*
| API de integración para otros sistemas de Mr. Lana (`/api/integraciones/v1`).
| Ver docs/api/INTEGRACIONES.md.
*/

return [
    // Peticiones por minuto por cliente cuando el cliente no fija su propio límite.
    'rate_limit_per_minute' => (int) env('INTEGRATIONS_RATE_LIMIT', 120),

    // Límite máximo que RH/Sistemas puede asignar a un cliente.
    'rate_limit_max' => 600,

    // Tamaño de página por omisión y máximo (paginación por cursor).
    'per_page' => 50,
    'per_page_max' => 200,

    // Registros por lote en la carga de colaboradores.
    'employees_batch_max' => 200,

    // Vigencia de una respuesta guardada por `Idempotency-Key` (horas).
    'idempotency_hours' => 24,

    // Rango máximo de días por consulta de jornadas, marcajes y NOI.
    'max_range_days' => 62,

    'webhooks' => [
        'timeout_seconds' => 10,
        // Reintentos con espera creciente (segundos) tras el primer intento fallido.
        'backoff' => [30, 120, 600, 1800, 7200],
        // Sólo en pruebas locales se admite http://; en producción siempre https://.
        'allow_http' => (bool) env('INTEGRATIONS_WEBHOOKS_ALLOW_HTTP', false),
    ],
];
