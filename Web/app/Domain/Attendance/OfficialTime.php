<?php

namespace App\Domain\Attendance;

use Carbon\CarbonImmutable;

/**
 * Resultado de OfficialTimeResolver.
 */
final readonly class OfficialTime
{
    /**
     * @param  list<string>  $reasons  motivos por los que la hora del dispositivo no se reconoció
     */
    public function __construct(
        public CarbonImmutable $time,
        /** true: la hora oficial es la del dispositivo (captura sin conexión coherente). */
        public bool $fromDevice,
        public array $reasons,
    ) {}

    /** Sin conexión con algo que no cuadra: «hora por revisar». */
    public function underReview(): bool
    {
        return $this->reasons !== [];
    }
}
