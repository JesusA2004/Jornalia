<?php

namespace App\Domain\Security;

use App\Domain\Attendance\AttendanceException;
use App\Domain\Attendance\PunchInput;
use App\Domain\Attendance\PunchRecorder;
use App\Domain\Audit\AuditLogger;
use App\Domain\Compliance\StaffNotifier;
use App\Domain\Signatures\SignaturePinService;
use App\Enums\AuthMethod;
use App\Enums\EmployeeStatus;
use App\Enums\PunchSource;
use App\Enums\PunchType;
use App\Models\Employee;
use App\Models\Kiosk;
use App\Models\KioskRollCall;
use App\Models\Organization;
use App\Models\PolicyDocument;
use App\Models\Punch;
use App\Models\User;
use App\Notifications\KioskRollCallRecorded;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Lista del gerente en el kiosco (`kiosk.roll_call`): el gerente o encargado de la
 * sucursal registra la asistencia de un colaborador PRESENTE que no puede
 * identificarse (sin cámara, sin NIP).
 *
 *  - El gerente se identifica en el kiosco con su número de empleado + NIP de firma
 *    (bloqueo tras 5 intentos) y debe tener `kiosk.roll_call` y la sucursal del kiosco
 *    en su alcance. Super admin y «Administrador de plataforma» nunca (operativo).
 *  - Antes de CADA registro acepta el aviso de responsabilidad vigente (documento
 *    `AVISO_LISTA_KIOSCO` publicado por RH o, si no existe, el texto base).
 *  - Separación de funciones: nadie se registra a sí mismo ni a su superior.
 *  - El marcaje se escribe con PunchRecorder (secuencia, límite diario, documentos,
 *    integridad) con `auth_method = manager_roll_call` y `recorded_by` = gerente; la
 *    constancia `kiosk_roll_calls` es append-only. Se avisa al colaborador y a RH.
 */
final class KioskRollCallService
{
    public const PERMISSION = 'kiosk.roll_call';

    public const NOTICE_CODE = 'AVISO_LISTA_KIOSCO';

    /** Permisos de RH que reciben el aviso de cada registro por lista. */
    public const HR_PERMISSIONS = ['rectifications.validate'];

    public const DEFAULT_NOTICE = 'Registrar la asistencia de alguien que no está presente puede constituir falsedad y tener consecuencias laborales y legales. Confirmo que la persona está presente.';

    /** Niveles de jefe inmediato que se revisan hacia arriba. */
    private const SUPERIOR_DEPTH = 6;

    public function __construct(
        private readonly KioskService $kiosks,
        private readonly SignaturePinService $pins,
        private readonly PunchRecorder $recorder,
        private readonly AuditLogger $audit,
        private readonly StaffNotifier $notifier,
    ) {}

    /**
     * Aviso de responsabilidad vigente.
     *
     * @return array{text: string, sha256: string, version: string|null, document_id: int|null}
     */
    public function notice(int $organizationId): array
    {
        $doc = PolicyDocument::query()->withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('code', self::NOTICE_CODE)
            ->whereNotNull('published_at')->where('published_at', '<=', now())
            ->whereNull('deleted_at')
            ->orderByDesc('published_at')->orderByDesc('id')
            ->first();

        $text = $doc !== null ? trim((string) $doc->body_markdown) : self::DEFAULT_NOTICE;

        return ['text' => $text, 'sha256' => hash('sha256', $text), 'version' => $doc?->version, 'document_id' => $doc?->id];
    }

    /**
     * Identifica al gerente en el kiosco y valida que pueda tomar lista en esa sucursal.
     *
     * @return array{user: User, employee: Employee|null}
     */
    public function manager(Kiosk $kiosk, string $employeeNumber, string $pin): array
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
            $this->audit->log('kiosk.roll_call_pin_failed', $kiosk, "NIP incorrecto del gerente en kiosco: {$kiosk->name}", ['employee_id' => $employee?->id], $kiosk->organization_id);
            throw $invalid();
        }

        if (! $user->isActive() || ! $user->belongsToOrganization((int) $kiosk->organization_id)
            || $user->is_super_admin
            || $user->hasRole(PermissionCatalog::ROLE_PLATFORM_ADMIN)
            || ! $user->can(self::PERMISSION)) {
            throw new AttendanceException('roll_call_forbidden', 'No tienes permiso para tomar lista en el kiosco.', 403);
        }
        if (! $this->branchInScope($user, (int) $kiosk->organization_id, (int) $kiosk->branch_id)) {
            throw new AttendanceException('roll_call_forbidden', 'Esta sucursal no está a tu cargo.', 403);
        }

        return ['user' => $user, 'employee' => $employee];
    }

    /**
     * Colaboradores asignados hoy a la sucursal del kiosco que el gerente puede registrar.
     *
     * @return list<array{id: int, employee_number: string, name: string, next_type: string, next_label: string, allowed: list<string>}>
     */
    public function roster(Kiosk $kiosk, ?Employee $manager): array
    {
        $today = CarbonImmutable::now($this->kiosks->timezone($kiosk))->toDateString();
        $excluded = $manager !== null ? [$manager->id, ...$this->superiors($manager, $today)] : [];

        $employees = Employee::query()->withoutGlobalScopes()
            ->where('organization_id', $kiosk->organization_id)
            ->where('status', '!=', EmployeeStatus::Inactive->value)
            ->whereNotIn('id', $excluded ?: [0])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('employment_assignments as ea')
                ->join('employments as em', 'em.id', '=', 'ea.employment_id')
                ->whereColumn('em.employee_id', 'employees.id')
                ->where('ea.branch_id', $kiosk->branch_id)
                ->whereDate('ea.effective_from', '<=', $today)
                ->where(fn ($w) => $w->whereNull('ea.effective_to')->orWhereDate('ea.effective_to', '>=', $today)))
            ->orderBy('first_name')->orderBy('last_name')
            ->limit(500)
            ->get();

        $out = [];
        foreach ($employees as $employee) {
            $next = $this->kiosks->nextPunch($employee);
            $out[] = [
                'id' => (int) $employee->id,
                'employee_number' => (string) $employee->employee_number,
                'name' => $employee->fullName(),
                'next_type' => $next['expected']->value,
                'next_label' => $next['expected']->label(),
                'allowed' => array_map(fn (PunchType $t) => $t->value, $next['allowed']),
            ];
        }

        return $out;
    }

    /**
     * Registra el marcaje de un colaborador presente por lista del gerente.
     *
     * @param  array{employee_id:int, type:string, client_uuid:string, device_time:string, timezone?:string|null, notice_accepted:bool, notice_sha256:string}  $data
     * @return array{punch: Punch, duplicate: bool, employee: Employee, roll_call: KioskRollCall|null}
     */
    public function record(Kiosk $kiosk, User $managerUser, ?Employee $manager, array $data, ?string $ip, ?string $userAgent): array
    {
        $notice = $this->notice((int) $kiosk->organization_id);
        if (! ($data['notice_accepted'] ?? false)) {
            throw new AttendanceException('roll_call_notice_required', 'Debes aceptar el aviso de responsabilidad.', 422);
        }
        if (! hash_equals($notice['sha256'], (string) $data['notice_sha256'])) {
            throw new AttendanceException('roll_call_notice_outdated', 'El aviso cambió. Léelo y acéptalo de nuevo.', 409);
        }

        /** @var Employee|null $employee */
        $employee = Employee::query()->withoutGlobalScopes()
            ->where('organization_id', $kiosk->organization_id)
            ->whereKey((int) $data['employee_id'])
            ->first();
        if ($employee === null) {
            throw new AttendanceException('roll_call_employee_invalid', 'Colaborador no encontrado.', 404);
        }

        $today = CarbonImmutable::now($this->kiosks->timezone($kiosk))->toDateString();
        if ($manager !== null && $employee->id === $manager->id) {
            throw new AttendanceException('roll_call_self', 'No puedes registrar tu propia asistencia por lista.', 403);
        }
        if ($employee->user_id !== null && (int) $employee->user_id === (int) $managerUser->id) {
            throw new AttendanceException('roll_call_self', 'No puedes registrar tu propia asistencia por lista.', 403);
        }
        if ($manager !== null && in_array($employee->id, $this->superiors($manager, $today), true)) {
            throw new AttendanceException('roll_call_superior', 'No puedes registrar la asistencia de tu superior.', 403);
        }
        if ($employee->status === EmployeeStatus::Inactive || $employee->employmentOn($today) === null) {
            throw new AttendanceException('kiosk_employee_inactive', 'El registro del colaborador no está activo.', 403);
        }
        $assigned = DB::table('employment_assignments as ea')
            ->join('employments as em', 'em.id', '=', 'ea.employment_id')
            ->where('em.employee_id', $employee->id)
            ->where('ea.branch_id', $kiosk->branch_id)
            ->whereDate('ea.effective_from', '<=', $today)
            ->where(fn ($w) => $w->whereNull('ea.effective_to')->orWhereDate('ea.effective_to', '>=', $today))
            ->exists();
        if (! $assigned) {
            throw new AttendanceException('kiosk_wrong_branch', 'El colaborador no está asignado a esta sucursal.', 403);
        }

        $raw = (string) $data['device_time'];
        $input = new PunchInput(
            clientUuid: (string) $data['client_uuid'],
            type: PunchType::from((string) $data['type']),
            source: PunchSource::Kiosk,
            authMethod: AuthMethod::ManagerRollCall,
            deviceTime: CarbonImmutable::parse($raw)->utc(),
            deviceTimeRaw: $raw,
            timezone: (string) ($data['timezone'] ?? ''),
            deviceUuid: $kiosk->device_uuid,
            nonce: null,
            signature: null,
            capturedOffline: false,
            latitude: null,
            longitude: null,
            accuracyMeters: null,
            locationCapturedAt: null,
            locationMocked: null,
            faceVerificationId: null,
            ipAddress: $ip,
            userAgent: $userAgent,
            kioskId: $kiosk->id,
        );

        // `recorded_by` = gerente (queda en el sello de integridad del marcaje).
        $result = $this->recorder->record($managerUser, $employee, $input, null);
        $this->kiosks->touch($kiosk);
        if ($result['duplicate']) {
            return $result + ['employee' => $employee, 'roll_call' => KioskRollCall::query()->withoutGlobalScopes()->where('punch_id', $result['punch']->id)->first()];
        }

        $punch = $result['punch'];
        $at = CarbonImmutable::now('UTC');
        $rollCall = KioskRollCall::query()->create([
            'uuid' => (string) Str::uuid7(),
            'organization_id' => $kiosk->organization_id,
            'kiosk_id' => $kiosk->id,
            'punch_id' => $punch->id,
            'employee_id' => $employee->id,
            'manager_user_id' => $managerUser->id,
            'manager_employee_id' => $manager?->id,
            'notice_document_id' => $notice['document_id'],
            'notice_text' => $notice['text'],
            'notice_sha256' => $notice['sha256'],
            'accepted_at' => $at,
            'ip_address' => $ip,
            'user_agent' => $userAgent !== null ? Str::limit($userAgent, 250, '') : null,
            'hash' => hash('sha256', implode('|', [$punch->hash, $employee->id, $managerUser->id, $notice['sha256'], $at->format('Y-m-d\TH:i:s.u\Z')])),
            'created_at' => $at,
        ]);

        $this->audit->log('kiosk.roll_call', $punch, "Asistencia por lista del gerente: {$employee->fullName()} ({$punch->type->label()})", [
            'kiosk_id' => $kiosk->id,
            'employee_id' => $employee->id,
            'manager_user_id' => $managerUser->id,
            'notice_sha256' => $notice['sha256'],
            'roll_call_uuid' => $rollCall->uuid,
        ], $kiosk->organization_id);

        $this->notify($kiosk, $punch, $employee, $managerUser);

        return $result + ['employee' => $employee, 'roll_call' => $rollCall];
    }

    /**
     * Ids de los jefes inmediatos hacia arriba del gerente (vigentes hoy).
     *
     * @return list<int>
     */
    private function superiors(Employee $manager, string $today): array
    {
        $ids = [];
        $current = $manager->id;
        for ($i = 0; $i < self::SUPERIOR_DEPTH; $i++) {
            $boss = DB::table('employment_assignments as ea')
                ->join('employments as em', 'em.id', '=', 'ea.employment_id')
                ->where('em.employee_id', $current)
                ->whereDate('ea.effective_from', '<=', $today)
                ->where(fn ($w) => $w->whereNull('ea.effective_to')->orWhereDate('ea.effective_to', '>=', $today))
                ->whereNotNull('ea.supervisor_employee_id')
                ->value('ea.supervisor_employee_id');
            if ($boss === null || in_array((int) $boss, $ids, true) || (int) $boss === $manager->id) {
                break;
            }
            $ids[] = (int) $boss;
            $current = (int) $boss;
        }

        return $ids;
    }

    private function branchInScope(User $user, int $organizationId, int $branchId): bool
    {
        $full = $user->organizations()
            ->where('organizations.id', $organizationId)
            ->wherePivot('status', 'active')
            ->wherePivot('access_all_branches', true)
            ->exists();

        return $full || $user->branches()->where('branches.id', $branchId)->exists();
    }

    private function notify(Kiosk $kiosk, Punch $punch, Employee $employee, User $manager): void
    {
        try {
            $tz = $this->kiosks->timezone($kiosk);
            $time = CarbonImmutable::instance($punch->server_time)->setTimezone($tz)->format('H:i');
            $label = mb_strtolower($punch->type->label());
            if ($employee->user_id !== null && ($target = User::query()->find($employee->user_id)) !== null) {
                $target->notify((new KioskRollCallRecorded($punch->uuid, $label, $employee->fullName(), $manager->name, $time, true))->forOrganization($kiosk->organization_id));
            }
            $organization = Organization::query()->find($kiosk->organization_id);
            if ($organization !== null) {
                $this->notifier->notify($organization, self::HR_PERMISSIONS, new KioskRollCallRecorded($punch->uuid, $label, $employee->fullName(), $manager->name, $time, false));
            }
        } catch (Throwable $e) {
            // El marcaje y la constancia ya quedaron: una falla del aviso no los pierde.
            report($e);
        }
    }
}
