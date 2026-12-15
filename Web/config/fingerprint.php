<?php

/*
| Huella digital en el kiosco de sucursal (lector DigitalPersona U.are.U 4500 por
| WebUSB, sin SDK). La extracción y la comparación de minucias ocurren en el
| navegador del kiosco; el servidor guarda sólo plantillas cifradas.
| Ver docs/seguridad/HUELLA_KIOSCO.md y docs/despliegue/KIOSCO_HUELLA_SUCURSAL.md.
*/

return [
    // Documento de consentimiento expreso (Documentos → clave HUELLA). Si no está
    // publicado se usa el consentimiento biométrico general (BIOMETRIA).
    'consent_document_code' => env('FINGERPRINT_CONSENT_CODE', 'HUELLA'),
    'consent_fallback_code' => 'BIOMETRIA',

    'enrollment' => [
        'max_fingers' => 2,
        'captures_per_finger' => 3,
        'min_minutiae' => (int) env('FINGERPRINT_MIN_MINUTIAE', 12),
        'max_minutiae' => 150,
        'max_template_bytes' => 2048,
    ],

    // Formato de plantilla aceptado (binario propio, ver resources/js/kiosk/fingerprint/template.ts).
    'template_format' => 'mrclock-minutiae-v1',

    // Puntaje mínimo que el kiosco debe declarar para un marcaje por huella. El umbral
    // real se aplica en el kiosco (FMR objetivo ≈ 1/10 000) y DEBE calibrarse en la
    // prueba física con el lector; aquí sólo se rechaza lo que está por debajo.
    'match' => [
        'min_score' => (int) env('FINGERPRINT_MIN_SCORE', 30),
    ],
];
