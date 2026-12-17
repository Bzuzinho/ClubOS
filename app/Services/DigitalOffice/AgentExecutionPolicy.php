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
        if (! in_array($key, ObservationCatalogue::keys(), true) || $capability !== 'observe' || $limit < 1) {
            return false;
        }

        $definition = ObservationCatalogue::definition($key);

        return match ($source) {
            'web_authenticated' => $limit <= $definition['web_limit'],
            'console' => $limit <= $definition['console_limit'],
            'scheduled' => $key === FinanceObservationAgent::KEY && $limit === ObservationSchedule::LIMIT && app(ObservationSchedule::class)->isEnabled(),
            default => false,
        };
    }

    public function assertObservationAllowed(string $key, string $source, int $limit): void
    {
        if (! $this->allows($key, 'observe', $source, $limit)) {
            throw new InvalidArgumentException('Capacidade, origem ou limite não autorizado.');
        }
    }

    public function summary(string $key = FinanceObservationAgent::KEY): array
    {
        $definition = ObservationCatalogue::definition($key);
        return [
            'manual_web_limit' => $definition['web_limit'],
            'manual_console_limit' => $definition['console_limit'],
            'business_writes' => false,
            'external_calls' => false,
            'scheduled' => $key === FinanceObservationAgent::KEY && app(ObservationSchedule::class)->isEnabled(),
        ];
    }
}
