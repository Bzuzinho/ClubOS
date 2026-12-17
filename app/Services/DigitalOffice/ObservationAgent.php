<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

interface ObservationAgent
{
    /** Stable identifier; not supplied by an external model. */
    public function key(): string;

    /**
     * Return only aggregate metrics and an internal review classification.
     * Implementations must not write business records or call external providers.
     * @return array{decision:string,metrics:array<string,int|float|null>}
     */
    public function observe(int $limit): array;
}
