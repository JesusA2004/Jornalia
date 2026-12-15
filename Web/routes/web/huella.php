<?php

use App\Http\Controllers\Web\Biometrics\FingerprintEnrollmentController;
use Illuminate\Support\Facades\Route;

/*
| Huella digital (kiosco de sucursal). Se carga dentro del grupo auth + verified +
| organization (routes/web.php). Revocar y cancelar (ARCO) son POST auditados; sin
| rutas DELETE. El registro sólo se hace en el kiosco (API /api/v1/kiosk/fingerprints).
*/

Route::prefix('colaboradores/{employee}/huella')
    ->whereNumber('employee')
    ->name('biometria.huella.')
    ->middleware('throttle:30,1')
    ->group(function () {
        Route::get('/', [FingerprintEnrollmentController::class, 'show'])->name('show');
        Route::post('{enrollment}/revocar', [FingerprintEnrollmentController::class, 'revoke'])->whereNumber('enrollment')->name('revoke');
        Route::post('{enrollment}/cancelar', [FingerprintEnrollmentController::class, 'erase'])->whereNumber('enrollment')->name('erase');
    });

// Prueba del lector en la PC de la sucursal (detección, captura, calidad, minucias).
Route::get('kiosco/diagnostico-huella', [FingerprintEnrollmentController::class, 'diagnostics'])
    ->middleware('can:devices.kiosk')
    ->name('kiosco.diagnostico-huella');
