<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Domain\Incidences\IncidenceCatalog;
use App\Domain\Incidences\IncidenceService;
use App\Enums\ApprovalStatus;
use App\Http\Resources\Integrations\IncidenceResource;
use App\Http\Resources\Integrations\IncidenceTypeResource;
use App\Models\Incidence;
use App\Models\IncidenceType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Incidencias: consulta (`incidences:read`) y alta (`incidences:write`).
 *
 * El alta entra como SOLICITUD PENDIENTE por el flujo normal (`IncidenceService`):
 * la API nunca aprueba, valida ni aplica. Se registra a nombre del usuario responsable
 * del sistema, que por lo mismo no puede autorizarla (nadie autoriza lo que capturó).
 * Las omisiones de checada no se reciben aquí: se resuelven en Rectificaciones con la
 * firma del colaborador.
 */
final class IncidenceController extends IntegrationApiController
{
    public function __construct(private readonly IncidenceService $incidences) {}

    /**
     * GET /tipos-incidencia
     */
    public function types(Request $request): JsonResponse
    {
        $types = IncidenceType::query()->where('active', true)->whereIn('code', IncidenceCatalog::codes())->orderBy('name')->get();

        return response()->json(['data' => array_values(IncidenceTypeResource::collection($types)->resolve($request))]);
    }

    /**
     * GET /incidencias?desde=&hasta=&status=&employee_number=&updated_since=
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', Rule::enum(ApprovalStatus::class)]]);
        $since = $this->updatedSince($request);
        $range = $request->filled('desde') || $request->filled('hasta') ? $this->range($request, 400) : null;
        $employeeId = $this->employeeFilter($request);

        $query = Incidence::query()
            ->with(['type', 'employee:id,employee_number'])
            ->withExists('attachments')
            ->when($employeeId, fn ($q, $id) => $q->where('employee_id', $id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($since, fn ($q) => $q->where('updated_at', '>=', $since))
            ->when($range, fn ($q) => $q->whereDate('starts_on', '<=', $range[1])->whereDate('ends_on', '>=', $range[0]))
            ->orderBy('id');
        $this->scope()->scopeByEmployee($query, $this->user($request));

        return $this->cursor($request, $query->cursorPaginate($this->perPage($request)), IncidenceResource::class);
    }

    /**
     * GET /incidencias/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $query = Incidence::query()->with(['type', 'employee:id,employee_number'])->withExists('attachments')->whereKey($id);
        $incidence = $this->scope()->scopeByEmployee($query, $this->user($request))->firstOrFail();

        return response()->json(['data' => IncidenceResource::make($incidence)->resolve($request)]);
    }

    /**
     * POST /incidencias (multipart si lleva evidencia) → 201 con la incidencia pendiente.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_number' => ['required', 'string', 'max:40'],
            'type_code' => ['required', 'string', 'max:40'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'folio' => ['nullable', 'string', 'max:40'],
            'authorized_arrival' => ['nullable', 'date_format:H:i'],
            'authorized_departure' => ['nullable', 'date_format:H:i'],
            'evidence' => ['nullable'],
            'evidence.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
            'st7' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ], [], ['type_code' => 'tipo de incidencia', 'evidence' => 'evidencia']);

        $employee = $this->employeeByNumber($request, $data['employee_number']);
        $type = IncidenceType::query()->where('active', true)->where('code', $data['type_code'])->whereIn('code', IncidenceCatalog::codes())->first()
            ?? throw ValidationException::withMessages(['type_code' => 'Tipo de incidencia no válido. Consulta GET /tipos-incidencia.']);
        if ($type->isOmission()) {
            throw ValidationException::withMessages(['type_code' => 'Las omisiones de checada se resuelven en Rectificaciones con la firma del colaborador.']);
        }
        if (! $type->requires_approval) {
            throw ValidationException::withMessages(['type_code' => 'Este tipo se aplica sin autorización; regístralo en Mr. Clock.']);
        }

        $evidence = $request->file('evidence');
        $files = array_values(array_filter(is_array($evidence) ? $evidence : [$evidence], fn ($f) => $f instanceof UploadedFile));
        $st7 = $request->file('st7');

        $incidence = $this->incidences->submit($this->user($request), $employee, [
            'incidence_type_id' => $type->id,
            'starts_on' => $data['starts_on'],
            'ends_on' => $data['ends_on'],
            'reason' => $data['reason'] ?? null,
            'folio' => $data['folio'] ?? null,
            'authorized_arrival' => $data['authorized_arrival'] ?? null,
            'authorized_departure' => $data['authorized_departure'] ?? null,
        ], $files, true, $st7 instanceof UploadedFile ? $st7 : null);

        $this->audit($request, 'integration.incidence_submitted', 'Incidencia registrada por API', [
            'incidence_id' => $incidence->id,
            'employee_number' => $employee->employee_number,
            'type_code' => $type->code,
            'status' => $incidence->status->value,
        ]);

        $incidence->load(['type', 'employee:id,employee_number'])->loadExists('attachments');

        return response()->json(['data' => IncidenceResource::make($incidence)->resolve($request)], 201);
    }
}
