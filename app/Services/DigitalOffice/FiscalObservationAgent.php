<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use App\Services\Financeiro\FiscalDocumentAuditService;
use Illuminate\Support\Facades\Schema;

final class FiscalObservationAgent implements ObservationAgent
{
    public const KEY = 'fiscal.document-observation';

    public function __construct(private readonly FiscalDocumentAuditService $audit) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function observe(int $limit): array
    {
        // Missing canonical sources are not a clean result.
        foreach (['fiscal_document_requests', 'invoices', 'payments', 'payment_allocations', 'financial_entries'] as $table) {
            if (! Schema::hasTable($table)) {
                return ['decision' => 'insufficient_evidence', 'metrics' => []];
            }
        }

        $report = $this->audit->audit(['sample_limit' => $limit]);
        $summary = $report['summary'];
        $metrics = [
            'sample' => (int) $summary['total_fiscal_requests_scanned'],
            'pending' => (int) $summary['pending_request_count'],
            'issued' => (int) $summary['issued_document_count'],
            'critical' => (int) $summary['critical_count'],
            'warning' => (int) $summary['warning_count'],
            'actionable' => (int) $summary['actionable_count'],
            'ready_for_review' => (int) $summary['pending_ready_for_external_issue_count'],
            'stale_pending' => (int) $summary['stale_pending_without_external_document_count'],
            'amount_mismatch' => (int) $summary['amount_mismatch_count'],
            'duplicate_requests' => (int) $summary['duplicate_request_count'],
            'duplicate_documents' => (int) $summary['duplicate_external_document_count'],
        ];

        return [
            'decision' => $metrics['actionable'] > 0 || $metrics['critical'] > 0 || $metrics['warning'] > 0
                ? 'review_required'
                : ($metrics['sample'] === 0 ? 'insufficient_evidence' : 'observed_without_disagreement'),
            'metrics' => $metrics,
        ];
    }
}
