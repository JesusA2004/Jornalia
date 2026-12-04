<?php

namespace App\Http\Resources\Integrations;

use App\Http\Resources\V1\ApiFormat;
use App\Models\Punch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Marcaje original (sólo lectura). Sin IP, agente, dispositivo ni coordenadas:
 * la ubicación no se comparte con otros sistemas.
 *
 * @mixin Punch
 */
final class PunchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Punch $p */
        $p = $this->resource;

        return [
            'uuid' => $p->uuid,
            'employee_number' => $p->getRelationValue('employee')?->employee_number,
            'type' => $p->type->value,
            'status' => $p->status->value,
            'source' => $p->source->value,
            'server_time' => ApiFormat::dateTime($p->server_time),
            'device_time' => ApiFormat::dateTime($p->device_time),
            'local_date' => ApiFormat::date($p->local_date),
            'timezone' => $p->timezone,
            'captured_offline' => (bool) $p->captured_offline,
            'has_location' => $p->latitude !== null && $p->longitude !== null,
            'anomalies' => array_values(array_map('strval', (array) $p->anomalies)),
            'sequence' => (int) $p->sequence,
            'hash' => $p->hash,
        ];
    }
}
