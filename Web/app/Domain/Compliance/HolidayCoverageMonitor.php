<?php

namespace App\Domain\Compliance;

use App\Domain\Legal\HolidayGenerator;
use App\Enums\AlertSeverity;
use App\Models\ComplianceAlert;
use App\Models\Holiday;
use App\Models\Organization;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;

/**
 * Ficha 07: alerta en Cumplimiento si a partir del 1 de diciembre no están cargados
 * los días de descanso obligatorio (LFT art. 74) del año siguiente. La alerta se
 * cierra sola en cuanto el año queda completo. Nunca crea festivos: sólo avisa.
 */
final class HolidayCoverageMonitor
{
    public const RULE = 'holidays_next_year_missing';

    public function __construct(
        private readonly CurrentOrganization $current,
        private readonly HolidayGenerator $generator,
    ) {}

    /**
     * @return array{opened:bool, resolved:bool, missing:list<string>}
     */
    public function evaluate(Organization $organization, ?CarbonImmutable $now = null): array
    {
        return $this->current->runAs($organization, function () use ($organization, $now) {
            $today = ($now ?? CarbonImmutable::now())->setTimezone($organization->timezone ?: 'America/Mexico_City');
            $year = $today->year + 1;
            $missing = $today->month === 12 ? $this->missing($organization, $year) : [];
            $alertDate = CarbonImmutable::create($today->year, 12, 1)->toDateString();

            $open = ComplianceAlert::query()->whereNull('employee_id')->where('rule_code', self::RULE)
                ->whereDate('date', $alertDate)->first();

            if ($missing !== []) {
                if ($open === null) {
                    ComplianceAlert::query()->create([
                        'organization_id' => $organization->id,
                        'employee_id' => null,
                        'date' => $alertDate,
                        'rule_code' => self::RULE,
                        'severity' => AlertSeverity::Warning,
                        'message' => "Faltan días festivos de {$year} por cargar en Configuración › Días festivos.",
                        'legal_basis' => 'LFT art. 74',
                        'data' => ['year' => $year, 'missing' => $missing],
                        'status' => 'open',
                    ]);

                    return ['opened' => true, 'resolved' => false, 'missing' => $missing];
                }
                if ($open->status === 'resolved' && $open->resolved_by === null) {
                    $open->update(['status' => 'open', 'resolved_at' => null, 'resolution_note' => null, 'data' => ['year' => $year, 'missing' => $missing]]);

                    return ['opened' => true, 'resolved' => false, 'missing' => $missing];
                }

                return ['opened' => false, 'resolved' => false, 'missing' => $missing];
            }

            if ($open !== null && $open->status === 'open') {
                $open->update(['status' => 'resolved', 'resolved_at' => now(), 'resolution_note' => "Días festivos de {$year} cargados."]);

                return ['opened' => false, 'resolved' => true, 'missing' => []];
            }

            return ['opened' => false, 'resolved' => false, 'missing' => []];
        });
    }

    /**
     * Códigos del art. 74 que el año debe tener y no están vigentes para la organización.
     *
     * @return list<string>
     */
    public function missing(Organization $organization, int $year): array
    {
        $loaded = Holiday::query()->effectiveFor($organization->id)->whereYear('date', $year)
            ->get(['code', 'replaces_holiday_id'])
            ->map(fn (Holiday $h) => $h->replaces_holiday_id !== null ? (string) Holiday::query()->whereKey($h->replaces_holiday_id)->value('code') : (string) $h->code)
            ->all();

        $missing = [];
        foreach ($this->generator->officialRules() as $rule) {
            if ($this->generator->resolve($rule, $year) !== null && ! in_array($rule['code'], $loaded, true)) {
                $missing[] = (string) $rule['code'];
            }
        }

        return $missing;
    }
}
