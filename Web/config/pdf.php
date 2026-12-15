<?php

/*
 * Motor de PDF para documentos con diseño (convenio de registro firmado).
 *
 *  - `auto` (por omisión): Browsershot (Chromium headless) si hay Chrome configurado
 *    o `BROWSERSHOT_ENABLED=true`; si falla o no está, Dompdf con el mismo diseño.
 *  - `browsershot`: siempre Browsershot (con respaldo Dompdf si falla).
 *  - `dompdf`: sólo Dompdf.
 *
 * Instalación de Chromium en el servidor: docs/despliegue/PDF_BROWSERSHOT.md.
 */
return [
    'engine' => env('PDF_ENGINE', 'auto'),

    'browsershot' => [
        'enabled' => (bool) env('BROWSERSHOT_ENABLED', false),
        'node_binary' => env('BROWSERSHOT_NODE_BINARY'),
        'npm_binary' => env('BROWSERSHOT_NPM_BINARY'),
        'chrome_path' => env('BROWSERSHOT_CHROME_PATH'),
        'node_modules_path' => env('BROWSERSHOT_NODE_MODULES_PATH'),
        'no_sandbox' => (bool) env('BROWSERSHOT_NO_SANDBOX', false),
        'timeout' => (int) env('BROWSERSHOT_TIMEOUT', 60),
    ],
];
