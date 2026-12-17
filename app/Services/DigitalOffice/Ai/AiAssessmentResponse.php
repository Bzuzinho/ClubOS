<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice\Ai;

use InvalidArgumentException;

final readonly class AiAssessmentResponse
{
    public const DECISIONS = ['review_required', 'insufficient_evidence', 'observed_without_disagreement'];

    public function __construct(
        public string $decision,
        public int $inputTokens,
        public int $outputTokens,
    ) {
        if (! in_array($decision, self::DECISIONS, true) || $inputTokens < 0 || $outputTokens < 0) {
            throw new InvalidArgumentException('Resposta estruturada inválida.');
        }
    }
}
