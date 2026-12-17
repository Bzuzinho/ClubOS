<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice\Ai;

interface AiAssessmentProvider
{
    // Typed data in, typed classification and usage out. No arbitrary prompts or tool actions.
    public function assess(AiAssessmentRequest $request): AiAssessmentResponse;
}
