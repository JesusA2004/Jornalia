<?php

namespace App\Http\Resources\Integrations;

use App\Models\IncidenceType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin IncidenceType
 */
final class IncidenceTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var IncidenceType $t */
        $t = $this->resource;

        return [
            'code' => $t->code,
            'name' => $t->name,
            'category' => $t->category,
            'requires_evidence' => (bool) $t->requires_evidence,
            'requires_folio' => (bool) $t->requires_folio,
            'requires_st7' => $t->code === 'INCAPACIDAD_RT',
            'needs_authorized_arrival' => $t->isTimePermission() && $t->needsArrival(),
            'needs_authorized_departure' => $t->isTimePermission() && $t->needsDeparture(),
            'max_days' => $t->max_days,
            'api_submittable' => (bool) $t->requires_approval && ! $t->isOmission(),
        ];
    }
}
