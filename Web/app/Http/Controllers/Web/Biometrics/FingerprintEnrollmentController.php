<?php

namespace App\Http\Controllers\Web\Biometrics;

use App\Domain\Biometrics\Fingerprint\FingerprintEnrollmentService;
use App\Http\Controllers\Web\Admin\AdminController;
use App\Models\Employee;
use App\Models\FingerprintEnrollment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Huella del colaborador en la web: consulta, revocación y cancelación ARCO
 * (`employees.update`, igual que el rostro). El registro sólo se hace en el kiosco
 * activado de la sucursal. Sin borrado físico.
 */
class FingerprintEnrollmentController extends AdminController
{
    public function __construct(private readonly FingerprintEnrollmentService $enrollments) {}

    public function show(Employee $employee): Response
    {
        $this->authorize('update', $employee);
        $assignment = $employee->assignmentOn(now()->toDateString());
        $document = $this->enrollments->consentDocument($this->organizationId());

        $history = FingerprintEnrollment::query()
            ->where('employee_id', $employee->id)
            ->with(['authorizedBy:id,name', 'revokedBy:id,name', 'consentDocument:id,title,version'])
            ->latest('id')
            ->get()
            ->map(fn (FingerprintEnrollment $e) => [
                'id' => $e->id,
                'finger' => $e->finger,
                'finger_label' => $e->fingerLabel(),
                'status' => $e->status,
                'active' => $e->isActive(),
                'capture_count' => $e->capture_count,
                'minutiae' => $e->quality['minutiae'] ?? [],
                'consent_at' => $e->consent_at->toIso8601String(),
                'consent_document' => $e->consentDocument ? "{$e->consentDocument->title} v{$e->consentDocument->version}" : null,
                'authorized_by' => $e->authorizedBy?->name,
                'revoked_at' => $e->revoked_at?->toIso8601String(),
                'revoked_by' => $e->revokedBy?->name,
                'revocation_reason' => $e->revocation_reason,
                'template_erased_at' => $e->template_erased_at?->toIso8601String(),
            ])
            ->values();

        return Inertia::render('huella/Colaborador', [
            'employee' => [
                'id' => $employee->id,
                'full_name' => $employee->fullName(),
                'employee_number' => $employee->employee_number,
                'branch' => $assignment?->branch?->name,
            ],
            'consentDocument' => $document ? ['title' => $document->title, 'version' => $document->version] : null,
            'enrollments' => $history,
        ]);
    }

    public function revoke(Request $request, Employee $employee, FingerprintEnrollment $enrollment): RedirectResponse
    {
        $this->authorizeEnrollment($employee, $enrollment);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:250']], [], ['reason' => 'motivo']);
        if ($enrollment->status !== FingerprintEnrollment::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['reason' => 'El registro ya está revocado.']);
        }
        $this->enrollments->revoke($this->actor($request), $enrollment, $data['reason']);
        $this->toast('Huella revocada. El kiosco la quitará al conectarse.');

        return back();
    }

    public function erase(Request $request, Employee $employee, FingerprintEnrollment $enrollment): RedirectResponse
    {
        $this->authorizeEnrollment($employee, $enrollment);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:250'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Confirma la cancelación.'], ['reason' => 'folio o motivo de la solicitud']);
        if ($enrollment->template_erased_at !== null) {
            throw ValidationException::withMessages(['reason' => 'La plantilla ya fue cancelada.']);
        }
        $this->enrollments->erase($this->actor($request), $enrollment, $data['reason']);
        $this->toast('Plantilla de huella cancelada.');

        return back();
    }

    /**
     * Diagnóstico del lector en la PC de la sucursal (`devices.kiosk`). Todo ocurre en el
     * navegador: la imagen de la huella nunca sale del equipo ni se guarda.
     */
    public function diagnostics(): Response
    {
        return Inertia::render('huella/Diagnostico');
    }

    private function authorizeEnrollment(Employee $employee, FingerprintEnrollment $enrollment): void
    {
        $this->authorize('update', $employee);
        $this->ensureOwned($enrollment);
        abort_unless($enrollment->employee_id === $employee->id, 404);
    }
}
