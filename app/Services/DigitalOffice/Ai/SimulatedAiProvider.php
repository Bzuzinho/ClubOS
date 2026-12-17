<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice\Ai;

final class SimulatedAiProvider implements AiAssessmentProvider
{
    public const VERSION = 'simulated-v1';

    public function assess(AiAssessmentRequest $request): AiAssessmentResponse
    {
        // Deterministic local fixture, not inference by a real language model.
        $decision = $request->disagreements > 0 ? 'review_required'
            : ($request->comparable < $request->sample ? 'insufficient_evidence' : 'observed_without_disagreement');

        // Fabricated token counts only, never provider telemetry.
        return new AiAssessmentResponse($decision, 128, 32);
    }
}
