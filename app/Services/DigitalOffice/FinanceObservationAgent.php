<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use App\Services\Financeiro\ReconciliationObservation;

final class FinanceObservationAgent implements ObservationAgent
{
    public const KEY = 'finance.reconciliation-observation';

    public function __construct(private readonly ReconciliationObservation $observation) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function observe(int $limit): array
    {
        $report = $this->observation->report($limit);

        // A historic agreement is not evidence that the actual allocation was correct.
        $disagreements = $report['wrong_amount'] + $report['wrong_target'] + $report['ambiguous'];
        $incomplete = $report['unsupported'] + $report['no_prediction'];

        return [
            'decision' => $disagreements > 0 ? 'review_required'
                : ($report['ranked'] === 0 || $incomplete > 0 ? 'insufficient_evidence' : 'observed_without_disagreement'),
            'metrics' => array_intersect_key($report, array_flip([
                'sample', 'unsupported', 'no_prediction', 'ambiguous', 'exact',
                'wrong_amount', 'wrong_target', 'ranked', 'exact_pct', 'target_pct',
            ])),
        ];
    }
}
