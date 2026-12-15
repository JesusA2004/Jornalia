<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Contrato `FaceEnrollmentSubmitFields` (multipart/form-data):
 * - client_uuid: uuid del envío (idempotencia)
 * - consent_document_id: id del consentimiento biométrico mostrado
 * - consent: "1" (aceptación expresa)
 * - frames[]: 3–10 JPEG (≤ 1.5 MB c/u); el PRIMERO de frente (foto para RH)
 */
final class FaceEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $min = (int) config('biometrics.enrollment.min_frames', 3);
        $max = (int) config('biometrics.enrollment.max_frames', 10);
        $kb = (int) config('biometrics.verification.max_frame_kb', 1500);

        return [
            'client_uuid' => ['required', 'uuid'],
            'consent_document_id' => ['required', 'integer'],
            'consent' => ['accepted'],
            'frames' => ['required', 'array', "min:{$min}", "max:{$max}"],
            'frames.*' => ['required', 'file', 'mimetypes:image/jpeg', "max:{$kb}"],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['consent.accepted' => 'Debes aceptar el consentimiento.'];
    }

    /**
     * Bytes de cada cuadro, en memoria; el temporal de PHP se elimina al leerlo.
     *
     * @return list<string>
     */
    public function jpegFrames(): array
    {
        $out = [];
        foreach ((array) $this->file('frames', []) as $file) {
            if ($file instanceof UploadedFile) {
                $out[] = (string) $file->getContent();
                $path = $file->getRealPath();
                if (is_string($path) && is_file($path)) {
                    @unlink($path);
                }
            }
        }

        return $out;
    }
}
