<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use App\Models\BankStatement;
use App\Models\PaymentEmailEvidence;
use App\Services\Financeiro\BankReconciliationSuggestionService;

/** Routes eligible bank rows to the existing Financeiro suggestion engine, never confirms them. */
final class PaymentEvidenceSuggestionBridge
{
    public function __construct(private readonly BankReconciliationSuggestionService $suggestions) {}

    public function prepare(): int
    {
        $account = trim((string) config('payment_evidence.statement_account'));
        if ($account === '' || ! config('payment_evidence.gmail_enabled')) {
            return 0;
        }

        // Oldest unanalysed candidates first; bound work on the production micro VM.
        // A newly learned payer will be considered on the next eligible refresh.
        $candidates = BankStatement::query()->where('conta', $account)->where('valor', '>', 0)
            ->whereIn('id', PaymentEmailEvidence::query()
                ->whereNotNull('proof_fingerprint')->whereNull('settled_payment_id')
                ->whereIn('status', ['review_bank', 'bank_candidate', 'review_allocation'])
                ->whereIn('reason', ['same_date_amount_review', 'window_amount_review', 'exact_bank_candidate', 'explicit_invoice_reference_required', 'document_extraction_requires_review'])
                ->whereNotNull('candidate_bank_statement_id')->select('candidate_bank_statement_id'))
            ->where(fn ($query) => $query->whereNull('suggestions_analyzed_at')
                ->orWhere('suggestions_analyzed_at', '<=', now()->subMinutes(30)))
            ->where(fn ($query) => $query->whereNull('conciliado')->orWhere('conciliado', false))
            ->orderByRaw('CASE WHEN suggestions_analyzed_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('suggestions_analyzed_at')->orderBy('id')->limit(5)->get();

        $prepared = 0;
        foreach ($candidates as $bank) {
            if ($bank->availableForReceipt() <= 0) {
                continue;
            }

            // Do not force regeneration: the canonical engine preserves manual rejections
            // and decides whether active suggestions may be reused.
            $this->suggestions->generateForBankStatement($bank);
            $prepared++;
        }

        return $prepared;
    }
}
