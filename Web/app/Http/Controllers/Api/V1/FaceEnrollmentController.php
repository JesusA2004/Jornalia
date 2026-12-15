<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Biometrics\EnrollmentOutcome;
use App\Domain\Biometrics\FaceSelfEnrollmentService;
use App\Http\Controllers\Api\V1\Support\ApiContext;
use App\Http\Requests\Api\V1\FaceEnrollmentRequest;
use App\Http\Resources\V1\FaceEnrollmentStatusResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Registro de rostro desde la app con revisión remota de RH (contrato:
 * "Registro de rostro desde la app" en packages/contracts/src/api.ts).
 */
final class FaceEnrollmentController extends ApiController
{
    public function __construct(
        private readonly ApiContext $context,
        private readonly FaceSelfEnrollmentService $service,
    ) {}

    /**
     * GET /face-enrollment → FaceEnrollmentStatus.
     */
    public function show(Request $request): JsonResponse
    {
        $employee = $this->context->employee($this->user($request));

        return $this->data(FaceEnrollmentStatusResource::present($this->service, $employee));
    }

    /**
     * POST /face-enrollment (multipart) → 201 FaceEnrollmentStatus (`pending_review`).
     * Sólo desde un dispositivo aprobado del propio colaborador.
     */
    public function store(FaceEnrollmentRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $employee = $this->context->employee($user);
        $device = $this->context->approvedCurrentDevice($request);

        $result = $this->service->submit(
            $user,
            $employee,
            $device,
            $request->jpegFrames(),
            (string) $request->input('client_uuid'),
            (int) $request->input('consent_document_id'),
            $request->ip(),
            $request->userAgent(),
        );

        if ($result instanceof EnrollmentOutcome) {
            return response()->json([
                'message' => self::message($result),
                'code' => 'face_enrollment_failed',
                'result' => $result->result,
                'reasons' => $result->reasons,
            ], 422);
        }

        return $this->data(FaceEnrollmentStatusResource::present($this->service, $employee), 201);
    }

    private static function message(EnrollmentOutcome $outcome): string
    {
        return match ($outcome->result) {
            'liveness_failed' => 'No pudimos confirmar que eres tú en vivo. Sin fotos ni pantallas.',
            'inconsistent' => 'Las fotos no parecen de la misma persona. Repite sin moverte.',
            default => $outcome->message(),
        };
    }
}
