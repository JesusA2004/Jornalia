<?php

namespace App\Http\Controllers\Web\Admin;

use App\Domain\Audit\AuditLogger;
use App\Domain\Security\AccessScope;
use App\Domain\Signatures\AgreementCertificate;
use App\Domain\Signatures\AttendanceChannel;
use App\Domain\Signatures\RegistrationDocuments;
use App\Enums\EmployeeStatus;
use App\Models\Attachment;
use App\Models\ElectronicSignature;
use App\Models\Employee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Convenio de registro electrónico firmado en papel, adjunto al expediente
 * (PDF RH pantalla 09, punto 4). Cuenta como convenio firmado. Sin borrado:
 * cada archivo queda en el expediente con su huella SHA-256.
 *
 * También: constancia PDF del convenio (individual o por lote) y canal de registro
 * («Usa kiosco» para quien no acepta registrar desde su teléfono).
 */
class EmployeeAgreementController extends AdminController
{
    /** Máximo de constancias por lote. */
    public const BATCH_LIMIT = 300;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AgreementCertificate $certificates,
        private readonly AttendanceChannel $channel,
        private readonly AccessScope $scope,
    ) {}

    /**
     * GET /colaboradores/{employee}/convenio/constancia → PDF del convenio (firmado o para firmar).
     */
    public function certificate(Request $request, Employee $employee): Response
    {
        $this->authorize('view', $employee);
        $result = $this->certificates->pdf([$employee]);
        abort_if($result === null, 404, 'RH aún no publica el convenio de registro.');

        $this->audit->log('employee.agreement_certificate', $employee, 'Constancia de convenio descargada: '.$employee->fullName(), ['engine' => $result['engine']]);

        return $this->pdfResponse($result['pdf'], 'convenio-'.$employee->employee_number.'.pdf');
    }

    /**
     * GET /colaboradores/convenios/constancias?branch_id=&signed=1 → PDF con una constancia por página.
     */
    public function batch(Request $request): Response
    {
        $user = $this->actor($request);
        abort_unless($user->can('employees.view'), 403);
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'signed' => ['nullable', 'boolean'],
            'ids' => ['nullable', 'array', 'max:'.self::BATCH_LIMIT],
            'ids.*' => ['integer'],
        ]);

        $query = Employee::query()->where('status', '!=', EmployeeStatus::Inactive->value);
        $this->scope->applyToEmployees($query, $user);
        if (! empty($data['ids'])) {
            $query->whereIn('employees.id', $data['ids']);
        }
        if (! empty($data['branch_id'])) {
            $branchId = (int) $data['branch_id'];
            $today = now()->toDateString();
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('employment_assignments as ea')
                ->join('employments as em', 'em.id', '=', 'ea.employment_id')
                ->whereColumn('em.employee_id', 'employees.id')
                ->where('ea.branch_id', $branchId)
                ->whereDate('ea.effective_from', '<=', $today)
                ->where(fn ($w) => $w->whereNull('ea.effective_to')->orWhereDate('ea.effective_to', '>=', $today)));
        }
        if ($request->boolean('signed')) {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('electronic_signatures as es')
                ->whereColumn('es.employee_id', 'employees.id')
                ->where('es.purpose', ElectronicSignature::PURPOSE_REGISTRATION_AGREEMENT));
        }

        $employees = $query->orderBy('last_name')->orderBy('first_name')->limit(self::BATCH_LIMIT)->get();
        $result = $this->certificates->pdf($employees);
        abort_if($result === null, 404, 'No hay convenios para descargar.');

        $this->audit->log('employee.agreement_certificates_batch', null, "Constancias de convenio por lote: {$result['count']}", ['branch_id' => $data['branch_id'] ?? null, 'engine' => $result['engine']]);

        return $this->pdfResponse($result['pdf'], 'convenios-'.now()->format('Ymd-His').'.pdf');
    }

    /**
     * POST /colaboradores/{employee}/canal {channel: kiosk|app, reason} → «Usa kiosco» o «Usa app».
     */
    public function channel(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorize('update', $employee);
        $data = $request->validate([
            'channel' => ['required', 'in:kiosk,app'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ], [], ['channel' => 'canal', 'reason' => 'motivo']);

        $this->channel->set($this->actor($request), $employee, $data['channel'] === 'kiosk' ? Employee::CHANNEL_KIOSK : null, $data['reason']);
        $this->toast($data['channel'] === 'kiosk' ? 'Ahora registra sólo en kiosco.' : 'Ahora puede registrar desde la app.');

        return back();
    }

    private function pdfResponse(string $pdf, string $name): Response
    {
        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function store(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorize('update', $employee);
        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ], [], ['file' => 'convenio firmado']);

        $file = $request->file('file');
        $path = (string) $file->store("expedientes/{$employee->organization_id}/convenios", 'local');

        $attachment = Attachment::query()->create([
            'organization_id' => $employee->organization_id,
            'attachable_type' => $employee->getMorphClass(),
            'attachable_id' => $employee->id,
            'category' => RegistrationDocuments::PAPER_AGREEMENT_CATEGORY,
            'disk' => 'local',
            'path' => $path,
            'original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
            'mime' => (string) $file->getMimeType(),
            'size' => (int) $file->getSize(),
            'sha256' => hash_file('sha256', Storage::disk('local')->path($path)),
            'uploaded_by' => $request->user()?->id,
        ]);

        $this->audit->log('employee.registration_agreement_attached', $employee, 'Convenio de registro firmado adjunto al expediente de '.$employee->fullName(), [
            'attachment_id' => $attachment->id, 'sha256' => $attachment->sha256,
        ]);
        $this->toast('Convenio adjunto al expediente.');

        return back();
    }

    public function download(Request $request, Employee $employee, int $attachment): StreamedResponse
    {
        $this->authorize('view', $employee);
        $file = Attachment::query()
            ->where('attachable_type', $employee->getMorphClass())
            ->where('attachable_id', $employee->id)
            ->where('category', RegistrationDocuments::PAPER_AGREEMENT_CATEGORY)
            ->whereKey($attachment)->firstOrFail();
        abort_unless(Storage::disk($file->disk)->exists($file->path), 404);

        return Storage::disk($file->disk)->download($file->path, $file->original_name);
    }
}
