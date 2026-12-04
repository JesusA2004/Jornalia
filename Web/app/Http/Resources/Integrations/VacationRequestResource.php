<?php

namespace App\Http\Resources\Integrations;

use App\Http\Resources\V1\ApiFormat;
use App\Models\VacationRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin VacationRequest
 */
final class VacationRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var VacationRequest $v */
        $v = $this->resource;
        $status = $v->getAttribute('status');

        return [
            'id' => $v->id,
            'employee_number' => $v->getRelationValue('employee')?->employee_number,
            'service_year' => (int) $v->service_year,
            'starts_on' => ApiFormat::date($v->starts_on),
            'ends_on' => ApiFormat::date($v->ends_on),
            'days' => (int) $v->days,
            'status' => $status instanceof \BackedEnum ? $status->value : (string) $status,
            'reviewed_at' => ApiFormat::dateTime($v->reviewed_at),
            'created_at' => ApiFormat::dateTime($v->created_at),
            'updated_at' => ApiFormat::dateTime($v->updated_at),
        ];
    }
}
