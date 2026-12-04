<?php

namespace App\Http\Resources\Integrations;

use App\Http\Resources\V1\ApiFormat;
use App\Models\Holiday;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Holiday
 */
final class HolidayResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Holiday $h */
        $h = $this->resource;

        return [
            'id' => $h->id,
            'date' => ApiFormat::date($h->date),
            'name' => $h->name,
            'kind' => $h->kind,
            'is_mandatory_rest' => (bool) $h->is_mandatory_rest,
            'legal_basis' => $h->legal_basis,
            'pending_confirmation' => (bool) $h->pending_confirmation,
            'work_center_id' => $h->work_center_id,
            'updated_at' => ApiFormat::dateTime($h->updated_at),
        ];
    }
}
