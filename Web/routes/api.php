<?php

use App\Http\Controllers\Api\Integrations;
use App\Http\Controllers\Api\V1\AnnouncementController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CalendarController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\FaceEnrollmentController;
use App\Http\Controllers\Api\V1\FaceVerificationController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\IncidenceController;
use App\Http\Controllers\Api\V1\KioskController;
use App\Http\Controllers\Api\V1\KioskFingerprintController;
use App\Http\Controllers\Api\V1\LocationController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PunchController;
use App\Http\Controllers\Api\V1\PushTokenController;
use App\Http\Controllers\Api\V1\RectificationController;
use App\Http\Controllers\Api\V1\SignatureController;
use App\Http\Controllers\Api\V1\VacationController;
use App\Http\Middleware\AuthenticateIntegrationClient;
use App\Http\Middleware\AuthenticateKiosk;
use App\Http\Middleware\EnsureIntegrationScope;
use App\Http\Middleware\IntegrationIdempotency;
use Illuminate\Support\Facades\Route;

/*
| API REST v1 para la app móvil. Contrato: packages/contracts/src/api.ts.
| Los marcajes son append-only: no existen rutas PUT/PATCH/DELETE sobre ellos.
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('health', HealthController::class)->name('health');

    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:auth')->name('auth.login');

    // Archivos con URL firmada temporal (A2): el navegador del teléfono no envía el token Bearer.
    Route::middleware(['signed', 'throttle:60,1'])->prefix('files')->name('files.')->group(function () {
        Route::get('documents/{document}', [SignatureController::class, 'signedPdf'])->whereNumber('document')->name('document');
        Route::get('evidence/{attachment}', [RectificationController::class, 'evidence'])->whereNumber('attachment')->name('evidence');
    });

    // Kiosco de sucursal (B1): token propio del kiosco, no de usuario.
    Route::post('kiosk/activate', [KioskController::class, 'activate'])->middleware('throttle:10,1')->name('kiosk.activate');
    Route::middleware([AuthenticateKiosk::class, 'throttle:120,1'])->prefix('kiosk')->name('kiosk.')->group(function () {
        Route::get('status', [KioskController::class, 'status'])->name('status');
        Route::post('punches', [KioskController::class, 'punch'])->name('punches.store');
        Route::post('sync', [KioskController::class, 'sync'])->name('sync');
        Route::post('face/challenge', [KioskController::class, 'faceChallenge'])->name('face.challenge');
        Route::post('face/verify', [KioskController::class, 'faceVerify'])->name('face.verify');
        Route::post('identify', [KioskController::class, 'identify'])->name('identify');
        Route::post('roll-call/roster', [KioskController::class, 'rollCallRoster'])->name('roll-call.roster');
        Route::post('roll-call/punches', [KioskController::class, 'rollCallPunch'])->name('roll-call.punches.store');
    });

    // Huella en el kiosco de sucursal (lector USB por WebUSB). Token del kiosco.
    Route::middleware([AuthenticateKiosk::class, 'throttle:120,1'])->prefix('kiosk/fingerprints')->name('kiosk.fingerprints.')->group(function () {
        Route::post('key', [KioskFingerprintController::class, 'key'])->middleware('throttle:5,1')->name('key');
        Route::get('/', [KioskFingerprintController::class, 'roster'])->name('roster');
        Route::post('status', [KioskFingerprintController::class, 'status'])->name('status');
        Route::post('consent', [KioskFingerprintController::class, 'consent'])->name('consent');
        Route::post('enrollments', [KioskFingerprintController::class, 'enroll'])->name('enrollments.store');
        Route::post('punches', [KioskFingerprintController::class, 'punches'])->name('punches.store');
        Route::get('next/{enrollment}', [KioskFingerprintController::class, 'next'])->whereUuid('enrollment')->name('next');
    });

    Route::middleware(['auth:sanctum', 'organization', 'throttle:api'])->group(function () {
        Route::post('auth/refresh', [AuthController::class, 'refresh'])->name('auth.refresh');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        Route::get('profile', [ProfileController::class, 'show'])->name('profile');
        Route::post('acknowledgements/{document}', [ProfileController::class, 'acknowledge'])->whereNumber('document')->name('acknowledgements.store');

        // Firma electrónica (A2): NIP, convenio de registro y aviso de privacidad.
        Route::post('profile/signature-pin', [SignatureController::class, 'pin'])->middleware('throttle:10,1')->name('profile.signature-pin');
        Route::get('documents', [SignatureController::class, 'index'])->name('documents.index');
        Route::get('documents/pending', [SignatureController::class, 'pending'])->name('documents.pending');
        Route::get('documents/{document}/pdf', [SignatureController::class, 'pdf'])->whereNumber('document')->name('documents.pdf');
        Route::post('documents/{document}/sign', [SignatureController::class, 'sign'])->whereNumber('document')->middleware('throttle:20,1')->name('documents.sign');
        Route::post('documents/{document}/decline', [SignatureController::class, 'decline'])->whereNumber('document')->middleware('throttle:10,1')->name('documents.decline');

        Route::get('attendance/today', [AttendanceController::class, 'today'])->name('attendance.today');
        Route::get('attendance/policy', [AttendanceController::class, 'policy'])->name('attendance.policy');
        Route::get('attendance/history', [AttendanceController::class, 'history'])->name('attendance.history');
        Route::get('attendance/punches/{uuid}', [PunchController::class, 'show'])->whereUuid('uuid')->name('attendance.punches.show');

        Route::middleware('throttle:punches')->group(function () {
            Route::post('attendance/challenge', [AttendanceController::class, 'challenge'])->name('attendance.challenge');
            Route::post('attendance/punches', [PunchController::class, 'store'])->name('attendance.punches.store');
            Route::post('sync/punches', [PunchController::class, 'sync'])->name('sync.punches');
        });

        Route::get('rectifications', [RectificationController::class, 'index'])->name('rectifications.index');
        Route::post('rectifications', [RectificationController::class, 'store'])->name('rectifications.store');
        Route::get('rectifications/{rectification}', [RectificationController::class, 'show'])->whereNumber('rectification')->name('rectifications.show');
        Route::post('rectifications/{rectification}/sign', [RectificationController::class, 'sign'])->whereNumber('rectification')->middleware('throttle:20,1')->name('rectifications.sign');
        Route::post('rectifications/{rectification}/decline', [RectificationController::class, 'decline'])->whereNumber('rectification')->name('rectifications.decline');

        Route::get('incidence-types', [IncidenceController::class, 'types'])->name('incidence-types.index');
        Route::get('incidences', [IncidenceController::class, 'index'])->name('incidences.index');
        Route::post('incidences', [IncidenceController::class, 'store'])->name('incidences.store');

        Route::get('vacations/balance', [VacationController::class, 'balance'])->name('vacations.balance');
        Route::get('vacations', [VacationController::class, 'index'])->name('vacations.index');
        Route::post('vacations', [VacationController::class, 'store'])->name('vacations.store');
        Route::post('vacations/{vacation}/cancel', [VacationController::class, 'cancel'])->whereNumber('vacation')->name('vacations.cancel');

        Route::get('calendar', CalendarController::class)->name('calendar');

        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::post('notifications/{notification}/read', [NotificationController::class, 'read'])->whereUuid('notification')->name('notifications.read');
        // Confirmación de lectura de comunicados importantes (B2).
        Route::post('announcements/{announcement}/read', [AnnouncementController::class, 'read'])->where('announcement', '[0-9a-fA-F-]{1,36}')->name('announcements.read');

        Route::get('devices', [DeviceController::class, 'index'])->name('devices.index');
        Route::post('devices/push-token', PushTokenController::class)->name('devices.push-token');

        // Límite propio: 30 lotes por minuto por usuario.
        Route::post('location/points', [LocationController::class, 'store'])->middleware('throttle:location')->name('location.points.store');
        Route::get('location/state', [LocationController::class, 'state'])->name('location.state');

        Route::get('face-verification/status', [FaceVerificationController::class, 'status'])->name('face-verification.status');
        // Límite estricto por usuario (además del bloqueo de dominio: 5 fallos / 15 min).
        Route::middleware('throttle:20,1')->group(function () {
            Route::post('face-verification/challenge', [FaceVerificationController::class, 'challenge'])->name('face-verification.challenge');
            Route::post('face-verification/verify', [FaceVerificationController::class, 'verify'])->name('face-verification.verify');
        });

        // Registro de rostro desde la app (dispositivo aprobado) con revisión remota de RH.
        Route::get('face-enrollment', [FaceEnrollmentController::class, 'show'])->name('face-enrollment.show');
        Route::post('face-enrollment', [FaceEnrollmentController::class, 'store'])->middleware('throttle:10,10')->name('face-enrollment.store');
    });
});

/*
| API de integración para otros sistemas de Mr. Lana (docs/api/INTEGRACIONES.md).
| Token por sistema + scopes por recurso + límite por cliente. Sólo lectura, carga de
| colaboradores y alta de incidencias PENDIENTES. Ninguna ruta crea ni modifica marcajes.
*/
Route::prefix('integraciones/v1')->name('api.integrations.')->group(function () {
    Route::get('health', Integrations\HealthController::class)->middleware('throttle:60,1')->name('health');

    Route::middleware(AuthenticateIntegrationClient::class)->group(function () {
        $scope = fn (string $scope) => EnsureIntegrationScope::class.':'.$scope;

        Route::get('me', Integrations\MeController::class)->name('me');

        Route::middleware($scope('employees:read'))->group(function () {
            Route::get('colaboradores', [Integrations\EmployeeController::class, 'index'])->name('employees.index');
            Route::get('colaboradores/{numero}', [Integrations\EmployeeController::class, 'show'])->where('numero', '[A-Za-z0-9._\-]{1,40}')->name('employees.show');
        });
        Route::middleware([$scope('employees:write'), IntegrationIdempotency::class])->group(function () {
            Route::post('colaboradores', [Integrations\EmployeeController::class, 'store'])->name('employees.store');
            Route::put('colaboradores/{numero}', [Integrations\EmployeeController::class, 'update'])->where('numero', '[A-Za-z0-9._\-]{1,40}')->name('employees.update');
        });

        Route::get('catalogos/{catalogo}', Integrations\CatalogController::class)->middleware($scope('catalogs:read'))
            ->whereIn('catalogo', Integrations\CatalogController::CATALOGS)->name('catalogs.show');

        Route::middleware($scope('attendance:read'))->group(function () {
            Route::get('jornadas', [Integrations\AttendanceController::class, 'workdays'])->name('workdays.index');
            Route::get('jornadas/resumen', [Integrations\AttendanceController::class, 'summary'])->name('workdays.summary');
        });
        Route::get('marcajes', [Integrations\AttendanceController::class, 'punches'])->middleware($scope('punches:read'))->name('punches.index');

        Route::middleware($scope('incidences:read'))->group(function () {
            Route::get('tipos-incidencia', [Integrations\IncidenceController::class, 'types'])->name('incidence-types.index');
            Route::get('incidencias', [Integrations\IncidenceController::class, 'index'])->name('incidences.index');
            Route::get('incidencias/{id}', [Integrations\IncidenceController::class, 'show'])->whereNumber('id')->name('incidences.show');
        });
        Route::post('incidencias', [Integrations\IncidenceController::class, 'store'])
            ->middleware([$scope('incidences:write'), IntegrationIdempotency::class])->name('incidences.store');

        Route::get('festivos', [Integrations\CalendarController::class, 'holidays'])->middleware($scope('holidays:read'))->name('holidays.index');
        Route::middleware($scope('vacations:read'))->group(function () {
            Route::get('vacaciones/saldos', [Integrations\CalendarController::class, 'balances'])->name('vacations.balances');
            Route::get('vacaciones/solicitudes', [Integrations\CalendarController::class, 'requests'])->name('vacations.requests');
        });

        Route::get('nomina/noi', [Integrations\PayrollController::class, 'noi'])->middleware($scope('payroll:read'))->name('payroll.noi');
    });
});
