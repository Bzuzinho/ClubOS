<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice\Ai;

use InvalidArgumentException;

final class AiCostCalculator
{
    public const SYNTHETIC_TARIFF = 'synthetic-v1';
    // Fabricated rates in micro-EUR per million tokens, not provider prices.
    public const SYNTHETIC_INPUT_RATE = 2_000_000;
    public const SYNTHETIC_OUTPUT_RATE = 8_000_000;

    public function quote(int $input, int $output, int $inputRate, int $outputRate): int
    {
        foreach ([$input, $output] as $tokens) {
            if ($tokens < 0 || $tokens > 1_000_000) {
                throw new InvalidArgumentException('Quantidade de tokens fora do limite.');
            }
        }
        foreach ([$inputRate, $outputRate] as $rate) {
            if ($rate < 0 || $rate > 1_000_000_000) {
                throw new InvalidArgumentException('Tarifa fora do limite.');
            }
        }

        // Integer ceiling per component, conservative; no floating point or foreign currency.
        return intdiv($input * $inputRate + 999_999, 1_000_000)
            + intdiv($output * $outputRate + 999_999, 1_000_000);
    }
}
