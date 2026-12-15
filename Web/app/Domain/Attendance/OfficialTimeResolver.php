<?php

namespace App\Domain\Attendance;

use App\Enums\AlertSeverity;
use App\Models\ComplianceAlert;
use App\Models\Punch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Hora oficial de un marcaje (regla 8 de AGENTS.md con la excepción aprobada por el
 * dueño, dic-2026). Reutilizable por la app, el kiosco web y la PWA de huella.
 *
 *  - En línea: la hora oficial es la de recepción en el servidor.
 *  - Sin conexión: la hora del dispositivo (`occurred_at`) es la oficial SÓLO si el
 *    dispositivo está aprobado, el evento viene firmado con su clave y la hora es
 *    coherente: no está en el futuro respecto a la recepción (tolerancia de 2 min),
 *    no es anterior al último marcaje ya sincronizado de ese dispositivo (o del
 *    colaborador si no hay dispositivo) y no excede la antigüedad máxima de la
 *    política (`offline_max_hours`, p. ej. 72 h).
 *  - Si algo no cuadra, el marcaje se registra igual con hora oficial = recepción,
 *    marcado `time_under_review` («hora por revisar») y con alerta para RH.
 *
 * Nunca descarta ni modifica marcajes: sólo decide qué hora se reconoce.
 */
final class OfficialTimeResolver
{
    public const FUTURE_TOLERANCE_SECONDS = 120;

    public const ANOMALY = 'time_under_review';

    public const REASON_UNTRUSTED_DEVICE = 'untrusted_device';

    public const REASON_INVALID_SIGNATURE = 'invalid_signature';

    public const REASON_NO_DEVICE_TIME = 'no_device_time';

    public const REASON_FUTURE = 'future_time';

    public const REASON_TOO_OLD = 'too_old';

    public const REASON_BEFORE_LAST = 'before_last_synced';

    /** Regla de Cumplimiento para RH. */
    public const RULE = 'offline_time_review';

    private const REASON_LABELS = [
        self::REASON_UNTRUSTED_DEVICE => 'dispositivo no autorizado',
        self::REASON_INVALID_SIGNATURE => 'firma inválida',
        self::REASON_NO_DEVICE_TIME => 'sin hora del dispositivo',
        self::REASON_FUTURE => 'hora en el futuro',
        self::REASON_TOO_OLD => 'demasiado antigua',
        self::REASON_BEFORE_LAST => 'anterior al último marcaje sincronizado',
    ];

    /**
     * @param  bool  $trustedSource  dispositivo aprobado (o kiosco/lector autorizado por RH)
     * @param  bool  $signatureValid  el evento trae la firma válida de ese origen
     */
    public function resolve(
        int $employeeId,
        ?int $deviceId,
        bool $capturedOffline,
        ?CarbonImmutable $occurredAt,
        CarbonImmutable $receivedAt,
        bool $trustedSource,
        bool $signatureValid,
        int $maxAgeHours,
        ?int $kioskId = null,
    ): OfficialTime {
        if (! $capturedOffline) {
            return new OfficialTime($receivedAt, false, []);
        }

        $reasons = [];
        if (! $trustedSource) {
            $reasons[] = self::REASON_UNTRUSTED_DEVICE;
        }
        if (! $signatureValid) {
            $reasons[] = self::REASON_INVALID_SIGNATURE;
        }
        if ($occurredAt === null) {
            $reasons[] = self::REASON_NO_DEVICE_TIME;
        } else {
            if ($occurredAt->gt($receivedAt->addSeconds(self::FUTURE_TOLERANCE_SECONDS))) {
                $reasons[] = self::REASON_FUTURE;
            }
            if ($occurredAt->lt($receivedAt->subHours(max(1, $maxAgeHours)))) {
                $reasons[] = self::REASON_TOO_OLD;
            }
            $last = $this->lastSynced($employeeId, $deviceId, $kioskId);
            if ($last !== null && $occurredAt->lt($last)) {
                $reasons[] = self::REASON_BEFORE_LAST;
            }
        }

        if ($reasons !== []) {
            return new OfficialTime($receivedAt, false, $reasons);
        }

        // Dentro de la tolerancia futura se reconoce como máximo la hora de recepción.
        return new OfficialTime($occurredAt->min($receivedAt), true, []);
    }

    /**
     * Abre o actualiza la alerta del día «hora por revisar» en Cumplimiento.
     */
    public function openReviewAlert(Punch $punch, OfficialTime $official): ComplianceAlert
    {
        $entry = [
            'punch_uuid' => $punch->uuid,
            'type' => $punch->type->value,
            'device_time' => $punch->device_time?->utc()->format('Y-m-d\TH:i:s\Z'),
            'received_at' => $official->time->utc()->format('Y-m-d\TH:i:s\Z'),
            'reasons' => $official->reasons,
        ];

        $alert = ComplianceAlert::query()
            ->withoutGlobalScopes()
            ->where('employee_id', $punch->employee_id)
            ->whereDate('date', $punch->local_date)
            ->where('rule_code', self::RULE)
            ->first();

        $data = (array) ($alert->data ?? []);
        $entries = array_values(array_filter((array) ($data['punches'] ?? []), fn ($e) => ($e['punch_uuid'] ?? null) !== $punch->uuid));
        $entries[] = $entry;
        $reasons = array_values(array_unique(array_merge(...array_map(fn ($e) => (array) ($e['reasons'] ?? []), $entries))));
        $critical = array_intersect($reasons, [self::REASON_INVALID_SIGNATURE, self::REASON_UNTRUSTED_DEVICE, self::REASON_FUTURE]) !== [];

        $attributes = [
            'severity' => $critical ? AlertSeverity::Critical : AlertSeverity::Warning,
            'message' => Str::limit('Marcaje sin conexión con hora por revisar ('.implode(', ', array_map(fn ($r) => self::REASON_LABELS[$r] ?? $r, $reasons)).'): se tomó la hora de recepción.', 250),
            'legal_basis' => 'LFT art. 132 fr. XXXIV (registro electrónico de jornada)',
            'data' => ['punches' => $entries],
        ];

        if ($alert === null) {
            return ComplianceAlert::query()->create([
                'organization_id' => $punch->organization_id,
                'employee_id' => $punch->employee_id,
                'date' => $punch->local_date->toDateString(),
                'rule_code' => self::RULE,
                'status' => 'open',
                ...$attributes,
            ]);
        }

        $alert->fill($attributes);
        if ($alert->status === 'resolved') {
            $alert->fill(['status' => 'open', 'resolved_at' => null, 'resolved_by' => null, 'resolution_note' => null]);
        }
        $alert->save();

        return $alert;
    }

    /**
     * Hora oficial del último marcaje ya registrado del mismo origen.
     */
    private function lastSynced(int $employeeId, ?int $deviceId, ?int $kioskId): ?CarbonImmutable
    {
        $query = Punch::query()->withoutGlobalScopes()->where('employee_id', $employeeId);
        if ($deviceId !== null) {
            $query->where('device_id', $deviceId);
        } elseif ($kioskId !== null) {
            $query->where('kiosk_id', $kioskId);
        }

        $last = null;
        foreach ($query->orderByDesc('id')->limit(5)->get() as $punch) {
            $t = EffectiveTimeline::punchTime($punch);
            $last = $last === null || $t->gt($last) ? $t : $last;
        }

        return $last;
    }
}
