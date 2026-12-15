<?php

namespace App\Domain\Biometrics\Fingerprint;

use App\Domain\Attendance\AttendanceException;
use App\Domain\Attendance\EffectiveTimeline;
use App\Domain\Attendance\PunchInput;
use App\Domain\Attendance\PunchRecorder;
use App\Domain\Audit\AuditLogger;
use App\Domain\Security\KioskService;
use App\Enums\AuthMethod;
use App\Enums\EmployeeStatus;
use App\Enums\PunchSource;
use App\Enums\PunchType;
use App\Models\Employee;
use App\Models\FingerprintEnrollment;
use App\Models\Kiosk;
use App\Models\Punch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Operación de huella en el kiosco:
 *
 *  - `roster()`: SÓLO las plantillas activas de los colaboradores asignados hoy a la
 *    sucursal del kiosco (identificación 1:N local, también sin internet). Es una foto
 *    completa: lo que ya no aparece (revocado, cancelado, cambio de sucursal) el kiosco
 *    lo borra de IndexedDB en la siguiente conexión.
 *  - `punch()`: marcaje identificado por huella en el kiosco. Exige la firma HMAC del
 *    kiosco (clave entregada al activarlo) y se escribe con PunchRecorder (secuencia,
 *    límite diario, documentos, cadena de integridad; idempotente por client_uuid). La
 *    hora oficial la resuelve PunchRecorder (captura sin conexión: hora del dispositivo
 *    si es coherente; si no, recepción y anomalía).
 */
final class KioskFingerprintService
{
    public function __construct(
        private readonly KioskService $kiosks,
        private readonly KioskFingerprintKeys $keys,
        private readonly PunchRecorder $recorder,
        private readonly AuditLogger $audit,
        private readonly EffectiveTimeline $timeline,
    ) {}

    /**
     * Siguiente marcaje esperado (entrada → salida a comida → regreso → salida). Es sólo
     * la propuesta; la validación final (secuencia y límite diario) la hace PunchRecorder.
     *
     * @return array{expected: PunchType, allowed: list<PunchType>}
     */
    public function nextFor(FingerprintEnrollment $enrollment): array
    {
        $expected = $this->timeline->nextExpected($enrollment->employee_id, CarbonImmutable::now('UTC'));

        return [
            'expected' => $expected,
            'allowed' => array_values(array_filter(PunchType::cases(), fn (PunchType $t) => $this->timeline->isAllowed($t, $expected))),
        ];
    }

    /**
     * @return array{revision: string, generated_at: string, enrollments: list<array{id: string, employee_number: string, employee_name: string, finger: int, format: string, templates: list<string>}>}
     */
    public function roster(Kiosk $kiosk): array
    {
        $today = CarbonImmutable::now($this->kiosks->timezone($kiosk))->toDateString();

        $employeeIds = DB::table('employment_assignments as ea')
            ->join('employments as em', 'em.id', '=', 'ea.employment_id')
            ->join('employees as e', 'e.id', '=', 'em.employee_id')
            ->where('e.organization_id', $kiosk->organization_id)
            ->where('ea.branch_id', $kiosk->branch_id)
            ->whereDate('ea.effective_from', '<=', $today)
            ->where(fn ($w) => $w->whereNull('ea.effective_to')->orWhereDate('ea.effective_to', '>=', $today))
            ->where('e.status', '!=', EmployeeStatus::Inactive->value)
            ->pluck('em.employee_id')->unique()->values()->all();

        $enrollments = FingerprintEnrollment::query()->withoutGlobalScopes()
            ->where('organization_id', $kiosk->organization_id)
            ->whereIn('employee_id', $employeeIds)
            ->where('status', FingerprintEnrollment::STATUS_ACTIVE)
            ->whereNotNull('templates')
            ->with(['employee' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('id')
            ->get();

        $items = [];
        foreach ($enrollments as $e) {
            $items[] = [
                'id' => $e->uuid,
                'employee_number' => (string) $e->employee->employee_number,
                'employee_name' => $e->employee->fullName(),
                'finger' => $e->finger,
                'format' => $e->template_format,
                'templates' => array_values((array) $e->templates),
            ];
        }

        $revision = hash('sha256', implode(',', $enrollments->map(fn ($e) => $e->uuid.':'.$e->updated_at->getTimestamp())->all()));
        $this->kiosks->touch($kiosk);

        return ['revision' => $revision, 'generated_at' => now()->utc()->toIso8601String(), 'enrollments' => $items];
    }

    /**
     * @param  array{client_uuid:string, enrollment_id:string, type:string, device_time:string, timezone?:string|null, captured_offline?:bool, score:int, signature:string, synced_at?:string|null}  $data
     * @return array{punch: Punch, duplicate: bool, employee: Employee}
     */
    public function punch(Kiosk $kiosk, array $data, ?string $ip, ?string $userAgent): array
    {
        $raw = (string) $data['device_time'];
        $score = (int) $data['score'];
        $canonical = KioskFingerprintKeys::canonical((string) $data['client_uuid'], (string) $data['type'], $raw, (string) $data['enrollment_id'], (string) $kiosk->uuid, $score);
        $deviceTime = CarbonImmutable::parse($raw)->utc();
        if (! $this->keys->verify($kiosk, $canonical, (string) $data['signature'], $deviceTime)) {
            throw new AttendanceException('invalid_signature', 'La firma del kiosco no es válida.', 401);
        }
        if ($score < (int) config('fingerprint.match.min_score', 40)) {
            throw new AttendanceException('fingerprint_no_match', 'Huella no reconocida.', 422);
        }

        /** @var FingerprintEnrollment|null $enrollment */
        $enrollment = FingerprintEnrollment::query()->withoutGlobalScopes()
            ->where('organization_id', $kiosk->organization_id)
            ->where('uuid', (string) $data['enrollment_id'])
            ->first();
        $offline = (bool) ($data['captured_offline'] ?? false);
        if ($enrollment === null) {
            throw new AttendanceException('fingerprint_unknown', 'Registro de huella no encontrado.', 404);
        }
        // Revocada: sólo vale lo capturado sin conexión ANTES de la revocación (el kiosco
        // aún no se enteraba). En línea nunca.
        if (! $enrollment->isActive()) {
            $revokedAt = $enrollment->revoked_at ?? $enrollment->template_erased_at;
            if (! $offline || $revokedAt === null || $deviceTime->gte($revokedAt)) {
                throw new AttendanceException('fingerprint_revoked', 'La huella ya no está autorizada. Acude con Recursos Humanos.', 403);
            }
        }

        /** @var Employee $employee */
        $employee = Employee::query()->withoutGlobalScopes()->findOrFail($enrollment->employee_id);
        $user = $employee->user_id !== null ? User::query()->find($employee->user_id) : null;
        if ($user === null || $employee->status === EmployeeStatus::Inactive || ! $user->isActive()) {
            throw new AttendanceException('kiosk_employee_inactive', 'Tu registro no está activo. Acude con Recursos Humanos.', 403);
        }
        $day = ($offline && $deviceTime->lte(now()) ? $deviceTime : CarbonImmutable::now('UTC'))
            ->setTimezone($this->kiosks->timezone($kiosk))->toDateString();
        if (! $this->assignedTo($employee, (int) $kiosk->branch_id, $day)) {
            throw new AttendanceException('kiosk_wrong_branch', 'No estás asignado a esta sucursal.', 403);
        }

        $input = new PunchInput(
            clientUuid: (string) $data['client_uuid'],
            type: PunchType::from((string) $data['type']),
            source: PunchSource::Kiosk,
            authMethod: AuthMethod::KioskFingerprint,
            deviceTime: $deviceTime,
            deviceTimeRaw: $raw,
            timezone: (string) ($data['timezone'] ?? ''),
            deviceUuid: $kiosk->device_uuid,
            nonce: null,
            signature: (string) $data['signature'],
            capturedOffline: $offline,
            latitude: null,
            longitude: null,
            accuracyMeters: null,
            locationCapturedAt: null,
            locationMocked: null,
            faceVerificationId: null,
            ipAddress: $ip,
            userAgent: $userAgent,
            kioskId: $kiosk->id,
            syncedAt: isset($data['synced_at']) ? CarbonImmutable::parse((string) $data['synced_at'])->utc() : null,
        );

        $result = $this->recorder->record($user, $employee, $input, null);
        if (! $result['duplicate']) {
            $this->audit->log('kiosk.fingerprint_punch', $result['punch'], 'Marcaje por huella en kiosco.', [
                'kiosk_id' => $kiosk->id,
                'enrollment_id' => $enrollment->id,
                'finger' => $enrollment->finger,
                'score' => $score,
                'captured_offline' => $offline,
            ], $kiosk->organization_id);
        }
        $this->kiosks->touch($kiosk);

        return $result + ['employee' => $employee];
    }

    /**
     * Estado del lector y de la cola reportado por el kiosco (para Dispositivos).
     *
     * @param  array<string, mixed>  $report
     */
    public function report(Kiosk $kiosk, array $report): void
    {
        $kiosk->forceFill([
            'fingerprint_reader' => [
                'status' => Str::limit((string) ($report['status'] ?? 'unknown'), 20, ''),
                'product' => isset($report['product']) ? Str::limit((string) $report['product'], 60, '') : null,
                'firmware' => isset($report['firmware']) ? Str::limit((string) $report['firmware'], 20, '') : null,
                'pending' => max(0, (int) ($report['pending'] ?? 0)),
                'templates' => max(0, (int) ($report['templates'] ?? 0)),
                'revision' => isset($report['revision']) ? Str::limit((string) $report['revision'], 64, '') : null,
                'app_version' => isset($report['app_version']) ? Str::limit((string) $report['app_version'], 40, '') : null,
                'reported_at' => now()->utc()->toIso8601String(),
            ],
            'last_seen_at' => now(),
        ])->saveQuietly();
    }

    private function assignedTo(Employee $employee, int $branchId, string $day): bool
    {
        return DB::table('employment_assignments as ea')
            ->join('employments as em', 'em.id', '=', 'ea.employment_id')
            ->where('em.employee_id', $employee->id)
            ->where('ea.branch_id', $branchId)
            ->whereDate('ea.effective_from', '<=', $day)
            ->where(fn ($w) => $w->whereNull('ea.effective_to')->orWhereDate('ea.effective_to', '>=', $day))
            ->exists();
    }
}
