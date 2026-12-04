<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Resources\V1\ApiFormat;
use App\Models\Area;
use App\Models\Branch;
use App\Models\Department;
use App\Models\EmployeeGroup;
use App\Models\Position;
use App\Models\Schedule;
use App\Models\ScheduleSegment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /catalogos/{catalogo} (`catalogs:read`): sucursales, departamentos, áreas,
 * grupos, puestos y horarios de la organización (incluye inactivos con `active=false`).
 */
final class CatalogController extends IntegrationApiController
{
    public const CATALOGS = ['sucursales', 'departamentos', 'areas', 'grupos', 'puestos', 'horarios'];

    public function __invoke(Request $request, string $catalog): JsonResponse
    {
        $rows = match ($catalog) {
            'sucursales' => Branch::query()->orderBy('name')->get()->map(fn (Branch $b) => $this->base($b)),
            'departamentos' => Department::query()->with('parent:id,code')->orderBy('name')->get()
                ->map(fn (Department $d) => $this->base($d) + ['parent_code' => $d->parent?->code]),
            'areas' => Area::query()->with('department:id,code')->orderBy('name')->get()
                ->map(fn (Area $a) => $this->base($a) + ['department_code' => $a->department?->code]),
            'grupos' => EmployeeGroup::query()->orderBy('name')->get()->map(fn (EmployeeGroup $g) => $this->base($g)),
            'puestos' => Position::query()->with('department:id,code')->orderBy('name')->get()
                ->map(fn (Position $p) => $this->base($p) + ['department_code' => $p->department?->code]),
            default => Schedule::query()->with('segments')->orderBy('name')->get()->map(fn (Schedule $s) => $this->base($s) + [
                'tolerance_minutes' => (int) $s->tolerance_minutes,
                'segments' => $s->segments->sortBy(['day_index', 'ordinal'])->values()->map(fn (ScheduleSegment $seg) => [
                    'day_index' => (int) $seg->day_index,
                    'starts_at' => substr((string) $seg->starts_at, 0, 5),
                    'ends_at' => substr((string) $seg->ends_at, 0, 5),
                    'break_minutes' => (int) $seg->break_minutes,
                ])->all(),
            ]),
        };

        return response()->json(['data' => $rows->values()->all()]);
    }

    /**
     * @return array{code:?string, name:string, active:bool, updated_at:?string}
     */
    private function base(Model $model): array
    {
        return [
            'code' => $model->getAttribute('code'),
            'name' => (string) $model->getAttribute('name'),
            'active' => (bool) ($model->getAttribute('active') ?? true),
            'updated_at' => ApiFormat::dateTime($model->getAttribute('updated_at')),
        ];
    }
}
