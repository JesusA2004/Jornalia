<?php

use App\Http\Controllers\Web\Kiosk\KioskPwaController;
use Illuminate\Support\Facades\Route;

/*
| PWA del kiosco de sucursal (sin sesión: el kiosco usa su propio token).
| El alcance del service worker es sólo `/kiosco`.
*/

Route::get('kiosco.webmanifest', [KioskPwaController::class, 'manifest'])->name('kiosco.pwa.manifest');
Route::get('kiosco-sw.js', [KioskPwaController::class, 'serviceWorker'])->name('kiosco.pwa.sw');
