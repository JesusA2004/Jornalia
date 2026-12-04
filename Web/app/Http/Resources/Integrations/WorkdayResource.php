<?php

namespace App\Http\Resources\Integrations;

use App\Http\Resources\V1\ApiFormat;
use App\Models\WorkdaySummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Jornada calculada de un día (proyección `workday_summaries`). Duraciones en minutos enteros.
 *
 * @mixin WorkdaySummary
 */
final class WorkdayResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var WorkdaySummary $w */
        $w = $this->resource;

        return [
            'employee_number' => $w->getRelationValue('employee')?->employee_number,
            'date' => ApiFormat::date($w->date),
            'status' => $w->status->value,
            'result' => $w->resultLabel(),
            'justification' => $w->getAttribute('justification'),
            'branch' => EmployeeResource::item($w->getRelationValue('branch')),
            'schedule' => EmployeeResource::item($w->getRelationValue('schedule')),
            'scheduled_start' => ApiFormat::dateTime($w->scheduled_start),
            'scheduled_end' => ApiFormat::dateTime($w->scheduled_end),
            'first_in' => ApiFormat::dateTime($w->first_in),
            'last_out' => ApiFormat::dateTime($w->last_out),
            'scheduled_minutes' => (int) $w->scheduled_minutes,
            'worked_minutes' => (int) $w->worked_minutes,
            'break_minutes' => (int) $w->break_minutes,
            'late_minutes' => (int) $w->late_minutes,
            'early_leave_minutes' => (int) $w->early_leave_minutes,
            'excess_minutes' => (int) $w->excess_minutes,
            'night_minutes' => (int) $w->night_minutes,
            'has_rectifications' => (bool) $w->has_rectifications,
            'anomalies' => array_values(array_map('strval', (array) $w->anomalies)),
            'computed_at' => ApiFormat::dateTime($w->computed_at),
        ];
    }
}
