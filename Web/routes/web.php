<?php

use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
| Rutas web. Cada módulo vive en su propio archivo bajo routes/web/ para que
| los equipos trabajen sin conflictos. Todas requieren sesión, correo
| verificado y organización activa (aislamiento multiempresa).
*/

Route::redirect('/', '/dashboard')->name('home');

// Kiosco web de sucursal: sin sesión de usuario; se autentica con el token del kiosco
// (código de Dispositivos › Kioscos) contra /api/v1/kiosk/*.
Route::get('kiosco', fn () => Inertia::render('kiosco/Index'))->name('kiosco');

// two-factor.admin: doble factor obligatorio para roles administrativos (pantalla 18).
Route::middleware(['auth', 'verified', 'organization', 'two-factor.admin'])->group(function () {
    foreach (glob(__DIR__.'/web/*.php') ?: [] as $file) {
        require $file;
    }
});

require __DIR__.'/settings.php';
require __DIR__.'/kiosco-pwa.php';
