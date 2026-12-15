<?php

namespace App\Domain\Biometrics;

use App\Domain\Attendance\AttendanceException;
use App\Domain\Audit\AuditLogger;
use App\Domain\Security\PermissionCatalog;
use App\Models\Device;
use App\Models\DocumentAcknowledgement;
use App\Models\Employee;
use App\Models\FaceEnrollment;
use App\Models\PolicyDocument;
use App\Models\User;
use App\Notifications\FaceEnrollmentReviewed;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registro de rostro desde la app del colaborador (sucursales sin RH presente).
 *
 * 1. El colaborador, desde SU dispositivo aprobado, acepta el consentimiento
 *    biométrico publicado (código BIOMETRIA, acuse inmutable) y envía 3–5 fotos.
 * 2. El motor valida rostro único, calidad, prueba de vida pasiva y consistencia;
 *    si pasa, la plantilla se guarda cifrada en estado `pending` junto con UNA foto
 *    de frente cifrada para la revisión.
 * 3. Alguien de RH (employees.update) compara la foto con el expediente y aprueba o
 *    rechaza con motivo. Nadie revisa su propio rostro; el superadministrador y el
 *    administrador de plataforma nunca autorizan. Al aprobar, el registro activo
 *    anterior se revoca (sin borrado) y el nuevo pasa a `active`.
 *
 * Mientras está `pending` NO se usa para verificar (`FaceEnrollment::scopeActive`).
 * La foto de revisión se vacía al decidir: sólo queda la plantilla cifrada.
 */
final class FaceSelfEnrollmentService
{
    public const STATE_NONE = 'none';

    public const STATE_PENDING = 'pending_review';

    public const STATE_ACTIVE = 'active';

    public const STATE_REJECTED = 'rejected';

    public function __construct(
        private readonly FaceVerificationProvider $provider,
        private readonly FaceEnrollmentService $enrollments,
        private readonly AuditLogger $audit,
    ) {}

    public function consentDocument(): ?PolicyDocument
    {
        return $this->enrollments->consentDocument();
    }

    public function available(): bool
    {
        return $this->provider->available() && $this->consentDocument() !== null;
    }

    /**
     * Estado visible para el colaborador. Un registro activo prevalece; si además
     * hay uno nuevo en revisión, se informa la revisión.
     *
     * @return array{state: string, enrollment: ?FaceEnrollment}
     */
    public function state(Employee $employee): array
    {
        $pending = $this->latest($employee, [FaceEnrollment::STATUS_PENDING]);
        if ($pending !== null) {
            return ['state' => self::STATE_PENDING, 'enrollment' => $pending];
        }

        $active = FaceEnrollment::query()->where('employee_id', $employee->id)->active()->latest('id')->first();
        $rejected = $this->latest($employee, [FaceEnrollment::STATUS_REJECTED]);
        // Un rechazo posterior al registro activo se informa (motivo); el activo sigue vigente.
        if ($rejected !== null && ($active === null || $rejected->id > $active->id)) {
            return ['state' => self::STATE_REJECTED, 'enrollment' => $rejected];
        }
        if ($active !== null) {
            return ['state' => self::STATE_ACTIVE, 'enrollment' => $active];
        }

        return ['state' => self::STATE_NONE, 'enrollment' => null];
    }

    /**
     * @param  list<string>  $jpegFrames  el primero debe ser de frente (foto de revisión)
     */
    public function submit(
        User $user,
        Employee $employee,
        Device $device,
        array $jpegFrames,
        string $clientUuid,
        int $consentDocumentId,
        ?string $ip = null,
        ?string $userAgent = null,
    ): EnrollmentOutcome|FaceEnrollment {
        // Idempotencia: el mismo envío no se procesa dos veces.
        $existing = FaceEnrollment::query()->where('client_uuid', $clientUuid)->first();
        if ($existing !== null) {
            if ($existing->employee_id !== $employee->id) {
                throw new AttendanceException('validation_failed', 'El identificador del envío ya se usó.', 422);
            }

            return $existing;
        }

        if (! $this->provider->available()) {
            throw new AttendanceException('face_unavailable', 'El registro facial no está disponible en este momento.', 503);
        }
        $document = $this->consentDocument()
            ?? throw new AttendanceException('face_consent_unavailable', 'Tu empresa aún no publica el consentimiento biométrico.', 409);
        if ($document->id !== $consentDocumentId) {
            throw new AttendanceException('face_consent_outdated', 'El consentimiento cambió. Revísalo de nuevo.', 409);
        }

        try {
            $outcome = $this->provider->enroll($jpegFrames);
        } catch (FaceServiceException) {
            throw new AttendanceException('face_unavailable', 'El registro facial no está disponible en este momento.', 503);
        }
        if (! $outcome->ok || $outcome->template === null) {
            $this->audit->log('biometrics.face.self_submission_failed', $employee, 'Registro facial desde la app no superó la validación.', [
                'result' => $outcome->result,
                'reasons' => $outcome->reasons,
                'device_id' => $device->id,
            ], $employee->organization_id);

            return $outcome;
        }

        return DB::transaction(function () use ($user, $employee, $device, $jpegFrames, $clientUuid, $document, $outcome, $ip, $userAgent) {
            $this->acknowledgeConsent($user, $employee, $device, $document, $ip, $userAgent);

            // Un envío nuevo sustituye al que seguía en revisión.
            FaceEnrollment::query()
                ->where('employee_id', $employee->id)
                ->where('status', FaceEnrollment::STATUS_PENDING)
                ->lockForUpdate()
                ->get()
                ->each(function (FaceEnrollment $old) use ($user) {
                    $old->forceFill([
                        'status' => FaceEnrollment::STATUS_REVOKED,
                        'revoked_at' => now(),
                        'revoked_by' => $user->id,
                        'revocation_reason' => 'Sustituido por un nuevo envío desde la app.',
                    ])->save();
                    $this->purgePhoto($old);
                });

            $enrollment = FaceEnrollment::query()->create([
                'organization_id' => $employee->organization_id,
                'employee_id' => $employee->id,
                'provider' => (string) $this->provider->name(),
                'external_subject_id' => (string) Str::uuid(),
                'template' => $outcome->template,
                'template_version' => $this->provider->templateVersion(),
                'quality' => $outcome->quality,
                'consent_at' => now(),
                'consent_document_id' => $document->id,
                'consent_document_sha256' => $document->sha256,
                'identity_verified_by' => null,
                'status' => FaceEnrollment::STATUS_PENDING,
                'source' => FaceEnrollment::SOURCE_APP,
                'client_uuid' => $clientUuid,
                'submitted_by' => $user->id,
                'device_id' => $device->id,
                'review_photo' => base64_encode($jpegFrames[0]),
            ]);

            $this->audit->log('biometrics.face.self_submitted', $employee, 'Registro facial enviado desde la app; pendiente de revisión.', [
                'enrollment_id' => $enrollment->id,
                'device_id' => $device->id,
                'consent_document_id' => $document->id,
                'consent_document_sha256' => $document->sha256,
                'liveness_score' => $outcome->quality['liveness_score'] ?? null,
            ], $employee->organization_id);

            return $enrollment;
        });
    }

    /**
     * Motivo por el que `$actor` no puede revisar el registro, o null si puede.
     */
    public function reviewBlocker(User $actor, FaceEnrollment $enrollment): ?string
    {
        if ($actor->is_super_admin || $actor->hasRole(PermissionCatalog::ROLE_PLATFORM_ADMIN)) {
            return 'La administración de plataforma no autoriza registros biométricos.';
        }
        $employee = $enrollment->employee;
        if (($employee !== null && $employee->user_id === $actor->id) || $enrollment->submitted_by === $actor->id) {
            return 'Nadie puede revisar su propio rostro.';
        }
        if (! $enrollment->isPending()) {
            return 'El registro ya fue revisado.';
        }

        return null;
    }

    public function approve(User $actor, FaceEnrollment $enrollment): FaceEnrollment
    {
        $enrollment = DB::transaction(function () use ($actor, $enrollment) {
            /** @var FaceEnrollment $locked */
            $locked = FaceEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            $this->ensureReviewable($actor, $locked);

            FaceEnrollment::query()
                ->where('employee_id', $locked->employee_id)
                ->where('status', FaceEnrollment::STATUS_ACTIVE)
                ->lockForUpdate()
                ->get()
                ->each(fn (FaceEnrollment $old) => $this->enrollments->revoke($actor, $old, 'Sustituido por un registro desde la app aprobado.'));

            $locked->forceFill([
                'status' => FaceEnrollment::STATUS_ACTIVE,
                'identity_verified_by' => $actor->id,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ])->save();
            $this->purgePhoto($locked);

            $this->audit->log('biometrics.face.self_approved', $locked->employee, 'Registro facial desde la app aprobado.', [
                'enrollment_id' => $locked->id,
            ], $locked->organization_id);

            return $locked;
        });

        $this->notify($enrollment, 'approved');

        return $enrollment;
    }

    public function reject(User $actor, FaceEnrollment $enrollment, string $reason): FaceEnrollment
    {
        $enrollment = DB::transaction(function () use ($actor, $enrollment, $reason) {
            /** @var FaceEnrollment $locked */
            $locked = FaceEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            $this->ensureReviewable($actor, $locked);

            $locked->forceFill([
                'status' => FaceEnrollment::STATUS_REJECTED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'rejection_reason' => Str::limit($reason, 250, ''),
            ])->save();
            $this->purgePhoto($locked);

            $this->audit->log('biometrics.face.self_rejected', $locked->employee, 'Registro facial desde la app rechazado.', [
                'enrollment_id' => $locked->id,
                'reason' => $reason,
            ], $locked->organization_id);

            return $locked;
        });

        $this->notify($enrollment, 'rejected');

        return $enrollment;
    }

    /**
     * Bytes JPEG de la foto de revisión (sólo mientras está pendiente).
     */
    public function reviewPhoto(FaceEnrollment $enrollment): ?string
    {
        if (! $enrollment->isPending() || ! is_string($enrollment->review_photo)) {
            return null;
        }
        $bytes = base64_decode($enrollment->review_photo, true);

        return $bytes === false ? null : $bytes;
    }

    private function ensureReviewable(User $actor, FaceEnrollment $enrollment): void
    {
        $blocker = $this->reviewBlocker($actor, $enrollment);
        if ($blocker !== null) {
            throw new FaceReviewException($blocker);
        }
    }

    /**
     * La foto sólo sirve para la revisión: al decidir se vacía (minimización,
     * LFPDPPP). La fila, la plantilla cifrada y la bitácora se conservan.
     */
    private function purgePhoto(FaceEnrollment $enrollment): void
    {
        if ($enrollment->review_photo === null) {
            return;
        }
        $enrollment->forceFill(['review_photo' => null, 'review_photo_purged_at' => now()])->save();
    }

    /**
     * @param  list<string>  $statuses
     */
    private function latest(Employee $employee, array $statuses): ?FaceEnrollment
    {
        return FaceEnrollment::query()
            ->where('employee_id', $employee->id)
            ->where('source', FaceEnrollment::SOURCE_APP)
            ->whereIn('status', $statuses)
            ->latest('id')
            ->first();
    }

    private function acknowledgeConsent(User $user, Employee $employee, Device $device, PolicyDocument $document, ?string $ip, ?string $userAgent): void
    {
        $already = DocumentAcknowledgement::query()
            ->where('policy_document_id', $document->id)
            ->where('employee_id', $employee->id)
            ->exists();
        if ($already) {
            return;
        }

        $at = CarbonImmutable::now('UTC');
        try {
            $ack = DB::transaction(fn () => DocumentAcknowledgement::query()->create([
                'organization_id' => $document->organization_id,
                'policy_document_id' => $document->id,
                'employee_id' => $employee->id,
                'user_id' => $user->id,
                'device_id' => $device->id,
                'document_sha256' => $document->sha256,
                'ip_address' => $ip,
                'user_agent' => Str::limit((string) $userAgent, 250, ''),
                'hash' => hash('sha256', implode('|', [$document->sha256, $employee->id, $user->id, $at->format('Y-m-d\TH:i:s.u\Z')])),
                'acknowledged_at' => $at,
            ]));
            $this->audit->log('document.acknowledged', $ack, "Acuse de «{$document->title}» v{$document->version}");
        } catch (UniqueConstraintViolationException) {
            // Envío concurrente: el acuse ya existe.
        }
    }

    private function notify(FaceEnrollment $enrollment, string $result): void
    {
        $enrollment->loadMissing('employee.user');
        $user = $enrollment->employee?->user;
        if ($user === null) {
            return;
        }

        $user->notify((new FaceEnrollmentReviewed($enrollment->id, $result, $enrollment->rejection_reason))
            ->forOrganization((int) $enrollment->organization_id));
    }
}
