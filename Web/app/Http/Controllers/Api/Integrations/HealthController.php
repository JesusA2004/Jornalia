<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ApiFormat;
use Illuminate\Http\JsonResponse;

/**
 * GET /health (sin token): disponibilidad de la API de integración.
 */
final class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => [
            'status' => 'ok',
            'api' => 'integraciones/v1',
            'server_time' => ApiFormat::dateTime(now()),
        ]]);
    }
}
