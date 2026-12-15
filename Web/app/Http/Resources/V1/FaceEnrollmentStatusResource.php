<?php

namespace App\Http\Resources\V1;

use App\Domain\Biometrics\FaceSelfEnrollmentService;
use App\Models\Employee;

/**
 * Contrato `FaceEnrollmentStatus`.
 */
final class FaceEnrollmentStatusResource
{
    /**
     * @return array<string, mixed>
     */
    public static function present(FaceSelfEnrollmentService $service, Employee $employee): array
    {
        ['state' => $state, 'enrollment' => $enrollment] = $service->state($employee);
        $document = $service->consentDocument();

        return [
            'available' => $service->available(),
            'state' => $state,
            'submitted_at' => $state === FaceSelfEnrollmentService::STATE_NONE ? null : ApiFormat::dateTime($enrollment?->created_at),
            'reviewed_at' => ApiFormat::dateTime($enrollment?->reviewed_at),
            'rejection_reason' => $state === FaceSelfEnrollmentService::STATE_REJECTED ? $enrollment?->rejection_reason : null,
            'consent_document' => $document ? [
                'id' => $document->id,
                'code' => $document->code,
                'title' => $document->title,
                'version' => $document->version,
                'body_markdown' => (string) $document->body_markdown,
                'sha256' => $document->sha256,
            ] : null,
            'min_frames' => (int) config('biometrics.enrollment.min_frames', 3),
            'max_frames' => (int) config('biometrics.enrollment.max_frames', 10),
        ];
    }
}
