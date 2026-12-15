<?php

namespace App\Domain\Biometrics\Fingerprint;

use App\Domain\Attendance\AttendanceException;
use App\Domain\Audit\AuditLogger;
use App\Domain\Security\KioskService;
use App\Domain\Security\PermissionCatalog;
use App\Domain\Signatures\SignaturePinService;
use App\Models\Employee;
use App\Models\FingerprintEnrollment;
use App\Models\Kiosk;
use App\Models\PolicyDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Enrolamiento de huella en el kiosco ACTIVADO de la sucursal (dato personal
 * sensible, LFPDPPP):
 *
 *  - El colaborador se identifica (número + NIP) y acepta el consentimiento expreso
 *    vigente (documento HUELLA o, si no existe, BIOMETRIA). Sin documento publicado no
 *    hay enrolamiento.
 *  - Lo autoriza en el mismo kiosco un usuario con `fingerprints.enroll` y la sucursal
 *    en su alcance (número + NIP). Nadie autoriza su propio registro; super admin y
 *    «Administrador de plataforma» nunca (operativo).
 *  - 1–2 dedos activos por colaborador, 3 capturas (plantillas de minucias) por dedo.
 *    Volver a registrar un dedo sustituye (revoca) el anterior.
 *  - Sin borrado físico: revocar = estatus; cancelación ARCO = vaciar `templates`
 *    (excepción legal documentada, igual que la plantilla facial).
 */
final class FingerprintEnrollmentService
{
    public const PERMISSION = 'fingerprints.enroll';

    public function __construct(
        private readonly KioskService $kiosks,
        private readonly SignaturePinService $pins,
        private readonly AuditLogger $audit,
    ) {}

    public function consentDocument(int $organizationId): ?PolicyDocument
    {
        foreach ([(string) config('fingerprint.consent_document_code', 'HUELLA'), (string) config('fingerprint.consent_fallback_code', 'BIOMETRIA')] as $code) {
            $doc = PolicyDocument::query()->withoutGlobalScopes()
                ->where('organization_id', $organizationId)
                ->where('code', $code)
                ->whereNotNull('published_at')->where('published_at', '<=', now())
                ->whereNull('deleted_at')
                ->orderByDesc('published_at')->orderByDesc('id')
                ->first();
            if ($doc !== null) {
                return $doc;
            }
        }

        return null;
    }

    /**
     * Paso 1 en el kiosco: identifica al colaborador y devuelve el consentimiento que debe aceptar.
     *
     * @return array{employee: Employee, document: PolicyDocument, fingers: list<int>}
     */
    public function prepare(Kiosk $kiosk, string $employeeNumber, string $pin): array
    {
        $employee = $this->kiosks->identify($kiosk, $employeeNumber, $pin);
        $document = $this->consentDocument((int) $kiosk->organization_id);
        if ($document === null) {
            throw new AttendanceException('fingerprint_consent_missing', 'RH aún no publica el consentimiento para huella.', 409);
        }

        return ['employee' => $employee, 'document' => $document, 'fingers' => $this->activeFingers($employee)];
    }

    /**
     * Paso 2: registra el dedo con 3 plantillas, consentimiento aceptado y autorización.
     *
     * @param  array{employee_number:string, pin:string, consent_sha256:string, authorizer_number:string, authorizer_pin:string, finger:int, templates:list<string>, quality?:array<string,mixed>}  $data
     */
    public function enroll(Kiosk $kiosk, array $data): FingerprintEnrollment
    {
        $prepared = $this->prepare($kiosk, $data['employee_number'], $data['pin']);
        $employee = $prepared['employee'];
        $document = $prepared['document'];

        if (! hash_equals((string) $document->sha256, strtolower($data['consent_sha256']))) {
            throw new AttendanceException('fingerprint_consent_outdated', 'El consentimiento cambió. Vuelve a leerlo y aceptarlo.', 409);
        }

        $authorizer = $this->authorizer($kiosk, $data['authorizer_number'], $data['authorizer_pin']);
        if ($authorizer->id === $employee->user_id) {
            throw new AttendanceException('fingerprint_self_authorization', 'Nadie autoriza su propio registro.', 403);
        }

        $finger = (int) $data['finger'];
        if (! array_key_exists($finger, FingerprintEnrollment::FINGERS)) {
            throw ValidationException::withMessages(['finger' => 'Dedo no válido.']);
        }
        $templates = array_values($data['templates']);
        if (count($templates) !== (int) config('fingerprint.enrollment.captures_per_finger', 3)) {
            throw ValidationException::withMessages(['templates' => 'Se requieren 3 capturas del dedo.']);
        }
        $summary = [];
        foreach ($templates as $i => $tpl) {
            if (! FingerprintTemplate::acceptable((string) $tpl)) {
                throw ValidationException::withMessages(["templates.{$i}" => 'Captura de baja calidad. Repite el registro.']);
            }
            $summary[] = FingerprintTemplate::inspect((string) $tpl);
        }

        $active = $this->activeFingers($employee);
        if (! in_array($finger, $active, true) && count($active) >= (int) config('fingerprint.enrollment.max_fingers', 2)) {
            throw new AttendanceException('fingerprint_limit', 'Ya hay 2 dedos registrados. Revoca uno antes.', 409);
        }

        return DB::transaction(function () use ($kiosk, $employee, $document, $authorizer, $finger, $templates, $summary, $data) {
            FingerprintEnrollment::query()
                ->where('employee_id', $employee->id)
                ->where('finger', $finger)
                ->where('status', FingerprintEnrollment::STATUS_ACTIVE)
                ->lockForUpdate()
                ->get()
                ->each(fn (FingerprintEnrollment $old) => $this->markRevoked($old, $authorizer, 'Sustituido por un nuevo registro.'));

            $enrollment = FingerprintEnrollment::query()->create([
                'uuid' => (string) Str::uuid(),
                'organization_id' => $employee->organization_id,
                'employee_id' => $employee->id,
                'branch_id' => $kiosk->branch_id,
                'kiosk_id' => $kiosk->id,
                'finger' => $finger,
                'templates' => $templates,
                'template_format' => (string) config('fingerprint.template_format'),
                'capture_count' => count($templates),
                'quality' => [
                    'minutiae' => array_map(fn ($s) => $s['minutiae'] ?? 0, $summary),
                    'quality' => array_map(fn ($s) => $s['quality'] ?? 0, $summary),
                    'reader' => isset($data['quality']['reader']) ? Str::limit((string) $data['quality']['reader'], 60, '') : null,
                ],
                'consent_at' => now(),
                'consent_document_id' => $document->id,
                'consent_document_sha256' => $document->sha256,
                'authorized_by' => $authorizer->id,
                'status' => FingerprintEnrollment::STATUS_ACTIVE,
            ]);

            $this->audit->log('biometrics.fingerprint.enrolled', $employee, 'Registro de huella con consentimiento expreso.', [
                'enrollment_id' => $enrollment->id,
                'finger' => $finger,
                'kiosk_id' => $kiosk->id,
                'authorized_by' => $authorizer->id,
                'consent_document_id' => $document->id,
                'consent_document_sha256' => $document->sha256,
            ], $employee->organization_id);

            return $enrollment;
        });
    }

    public function revoke(User $actor, FingerprintEnrollment $enrollment, string $reason): void
    {
        DB::transaction(function () use ($actor, $enrollment, $reason) {
            $this->markRevoked($enrollment, $actor, $reason);
            $this->audit->log('biometrics.fingerprint.revoked', $enrollment->employee, 'Registro de huella revocado.', [
                'enrollment_id' => $enrollment->id,
                'reason' => $reason,
            ], $enrollment->organization_id);
        });
    }

    /**
     * Derecho de cancelación del titular (ARCO): excepción legal a «nada se borra».
     * Se vacían las plantillas; el registro y su bitácora se conservan.
     */
    public function erase(User $actor, FingerprintEnrollment $enrollment, string $reason): void
    {
        DB::transaction(function () use ($actor, $enrollment, $reason) {
            if ($enrollment->status !== FingerprintEnrollment::STATUS_REVOKED) {
                $this->markRevoked($enrollment, $actor, $reason);
            }
            $enrollment->forceFill(['templates' => null, 'template_erased_at' => now()])->save();

            $this->audit->log('biometrics.fingerprint.template_erased', $enrollment->employee, 'Plantilla de huella cancelada (derecho ARCO).', [
                'enrollment_id' => $enrollment->id,
                'reason' => $reason,
                'legal_basis' => 'LFPDPPP: derecho de cancelación de datos personales sensibles',
            ], $enrollment->organization_id);
        });
    }

    /**
     * @return list<int>
     */
    public function activeFingers(Employee $employee): array
    {
        return FingerprintEnrollment::query()->withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->where('status', FingerprintEnrollment::STATUS_ACTIVE)
            ->whereNotNull('templates')
            ->pluck('finger')->map(fn ($f) => (int) $f)->values()->all();
    }

    /**
     * Usuario que autoriza en el kiosco (número de empleado + NIP).
     */
    private function authorizer(Kiosk $kiosk, string $employeeNumber, string $pin): User
    {
        $invalid = fn () => new AttendanceException('kiosk_invalid_credentials', 'Número de empleado o NIP incorrecto.', 401);

        /** @var Employee|null $employee */
        $employee = Employee::query()->withoutGlobalScopes()
            ->where('organization_id', $kiosk->organization_id)
            ->where('employee_number', $employeeNumber)
            ->first();
        $user = $employee?->user_id !== null ? User::query()->find($employee->user_id) : null;
        if ($user === null) {
            throw $invalid();
        }
        try {
            $ok = $this->pins->verify($user, $pin);
        } catch (ValidationException) {
            $locked = $this->pins->isLocked($user);
            throw new AttendanceException($locked ? 'pin_locked' : 'pin_not_set', $locked
                ? 'NIP bloqueado por intentos fallidos. Intenta más tarde.'
                : 'Aún no defines tu NIP.', $locked ? 423 : 422);
        }
        if (! $ok) {
            $this->audit->log('kiosk.fingerprint_authorizer_pin_failed', $kiosk, "NIP incorrecto de quien autoriza huella: {$kiosk->name}", ['employee_id' => $employee?->id], $kiosk->organization_id);
            throw $invalid();
        }

        if (! $user->isActive() || ! $user->belongsToOrganization((int) $kiosk->organization_id)
            || $user->is_super_admin
            || $user->hasRole(PermissionCatalog::ROLE_PLATFORM_ADMIN)
            || ! $user->can(self::PERMISSION)) {
            throw new AttendanceException('fingerprint_forbidden', 'No tienes permiso para registrar huellas.', 403);
        }

        $full = $user->organizations()
            ->where('organizations.id', $kiosk->organization_id)
            ->wherePivot('status', 'active')
            ->wherePivot('access_all_branches', true)
            ->exists();
        if (! $full && ! $user->branches()->where('branches.id', $kiosk->branch_id)->exists()) {
            throw new AttendanceException('fingerprint_forbidden', 'Esta sucursal no está a tu cargo.', 403);
        }

        return $user;
    }

    private function markRevoked(FingerprintEnrollment $enrollment, User $actor, string $reason): void
    {
        $enrollment->forceFill([
            'status' => FingerprintEnrollment::STATUS_REVOKED,
            'revoked_at' => now(),
            'revoked_by' => $actor->id,
            'revocation_reason' => Str::limit($reason, 250, ''),
        ])->save();
    }
}
