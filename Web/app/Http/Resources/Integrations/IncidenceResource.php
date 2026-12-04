<?php

namespace App\Http\Resources\Integrations;

use App\Http\Resources\V1\ApiFormat;
use App\Models\Incidence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Incidence
 */
final class IncidenceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Incidence $i */
        $i = $this->resource;
        $type = $i->getRelationValue('type');

        return [
            'id' => $i->id,
            'employee_number' => $i->getRelationValue('employee')?->employee_number,
            'type_code' => $type?->code,
            'type_name' => $type?->name,
            'starts_on' => ApiFormat::date($i->starts_on),
            'ends_on' => ApiFormat::date($i->ends_on),
            'minutes' => $i->minutes === null ? null : (int) $i->minutes,
            'authorized_arrival' => $i->authorized_arrival,
            'authorized_departure' => $i->authorized_departure,
            'folio' => $i->folio,
            'reason' => $i->reason,
            'status' => $i->status->value,
            'source' => $i->source,
            'has_evidence' => (bool) ($i->getAttribute('attachments_exists') ?? false),
            'review_comment' => $i->review_comment,
            'reviewed_at' => ApiFormat::dateTime($i->reviewed_at),
            'cancellation_reason' => $i->cancellation_reason,
            'cancelled_at' => ApiFormat::dateTime($i->cancelled_at),
            'created_at' => ApiFormat::dateTime($i->created_at),
            'updated_at' => ApiFormat::dateTime($i->updated_at),
        ];
    }
}
