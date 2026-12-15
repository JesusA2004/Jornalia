<?php

namespace App\Domain\Organization;

use App\Models\Branch;
use App\Models\LegalEntity;
use App\Models\Organization;
use App\Models\WorkCenter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cada sucursal es su propio centro de trabajo (zona horaria y festivos):
 * se crea solo, con el mismo nombre, clave y domicilio, sin pedir nada más.
 */
final class BranchWorkCenters
{
    public function ensure(Branch $branch, int $organizationId): ?WorkCenter
    {
        if ($branch->work_center_id !== null) {
            return null;
        }

        $legalEntityId = LegalEntity::query()->where('rfc', OfficialCompanyData::RFC)->value('id')
            ?? (LegalEntity::query()->count() === 1 ? LegalEntity::query()->value('id') : null);

        return DB::transaction(function () use ($branch, $legalEntityId, $organizationId) {
            $center = WorkCenter::query()->create([
                'name' => $branch->name,
                'code' => self::uniqueCode('work_centers', (string) $branch->code, $organizationId),
                'address' => $branch->address,
                'legal_entity_id' => $legalEntityId,
                'timezone' => Organization::query()->whereKey($organizationId)->value('timezone') ?? 'America/Mexico_City',
                'active' => true,
            ]);
            $branch->forceFill(['work_center_id' => $center->id])->save();

            return $center;
        });
    }

    /**
     * Clave legible a partir del nombre («Sucursal Centro» → «SUCURSAL-CENTRO»),
     * única en la organización (incluye registros dados de baja).
     */
    public static function uniqueCode(string $table, string $name, int $organizationId): string
    {
        $base = Str::of(Str::ascii($name))->upper()->replaceMatches('/[^A-Z0-9]+/', '-')->trim('-')->substr(0, 32)->toString();
        $base = $base === '' ? 'CLAVE' : $base;
        $exists = fn (string $code) => DB::table($table)->where('organization_id', $organizationId)->where('code', $code)->exists();

        $code = $base;
        for ($n = 2; $exists($code); $n++) {
            $code = $base.'-'.$n;
        }

        return $code;
    }
}
