<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Attendance\AttendanceException;
use App\Domain\Biometrics\Fingerprint\FingerprintEnrollmentService;
use App\Domain\Biometrics\Fingerprint\KioskFingerprintKeys;
use App\Domain\Biometrics\Fingerprint\KioskFingerprintService;
use App\Enums\PunchType;
use App\Http\Middleware\AuthenticateKiosk;
use App\Http\Resources\V1\ApiFormat;
use App\Models\FingerprintEnrollment;
use App\Models\Kiosk;
use App\Models\Punch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Huella digital en el kiosco de sucursal (contrato: `KioskFingerprint*` en
 * packages/contracts/src/api.ts). Autenticado con el token del kiosco.
 */
final class KioskFingerprintController extends ApiController
{
    private const ATTEMPTS_PER_MINUTE = 10;

    public function __construct(
        private readonly KioskFingerprintService $service,
        private readonly FingerprintEnrollmentService $enrollments,
        private readonly KioskFingerprintKeys $keys,
    ) {}

    /**
     * POST /kiosk/fingerprints/key → KioskFingerprintKey (una sola vez por activación).
     */
    public function key(Request $request): JsonResponse
    {
        $kiosk = AuthenticateKiosk::kiosk($request);
        $key = $this->keys->provision($kiosk);

        return $this->data(['secret' => $key['secret'], 'key_id' => $key['key_id'], 'kiosk_id' => $kiosk->uuid, 'issued_at' => $key['issued_at']], 201);
    }

    /**
     * GET /kiosk/fingerprints → KioskFingerprintRoster (sólo la sucursal del kiosco).
     */
    public function roster(Request $request): JsonResponse
    {
        $kiosk = AuthenticateKiosk::kiosk($request);
        if ($this->keys->current($kiosk) === null) {
            throw new AttendanceException('fingerprint_key_missing', 'El kiosco aún no tiene clave de huella.', 409);
        }

        return $this->data($this->service->roster($kiosk));
    }

    /**
     * POST /kiosk/fingerprints/status → 204. Estado del lector y de la cola.
     */
    public function status(Request $request): JsonResponse
    {
        $kiosk = AuthenticateKiosk::kiosk($request);
        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(['no_reader', 'unsupported', 'ready', 'error', 'needs_permission'])],
            'product' => ['nullable', 'string', 'max:60'],
            'firmware' => ['nullable', 'string', 'max:20'],
            'pending' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'templates' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'revision' => ['nullable', 'string', 'max:64'],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);
        $this->service->report($kiosk, $data);

        return response()->json(null, 204);
    }

    /**
     * POST /kiosk/fingerprints/consent {employee_number, pin} → KioskFingerprintConsent.
     */
    public function consent(Request $request): JsonResponse
    {
        $kiosk = AuthenticateKiosk::kiosk($request);
        $data = $request->validate(['employee_number' => ['required', 'string', 'max:40'], 'pin' => ['required', 'string', 'max:12']]);
        $this->throttle($kiosk, (string) $data['employee_number']);
        $prepared = $this->enrollments->prepare($kiosk, (string) $data['employee_number'], (string) $data['pin']);
        $doc = $prepared['document'];

        return $this->data([
            'employee_name' => $prepared['employee']->fullName(),
            'fingers' => $prepared['fingers'],
            'max_fingers' => (int) config('fingerprint.enrollment.max_fingers', 2),
            'captures_per_finger' => (int) config('fingerprint.enrollment.captures_per_finger', 3),
            'document' => [
                'title' => (string) $doc->title,
                'version' => $doc->version,
                'text' => trim((string) $doc->body_markdown),
                'sha256' => (string) $doc->sha256,
            ],
        ]);
    }

    /**
     * POST /kiosk/fingerprints/enrollments → KioskFingerprintEnrollmentReceipt (201).
     */
    public function enroll(Request $request): JsonResponse
    {
        $kiosk = AuthenticateKiosk::kiosk($request);
        $data = $request->validate([
            'employee_number' => ['required', 'string', 'max:40'],
            'pin' => ['required', 'string', 'max:12'],
            'consent_accepted' => ['required', 'accepted'],
            'consent_sha256' => ['required', 'string', 'size:64'],
            'authorizer_number' => ['required', 'string', 'max:40'],
            'authorizer_pin' => ['required', 'string', 'max:12'],
            'finger' => ['required', 'integer', 'between:1,10'],
            'templates' => ['required', 'array', 'size:'.(int) config('fingerprint.enrollment.captures_per_finger', 3)],
            'templates.*' => ['required', 'string', 'max:4096'],
            'quality' => ['nullable', 'array'],
            'quality.reader' => ['nullable', 'string', 'max:60'],
        ], [
            'consent_accepted.required' => 'El colaborador debe aceptar el consentimiento.',
            'consent_accepted.accepted' => 'El colaborador debe aceptar el consentimiento.',
        ]);
        $this->throttle($kiosk, (string) $data['employee_number']);
        $this->throttle($kiosk, (string) $data['authorizer_number']);

        $enrollment = $this->enrollments->enroll($kiosk, [
            'employee_number' => (string) $data['employee_number'],
            'pin' => (string) $data['pin'],
            'consent_sha256' => (string) $data['consent_sha256'],
            'authorizer_number' => (string) $data['authorizer_number'],
            'authorizer_pin' => (string) $data['authorizer_pin'],
            'finger' => (int) $data['finger'],
            'templates' => array_map('strval', (array) $data['templates']),
            'quality' => (array) ($data['quality'] ?? []),
        ]);

        return $this->data([
            'id' => $enrollment->uuid,
            'finger' => $enrollment->finger,
            'finger_label' => $enrollment->fingerLabel(),
            'status' => $enrollment->status,
            'consent_at' => ApiFormat::dateTime($enrollment->consent_at),
        ], 201);
    }

    /**
     * POST /kiosk/fingerprints/punches {punches: [...]} → KioskSyncResponse. Cola del
     * kiosco (en línea y sin conexión); cada elemento por separado e idempotente.
     */
    public function punches(Request $request): JsonResponse
    {
        $kiosk = AuthenticateKiosk::kiosk($request);
        $request->validate(['punches' => ['required', 'array', 'min:1', 'max:200']]);

        $results = [];
        foreach ((array) $request->input('punches') as $item) {
            $item = (array) $item;
            $clientUuid = is_string($item['client_uuid'] ?? null) ? $item['client_uuid'] : '';
            try {
                $data = Validator::make($item, [
                    'client_uuid' => ['required', 'uuid'],
                    'enrollment_id' => ['required', 'uuid'],
                    'type' => ['required', Rule::enum(PunchType::class)],
                    'device_time' => ['required', 'string', 'max:40', 'date'],
                    'timezone' => ['nullable', 'string', 'max:64', 'timezone:all'],
                    'captured_offline' => ['required', 'boolean'],
                    'score' => ['required', 'integer', 'min:0', 'max:1000'],
                    'signature' => ['required', 'string', 'size:64'],
                    'synced_at' => ['nullable', 'date'],
                ])->validate();
                $result = $this->service->punch($kiosk, [
                    'client_uuid' => (string) $data['client_uuid'],
                    'enrollment_id' => (string) $data['enrollment_id'],
                    'type' => (string) $data['type'],
                    'device_time' => (string) $data['device_time'],
                    'timezone' => $data['timezone'] ?? null,
                    'captured_offline' => (bool) $data['captured_offline'],
                    'score' => (int) $data['score'],
                    'signature' => (string) $data['signature'],
                    'synced_at' => $data['synced_at'] ?? null,
                ], $request->ip(), $request->userAgent());
                $results[] = [
                    'client_uuid' => $clientUuid,
                    'result' => $result['duplicate'] ? 'duplicate' : 'created',
                    'punch' => $this->receipt($result['punch'], $result['employee']->fullName(), $result['duplicate']),
                ];
            } catch (AttendanceException $e) {
                $error = ['message' => $e->getMessage(), 'code' => $e->errorCode];
                if ($e->legacyCode !== null) {
                    $error['legacy_code'] = $e->legacyCode;
                }
                $results[] = ['client_uuid' => $clientUuid, 'result' => 'rejected', 'error' => $error];
            } catch (ValidationException $e) {
                $results[] = ['client_uuid' => $clientUuid, 'result' => 'rejected', 'error' => ['message' => $e->getMessage(), 'code' => 'validation_failed', 'errors' => $e->errors()]];
            }
        }

        return $this->data(['results' => $results]);
    }

    /**
     * GET /kiosk/fingerprints/next/{enrollment} → siguiente marcaje propuesto (en línea).
     */
    public function next(Request $request, string $enrollment): JsonResponse
    {
        $kiosk = AuthenticateKiosk::kiosk($request);
        /** @var FingerprintEnrollment|null $model */
        $model = FingerprintEnrollment::query()->withoutGlobalScopes()
            ->where('organization_id', $kiosk->organization_id)
            ->where('uuid', $enrollment)
            ->where('status', FingerprintEnrollment::STATUS_ACTIVE)
            ->first();
        abort_if($model === null, 404);

        $next = $this->service->nextFor($model);

        return $this->data([
            'next_type' => $next['expected']->value,
            'next_label' => $next['expected']->label(),
            'allowed' => array_map(fn (PunchType $t) => $t->value, $next['allowed']),
        ]);
    }

    private function throttle(Kiosk $kiosk, string $employeeNumber): void
    {
        $key = 'kiosk:'.$kiosk->id.':'.mb_strtolower($employeeNumber);
        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS_PER_MINUTE)) {
            throw new AttendanceException('rate_limited', 'Demasiados intentos. Espera un momento.', 429);
        }
        RateLimiter::hit($key, 60);
    }

    /**
     * @return array<string, mixed>
     */
    private function receipt(Punch $punch, string $employeeName, bool $duplicate): array
    {
        return [
            'id' => $punch->uuid,
            'client_uuid' => $punch->client_uuid,
            'type' => $punch->type->value,
            'server_time' => ApiFormat::dateTime($punch->server_time),
            'status' => $punch->status->value,
            'captured_offline' => (bool) $punch->captured_offline,
            'employee_name' => $employeeName,
            'duplicate' => $duplicate,
        ];
    }
}
