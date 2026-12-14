<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\BankStatement;

final class ReconciliationObservation
{
    /** No status, rejection reason or outcome is used to rank suggestions. */
    public function report(int $limit): array
    {
        $counts = array_fill_keys(['sample', 'unsupported', 'no_prediction', 'ambiguous', 'exact', 'wrong_amount', 'wrong_target'], 0);
        $statements = BankStatement::query()
            ->where('conciliacao_status', 'reconciled')->where('valor', '>', 0)
            ->orderByDesc('data_movimento')->orderBy('id')
            ->with([
                'payments' => fn ($q) => $q->confirmed(),
                'payments.allocations' => fn ($q) => $q->confirmed(),
                'suggestions:id,bank_statement_id,created_at,score,suggested_allocations',
            ])->limit($limit)->get(['id', 'valor']);

        foreach ($statements as $statement) {
            $counts['sample']++;
            $actual = $statement->payments->flatMap->allocations;
            $first = $actual->min('created_at');
            $predictions = $statement->suggestions
                ->filter(fn ($row) => $first && $row->created_at && $row->created_at->lt($first))
                ->map(fn ($row) => ['score' => $row->score, 'rows' => $row->suggested_allocations])
                ->values()->all();
            $counts[$this->classify($actual->map->only(['invoice_id', 'amount'])->all(), $predictions, $statement->valor)]++;
        }

        $ranked = $counts['exact'] + $counts['wrong_amount'] + $counts['wrong_target'];

        return $counts + [
            'ranked' => $ranked,
            'exact_pct' => $ranked ? round(100 * $counts['exact'] / $ranked, 2) : null,
            'target_pct' => $ranked ? round(100 * ($ranked - $counts['wrong_target']) / $ranked, 2) : null,
            'external_calls' => 0,
        ];
    }

    public function classify(array $actual, array $predictions, string $total): string
    {
        $truth = $this->signature($actual);
        if (!$truth || array_sum($truth) !== (int) round((float) $total * 100)) {
            return 'unsupported';
        }
        if (!$predictions) {
            return 'no_prediction';
        }

        $top = max(array_column($predictions, 'score'));
        $best = null;
        foreach ($predictions as $prediction) {
            if ($prediction['score'] != $top) {
                continue;
            }
            $signature = $this->signature($prediction['rows']);
            if (!$signature) {
                return 'unsupported';
            }
            if ($best !== null && $signature !== $best) {
                return 'ambiguous';
            }
            $best = $signature;
        }

        if (array_keys($truth) !== array_keys($best)) {
            return 'wrong_target';
        }

        return $truth === $best ? 'exact' : 'wrong_amount';
    }

    private function signature(?array $rows): array
    {
        $signature = [];
        foreach ($rows ?? [] as $row) {
            $id = $row['invoice_id'] ?? null;
            $amount = $row['amount'] ?? null;
            if (!is_string($id) || $id === '' || !is_numeric($amount) || (float) $amount <= 0) {
                return [];
            }
            $signature[$id] = ($signature[$id] ?? 0) + (int) round((float) $amount * 100);
        }
        ksort($signature);

        return $signature;
    }
}
