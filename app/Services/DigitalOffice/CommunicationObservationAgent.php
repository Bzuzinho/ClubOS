<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use App\Services\Communication\CommunicationAsyncPipelineAuditService;

final class CommunicationObservationAgent implements ObservationAgent
{
    public const KEY = 'communication.delivery-observation';

    public function __construct(private readonly CommunicationAsyncPipelineAuditService $audit) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function observe(int $limit): array
    {
        $metrics = $this->audit->observeRecipientSample($limit);
        if ($metrics === []) {
            return ['decision' => 'insufficient_evidence', 'metrics' => []];
        }

        $requiresReview = $metrics['exhausted'] > 0
            || $metrics['stale_processing'] > 0
            || $metrics['missing_provider'] > 0
            || $metrics['missing_provider_reference'] > 0;

        return [
            'decision' => $requiresReview
                ? 'review_required'
                : ($metrics['sample'] === 0 || $metrics['sample_truncated'] === 1
                    ? 'insufficient_evidence' : 'observed_without_disagreement'),
            'metrics' => $metrics,
        ];
    }
}
