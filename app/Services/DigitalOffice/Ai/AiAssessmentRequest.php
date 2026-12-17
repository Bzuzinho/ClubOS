<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice\Ai;

use InvalidArgumentException;

// Only server-defined synthetic fixtures can construct this request in the simulation phase.
final readonly class AiAssessmentRequest
{
    public const SCENARIOS = [
        'divergences' => 'Divergências na amostra',
        'insufficient' => 'Evidência insuficiente',
        'agreement' => 'Concordância histórica',
    ];

    private function __construct(
        public string $scenario,
        public int $sample,
        public int $comparable,
        public int $disagreements,
        public int $maxInputTokens,
        public int $maxOutputTokens,
    ) {}

    public static function synthetic(string $scenario): self
    {
        return match ($scenario) {
            'divergences' => new self($scenario, 25, 20, 3, 256, 64),
            'insufficient' => new self($scenario, 25, 0, 0, 256, 64),
            'agreement' => new self($scenario, 25, 25, 0, 256, 64),
            default => throw new InvalidArgumentException('Cenário de simulação desconhecido.'),
        };
    }
}
