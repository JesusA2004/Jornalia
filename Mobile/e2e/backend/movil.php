<?php

/**
 * Backend de pruebas para la app Android (agente AND).
 *
 * Datos SÓLO de prueba en la base `jornalia_movil` (nunca en `jornalia` ni en
 * producción). Arranca Laravel desde `Web/` sin modificarlo y usa los servicios
 * de dominio reales (alta de organización, kiosco, rectificación, firma…), de
 * modo que los datos quedan como los dejaría la operación normal.
 *
 * Uso (desde la raíz del repo):
 *   DB_DATABASE=jornalia_movil LARAVEL_STORAGE_PATH=<dir> php Mobile/e2e/backend/movil.php <comando> [args]
 *
 * Comandos:
 *   seed                         crea organización, sucursal con geocerca, puestos, colaboradores,
 *                                convenio/aviso publicados, comunicado, rectificación por firmar y kiosco
 *   state                        resumen (JSON) de lo sembrado: correos, números, código de kiosco
 *   devices <correo>             dispositivos del usuario
 *   approve-device <correo>      autoriza el dispositivo pendiente más reciente (como Sistemas/RH)
 *   revoke-device <correo>       revoca el dispositivo autorizado
 *   expire-token <correo>        vence los tokens de la app del usuario (simula sesión expirada)
 *   authorize-rectifications     el gerente autoriza las rectificaciones «por autorizar» (pasan a «por firmar»)
 *   validate-rectifications      RH valida las firmadas (se aplican)
 *   punches <correo>             marcajes del colaborador con device_time/received_at/synced_at
 *   duplicates                   client_uuid repetidos en attendance_punches (debe ser vacío)
 *   location <correo>            últimos puntos de ubicación del colaborador
 *   notifications <correo>       bandeja (acuses) del colaborador
 *   policy <modo>                cambia location_mode de la política general (record|geofence|required|free)
 *   kiosk-code                   genera un nuevo código de activación del kiosco
 *   face-required <0|1>          exige (o no) verificación facial en la política general
 */

declare(strict_types=1);

use App\Domain\Attendance\RectificationService;
use App\Domain\Notifications\AnnouncementService;
use App\Domain\Organization\OrganizationProvisioner;
use App\Domain\Security\DeviceService;
use App\Domain\Security\KioskService;
use App\Domain\Security\PermissionCatalog;
use App\Domain\Signatures\RegistrationDocuments;
use App\Domain\Signatures\SignaturePinService;
use App\Enums\DeviceStatus;
use App\Enums\ShiftKind;
use App\Models\AttendancePolicy;
use App\Models\Branch;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Geofence;
use App\Models\Kiosk;
use App\Models\Organization;
use App\Models\PolicyDocument;
use App\Models\Position;
use App\Models\RectificationRequest;
use App\Models\Schedule;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

const EXPECTED_DB = 'jornalia_movil';
const ORG_NAME = 'Organización de pruebas Android';
/** Contraseña de las cuentas de PRUEBA (sólo existe en la base jornalia_movil). */
const TEST_PASSWORD = 'PruebaMovil#2026';
/** NIP de prueba del colaborador de kiosco. */
const KIOSK_PIN = '4826';
/** Geocerca de prueba (radio 150 m). Coordenadas ficticias para el emulador. */
const FENCE_LAT = 18.9220000;
const FENCE_LNG = -99.2340000;

$root = dirname(__DIR__, 3);
$stateFile = $root.'/docs/cambios/logs-android/estado-movil.json';

if (($db = getenv('DB_DATABASE')) !== EXPECTED_DB) {
    fwrite(STDERR, "Rechazado: define DB_DATABASE=".EXPECTED_DB." (actual: ".var_export($db, true).").\n");
    exit(2);
}
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = EXPECTED_DB;
if (($storage = getenv('LARAVEL_STORAGE_PATH')) !== false && $storage !== '') {
    $_ENV['LARAVEL_STORAGE_PATH'] = $_SERVER['LARAVEL_STORAGE_PATH'] = $storage;
}

require $root.'/Web/vendor/autoload.php';
$app = require $root.'/Web/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$connection = config('database.default');
if (config("database.connections.{$connection}.database") !== EXPECTED_DB || app()->environment('production')) {
    fwrite(STDERR, "Rechazado: la conexión no apunta a ".EXPECTED_DB." o el entorno es producción.\n");
    exit(2);
}

$cmd = $argv[1] ?? 'state';
$arg = $argv[2] ?? null;

/** @return array<string, mixed> */
function readState(string $file): array
{
    return is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
}

function out(mixed $data): void
{
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}

function org(): Organization
{
    $org = Organization::query()->where('name', ORG_NAME)->first();
    if ($org === null) {
        fwrite(STDERR, "No hay datos sembrados: ejecuta «seed».\n");
        exit(1);
    }
    app(CurrentOrganization::class)->set($org);
    app(PermissionRegistrar::class)->setPermissionsTeamId($org->id);

    return $org;
}

function userByEmail(string $email): User
{
    return User::query()->where('email', $email)->firstOrFail();
}

function staffUser(Organization $org, string $email, string $name, array $roles): User
{
    $user = User::query()->create([
        'name' => $name,
        'email' => $email,
        'password' => TEST_PASSWORD,
        'status' => 'active',
        'current_organization_id' => $org->id,
    ]);
    $user->forceFill(['email_verified_at' => now(), 'two_factor_secret' => encrypt('PRUEBASMOVIL'), 'two_factor_confirmed_at' => now()])->save();
    $user->organizations()->attach($org->id, ['status' => 'active', 'access_all_branches' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($org->id);
    $user->assignRole($roles);

    return $user;
}

/**
 * @param  array{number:string, first:string, last:string, email:string, position:Position, pin?:string}  $p
 */
function collaborator(Organization $org, Branch $branch, Schedule $schedule, array $p): Employee
{
    $user = User::query()->create([
        'name' => $p['first'].' '.$p['last'],
        'email' => $p['email'],
        'password' => TEST_PASSWORD,
        'status' => 'active',
        'current_organization_id' => $org->id,
    ]);
    $user->forceFill(['email_verified_at' => now()])->save();
    $user->organizations()->attach($org->id, ['status' => 'active', 'access_all_branches' => false]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($org->id);
    $user->assignRole(PermissionCatalog::ROLE_EMPLOYEE);

    $employee = Employee::query()->create([
        'user_id' => $user->id,
        'employee_number' => $p['number'],
        'first_name' => $p['first'],
        'last_name' => $p['last'],
        'email' => $p['email'],
        'status' => 'active',
    ]);
    $hired = '2025-01-06';
    $employment = $employee->employments()->create([
        'organization_id' => $org->id,
        'starts_on' => $hired,
        'seniority_starts_on' => $hired,
        'contract_type' => 'indefinite',
        'work_modality' => 'onsite',
    ]);
    $employment->assignments()->create([
        'organization_id' => $org->id,
        'effective_from' => $hired,
        'branch_id' => $branch->id,
        'position_id' => $p['position']->id,
        'schedule_id' => $schedule->id,
        'reason' => 'Alta de prueba (Android)',
    ]);
    if (isset($p['pin'])) {
        app(SignaturePinService::class)->set($user, $p['pin']);
    }

    return $employee->refresh();
}

/** PNG 64×64 válido (evidencia de prueba) generado con GD. */
function evidencePng(string $dir): string
{
    $img = imagecreatetruecolor(64, 64);
    imagefill($img, 0, 0, imagecolorallocate($img, 34, 92, 84));
    imagestring($img, 3, 6, 24, 'PRUEBA', imagecolorallocate($img, 255, 255, 255));
    $path = $dir.'/evidencia-prueba.png';
    imagepng($img, $path);

    return $path;
}

/** PDF mínimo válido de una página (aviso de privacidad de PRUEBA). */
function minimalPdf(string $text): string
{
    $stream = "BT /F1 14 Tf 72 720 Td ({$text}) Tj ET";
    $objs = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objs as $i => $o) {
        $offsets[] = strlen($pdf);
        $pdf .= ($i + 1)." 0 obj\n{$o}\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 ".(count($objs) + 1)."\n0000000000 65535 f \n";
    foreach ($offsets as $off) {
        $pdf .= sprintf("%010d 00000 n \n", $off);
    }

    return $pdf.'trailer << /Size '.(count($objs) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
}

switch ($cmd) {
    case 'seed':
        if (Organization::query()->where('name', ORG_NAME)->exists()) {
            fwrite(STDERR, "Ya sembrado. Para empezar de cero: migrate:fresh sobre ".EXPECTED_DB." y seed.\n");
            exit(1);
        }
        if (DB::table('legal_versions')->count() === 0) {
            Artisan::call('db:seed', ['--force' => true]);
        }

        $org = app(OrganizationProvisioner::class)->provision(ORG_NAME);
        app(CurrentOrganization::class)->set($org);
        app(PermissionRegistrar::class)->setPermissionsTeamId($org->id);

        $hr = staffUser($org, 'rh.pruebas@movil.test', 'RH Pruebas', [PermissionCatalog::ROLE_HR_ADMIN]);
        $manager = staffUser($org, 'gerente.pruebas@movil.test', 'Gerente Pruebas', [PermissionCatalog::ROLE_BRANCH_MANAGER]);

        $branch = Branch::query()->create([
            'name' => 'Sucursal de pruebas',
            'code' => 'SUC-PRUEBA',
            'region' => 'Pruebas',
            'address' => 'Dirección de prueba',
            'latitude' => FENCE_LAT,
            'longitude' => FENCE_LNG,
            'active' => true,
        ]);
        Geofence::query()->create([
            'branch_id' => $branch->id,
            'name' => 'Geocerca de pruebas',
            'latitude' => FENCE_LAT,
            'longitude' => FENCE_LNG,
            'radius_meters' => 150,
            'active' => true,
        ]);

        $onPunch = Position::query()->create(['name' => 'Ejecutivo de sucursal (prueba)', 'code' => 'P-MARCAR', 'location_tracking' => 'on_punch', 'active' => true]);
        $duringShift = Position::query()->create(['name' => 'Asesor de campo (prueba)', 'code' => 'P-JORNADA', 'location_tracking' => 'during_shift', 'active' => true]);

        // Turno amplio los 7 días para poder probar a cualquier hora del día de pruebas.
        $schedule = Schedule::query()->create([
            'name' => 'Turno de pruebas 07:00-22:00',
            'code' => 'T-PRUEBA',
            'type' => 'fixed',
            'shift_kind' => ShiftKind::Day,
            'tolerance_minutes' => 10,
        ]);
        foreach (range(0, 6) as $d) {
            $schedule->segments()->create(['day_index' => $d, 'ordinal' => 1, 'starts_at' => '07:00', 'ends_at' => '22:00', 'break_minutes' => 60]);
        }

        $ana = collaborator($org, $branch, $schedule, ['number' => 'E1001', 'first' => 'Ana', 'last' => 'Marcaje', 'email' => 'ana.marcaje@movil.test', 'position' => $onPunch]);
        $beto = collaborator($org, $branch, $schedule, ['number' => 'E1002', 'first' => 'Beto', 'last' => 'Jornada', 'email' => 'beto.jornada@movil.test', 'position' => $duringShift]);
        $carla = collaborator($org, $branch, $schedule, ['number' => 'E1003', 'first' => 'Carla', 'last' => 'Kiosco', 'email' => 'carla.kiosco@movil.test', 'position' => $onPunch, 'pin' => KIOSK_PIN]);
        $dani = collaborator($org, $branch, $schedule, ['number' => 'E1004', 'first' => 'Dani', 'last' => 'Revocado', 'email' => 'dani.revocado@movil.test', 'position' => $onPunch]);

        // Convenio de registro y aviso de privacidad publicados (textos de PRUEBA).
        $agreementBody = "# Convenio de registro electrónico (PRUEBA)\n\nTexto de prueba del convenio: registro de asistencia en el celular personal y ubicación durante la jornada.\n\n- Marcaje con huella o NIP.\n- Ubicación sólo en jornada.";
        PolicyDocument::query()->create([
            'code' => RegistrationDocuments::AGREEMENT,
            'title' => 'Convenio de registro electrónico',
            'version' => '1.0',
            'body_markdown' => $agreementBody,
            'sha256' => hash('sha256', $agreementBody),
            'requires_acknowledgement' => true,
            'published_at' => now()->subMinute(),
            'created_by' => $hr->id,
        ]);
        $privacyBody = "# Aviso de privacidad (PRUEBA)\n\nTexto de prueba del aviso de privacidad para el emulador.";
        $pdfPath = 'policy-documents/'.$org->id.'/AVISO_PRIVACIDAD-1.0-prueba.pdf';
        Storage::disk('local')->put($pdfPath, minimalPdf('Aviso de privacidad (PRUEBA)'));
        PolicyDocument::query()->create([
            'code' => RegistrationDocuments::PRIVACY,
            'title' => 'Aviso de privacidad',
            'version' => '1.0',
            'body_markdown' => $privacyBody,
            'sha256' => hash('sha256', $privacyBody),
            'file_path' => $pdfPath,
            'file_name' => 'aviso-privacidad-prueba.pdf',
            'file_sha256' => hash_file('sha256', Storage::disk('local')->path($pdfPath)),
            'file_size' => Storage::disk('local')->size($pdfPath),
            'requires_acknowledgement' => true,
            'published_at' => now()->subMinute(),
            'created_by' => $hr->id,
        ]);

        // Comunicado importante con confirmación de lectura.
        app(AnnouncementService::class)->create($hr, [
            'title' => 'Comunicado de prueba',
            'body' => 'Confirma que leíste este comunicado de prueba.',
            'priority' => 'high',
            'audience_type' => 'all',
            'audience_ids' => [],
            'scheduled_at' => null,
            'requires_confirmation' => true,
        ]);

        // Rectificación de Ana «por firmar»: salida omitida de ayer, con evidencia, autorizada por el gerente.
        $tmp = sys_get_temp_dir().'/and-movil-'.Str::random(6);
        @mkdir($tmp, 0777, true);
        $png = evidencePng($tmp);
        $yesterday = CarbonImmutable::now('America/Mexico_City')->subDay()->setTime(18, 0);
        $rect = app(RectificationService::class)->submit($ana->user, $ana, [
            'date' => $yesterday->toDateString(),
            'punch_uuid' => null,
            'kind' => 'missing_punch',
            'proposed_type' => 'clock_out',
            'proposed_time' => $yesterday->utc()->toIso8601String(),
            'reason' => 'Olvidé marcar la salida (prueba).',
        ], [new UploadedFile($png, 'evidencia-prueba.png', 'image/png', null, true)]);
        app(RectificationService::class)->authorize($manager, $rect, true, 'Autorizada (prueba).');

        // Kiosco de la sucursal con código de activación.
        ['kiosk' => $kiosk, 'activation_code' => $code] = app(KioskService::class)->create($hr, $branch, 'Kiosco de pruebas');

        $state = [
            'organization_id' => $org->id,
            'password' => TEST_PASSWORD,
            'hr' => $hr->email,
            'manager' => $manager->email,
            'collaborators' => [
                ['email' => $ana->email, 'number' => $ana->employee_number, 'tracking' => 'on_punch'],
                ['email' => $beto->email, 'number' => $beto->employee_number, 'tracking' => 'during_shift'],
                ['email' => $carla->email, 'number' => $carla->employee_number, 'tracking' => 'on_punch', 'pin' => KIOSK_PIN],
                ['email' => $dani->email, 'number' => $dani->employee_number, 'tracking' => 'on_punch'],
            ],
            'geofence' => ['lat' => FENCE_LAT, 'lng' => FENCE_LNG, 'radius_m' => 150],
            'rectification_to_sign' => $rect->id,
            'kiosk' => ['id' => $kiosk->id, 'activation_code' => $code],
        ];
        @mkdir(dirname($stateFile), 0777, true);
        file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        out($state);
        break;

    case 'state':
        out(readState($stateFile));
        break;

    case 'devices':
        org();
        out(Device::query()->where('user_id', userByEmail((string) $arg)->id)->orderBy('id')
            ->get(['id', 'device_uuid', 'name', 'model', 'status', 'pending_reason', 'approved_at', 'revoked_at', 'push_token', 'last_seen_at'])->toArray());
        break;

    case 'approve-device':
        $org = org();
        $user = userByEmail((string) $arg);
        $device = Device::query()->where('user_id', $user->id)->where('status', DeviceStatus::Pending)->latest('id')->firstOrFail();
        app(DeviceService::class)->approve(userByEmail(readState($stateFile)['hr']), $device);
        out(['approved' => $device->id]);
        break;

    case 'revoke-device':
        $org = org();
        $user = userByEmail((string) $arg);
        $device = Device::query()->where('user_id', $user->id)->where('status', DeviceStatus::Approved)->latest('id')->firstOrFail();
        app(DeviceService::class)->revoke(userByEmail(readState($stateFile)['hr']), $device, 'Revocación de prueba (Android)');
        out(['revoked' => $device->id]);
        break;

    case 'expire-token':
        org();
        $n = DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', userByEmail((string) $arg)->id)
            ->update(['expires_at' => now()->subMinute()]);
        out(['expired_tokens' => $n]);
        break;

    case 'authorize-rectifications':
        org();
        $manager = userByEmail(readState($stateFile)['manager']);
        $done = [];
        foreach (RectificationRequest::query()->where('stage', 'por_autorizar')->get() as $r) {
            app(RectificationService::class)->authorize($manager, $r, true, 'Autorizada (prueba Android).');
            $done[] = $r->id;
        }
        out(['authorized' => $done]);
        break;

    case 'validate-rectifications':
        org();
        $hr = userByEmail(readState($stateFile)['hr']);
        $done = [];
        foreach (RectificationRequest::query()->where('stage', 'por_validar')->get() as $r) {
            app(RectificationService::class)->validate($hr, $r, true, 'Validada (prueba Android).');
            $done[] = $r->id;
        }
        out(['validated' => $done]);
        break;

    case 'punches':
        org();
        $emp = Employee::query()->where('user_id', userByEmail((string) $arg)->id)->firstOrFail();
        out(DB::table('attendance_punches')->where('employee_id', $emp->id)->orderBy('id')
            ->get(['id', 'uuid', 'client_uuid', 'type', 'source', 'auth_method', 'server_time', 'device_time', 'received_at', 'synced_at', 'captured_offline', 'clock_skew_seconds', 'latitude', 'longitude', 'geofence_id', 'distance_meters', 'anomalies', 'status'])
            ->map(fn ($r) => (array) $r)->all());
        break;

    case 'duplicates':
        out(DB::table('attendance_punches')->select('client_uuid', DB::raw('count(*) as n'))->groupBy('client_uuid')->having('n', '>', 1)->get()->all());
        break;

    case 'location':
        org();
        $emp = Employee::query()->where('user_id', userByEmail((string) $arg)->id)->firstOrFail();
        out(DB::table('location_points')->where('employee_id', $emp->id)->orderByDesc('id')->limit((int) ($argv[3] ?? 15))->get()->map(fn ($r) => (array) $r)->all());
        break;

    case 'notifications':
        org();
        $user = userByEmail((string) $arg);
        out(DB::table('notifications')->where('notifiable_id', $user->id)->orderByDesc('created_at')->limit(15)->get(['id', 'type', 'data', 'read_at', 'created_at'])->map(fn ($r) => (array) $r)->all());
        break;

    case 'policy':
        org();
        $p = AttendancePolicy::query()->where('is_default', true)->firstOrFail();
        $p->update(['location_mode' => (string) $arg]);
        out(['policy' => $p->id, 'location_mode' => $p->location_mode]);
        break;

    case 'face-required':
        org();
        $p = AttendancePolicy::query()->where('is_default', true)->firstOrFail();
        $p->update(['face_verification_required' => $arg === '1']);
        out(['policy' => $p->id, 'face_verification_required' => $p->face_verification_required]);
        break;

    case 'kiosk-code':
        org();
        $state = readState($stateFile);
        $kiosk = Kiosk::query()->findOrFail($state['kiosk']['id']);
        $code = app(KioskService::class)->regenerateCode(userByEmail($state['hr']), $kiosk);
        $state['kiosk']['activation_code'] = $code;
        file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        out(['activation_code' => $code]);
        break;

    default:
        fwrite(STDERR, "Comando desconocido: {$cmd}\n");
        exit(1);
}
