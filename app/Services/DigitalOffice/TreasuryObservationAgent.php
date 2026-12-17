<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use App\Models\User;
use App\Services\Financeiro\CurrentAccountService;
use Illuminate\Support\Facades\Schema;

final class TreasuryObservationAgent implements ObservationAgent
{
    public const KEY = 'treasury.current-account-observation';

    public function __construct(private readonly CurrentAccountService $accounts) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function observe(int $limit): array
    {
        foreach (['users', 'dados_financeiros', 'invoices', 'movements', 'payment_allocations', 'financial_entries', 'account_credits'] as $table) {
            if (! Schema::hasTable($table)) {
                return ['decision' => 'insufficient_evidence', 'metrics' => []];
            }
        }

        // Same user scope as the current-account audit, not a family or club-wide balance.
        // Fetch one extra identifier only to distinguish a complete scope from a partial sample.
        $ids = User::query()->orderBy('id')->limit($limit + 1)->pluck('id');
        $metrics = [
            'sample' => 0,
            'sample_truncated' => (int) ($ids->count() > $limit),
            'debt_accounts' => 0,
            'credit_accounts' => 0,
            'balanced_accounts' => 0,
            'overdue_review_accounts' => 0,
            'open_invoices' => 0,
            'open_movements' => 0,
            'future_hidden_excluded' => 0,
        ];
        $amountKeys = [
            'gross_debt' => 'gross_debt_eur',
            'available_credit' => 'available_credit_eur',
            'manual_account_balance' => 'manual_adjustment_eur',
            'net_debt' => 'net_balance_eur',
            'overdue_debt' => 'classified_overdue_eur',
        ];
        $cents = array_fill_keys(array_values($amountKeys), 0);
        foreach ($ids->take($limit) as $id) {
            $summary = $this->accounts->summarize(['user_id' => (string) $id]);
            $metrics['sample']++;
            $netCents = (int) round($summary['net_debt'] * 100);
            $metrics[match (true) {
                $netCents > 0 => 'debt_accounts',
                $netCents < 0 => 'credit_accounts',
                default => 'balanced_accounts',
            }]++;
            // A positive balance and an amount classified as overdue warrant human review.
            // Neither is a finding of error or authority to contact/charge a member.
            if ($netCents > 0 && $summary['overdue_debt'] > 0.009) {
                $metrics['overdue_review_accounts']++;
            }
            $metrics['open_invoices'] += (int) $summary['open_invoice_count'];
            $metrics['open_movements'] += (int) $summary['open_movement_count'];
            $metrics['future_hidden_excluded'] += (int) $summary['future_hidden_excluded_count'];
            foreach ($amountKeys as $source => $metric) {
                $cents[$metric] += (int) round($summary[$source] * 100);
            }
        }
        foreach ($cents as $metric => $amount) {
            $metrics[$metric] = $amount / 100;
        }

        return [
            'decision' => $metrics['overdue_review_accounts'] > 0
                ? 'review_required'
                : ($metrics['sample'] === 0 || $metrics['sample_truncated'] === 1
                    ? 'insufficient_evidence' : 'observed_without_disagreement'),
            'metrics' => $metrics,
        ];
    }
}
