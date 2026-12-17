<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use InvalidArgumentException;

final class AgentExecutionPolicy
{
    public const WEB_LIMIT = 25;
    public const CONSOLE_LIMIT = 1000;

    // Explicit, deny-by-default capability list. No tool dispatch or external provider.
    public function allows(string $key, string $capability, string $source, int $limit): bool
    {
        if ($key !== FinanceObservationAgent::KEY || $capability !== 'observe' || $limit < 1) {
            return false;
        }

        return match ($source) {
            'web_authenticated' => $limit <= self::WEB_LIMIT,
            'console' => $limit <= self::CONSOLE_LIMIT,
            'scheduled' => $limit === ObservationSchedule::LIMIT && app(ObservationSchedule::class)->isEnabled(),
            default => false,
        };
    }

    public function assertObservationAllowed(string $key, string $source, int $limit): void
    {
        if (! $this->allows($key, 'observe', $source, $limit)) {
            throw new InvalidArgumentException('Capacidade, origem ou limite não autorizado.');
        }
    }

    public function summary(): array
    {
        return [
            'manual_web_limit' => self::WEB_LIMIT,
            'manual_console_limit' => self::CONSOLE_LIMIT,
            'business_writes' => false,
            'external_calls' => false,
            'scheduled' => app(ObservationSchedule::class)->isEnabled(),
        ];
    }
}
