<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use App\Models\BankStatement;
use App\Models\FiscalDocumentRequest;
use App\Models\Invoice;
use App\Models\MapaConciliacao;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentEmailEvidence;
use App\Services\Financeiro\FinancialSettlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deliberately narrow autonomous path: an existing, unique ClubOS invoice
 * payment reference, also present exactly on the actual bank row. No name,
 * amount-only matching, alias, equipment, multi-invoice or residual inference.
 */
final class ExactPaymentEvidenceSettlement
{
    public function __construct(private readonly FinancialSettlementService $settlement) {}

    public function reconcile(): int
    {
        if (! config('payment_evidence.gmail_enabled') || ! config('payment_evidence.auto_reconcile_enabled')) {
            return 0;
        }
        $count = 0;
        PaymentEmailEvidence::query()->where('status', 'bank_candidate')->chunkById(100, function ($records) use (&$count): void {
            foreach ($records as $record) {
                try {
                    $count += (int) DB::transaction(fn (): bool => $this->settle($record->id));
                } catch (ValidationException) {
                    // The transaction has rolled back; the operator can review the reason in the canonical module.
                    PaymentEmailEvidence::query()->whereKey($record->id)->where('status', 'bank_candidate')
                        ->update(['status' => 'review_allocation', 'reason' => 'canonical_validation_failed']);
                }
            }
        });

        return $count;
    }

    private function settle(string $id): bool
    {
        $item = PaymentEmailEvidence::query()->lockForUpdate()->findOrFail($id);
        if ($item->status !== 'bank_candidate' || $item->settled_payment_id) {
            return false;
        }
        $proof = $item->proof;
        if (($proof['source'] ?? null) === 'attachment') {
            return $this->review($item, 'document_extraction_requires_review');
        }
        $reference = $proof['reference'] ?? '';
        $cents = $proof['amount_cents'] ?? 0;
        $account = (string) config('payment_evidence.statement_account');
        if (! is_string($reference) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{7,79}$/D', $reference)
            || ! is_int($cents) || $cents <= 0 || ! filled($account) || ! $item->candidate_bank_statement_id) {
            return $this->review($item, 'explicit_invoice_reference_required');
        }
        if (PaymentEmailEvidence::query()->where('mailbox', $item->mailbox)
            ->where('proof_fingerprint', $item->proof_fingerprint)->whereKeyNot($item->id)->exists()) {
            return $this->review($item, 'duplicate_claim');
        }
        $bank = BankStatement::query()->lockForUpdate()->find($item->candidate_bank_statement_id);
        $amount = $cents / 100;
        if (! $bank || $bank->conta !== $account || $bank->data_movimento->toDateString() !== $proof['date']
            || (int) round((float) $bank->valor * 100) !== $cents || (int) round($bank->availableForReceipt() * 100) !== $cents
            || ! in_array($reference, [$bank->referencia, $bank->descricao], true)
            || BankStatement::query()->where('conta', $account)->where('valor', $amount)
                ->whereDate('data_movimento', $proof['date'])->whereKeyNot($bank->id)
                ->where(fn ($query) => $query->where('referencia', $reference)->orWhere('descricao', $reference))->exists()
            || Payment::query()->where('bank_statement_id', $bank->id)->exists()
            || MapaConciliacao::query()->where('extrato_id', $bank->id)->exists()) {
            return $this->review($item, 'bank_changed_or_previously_allocated');
        }

        $invoices = Invoice::query()->where('referencia_pagamento', $reference)->lockForUpdate()->limit(2)->get();
        $invoice = $invoices->count() === 1 ? $invoices->first() : null;
        if (! $invoice || $invoice->referencia_pagamento !== $reference || ! $invoice->user_id
            || $invoice->tipo !== 'mensalidade' || $invoice->oculta
            || ! in_array($invoice->estado_pagamento, ['pendente', 'vencido'], true)
            || (int) round((float) $invoice->valor_total * 100) !== $cents
            || (float) ($invoice->valor_pago ?? 0) > 0
            || filled($invoice->numero_recibo) || filled($invoice->recibo_emitido_em)
            || PaymentAllocation::query()->where('invoice_id', $invoice->id)->exists()
            || MapaConciliacao::query()->where('fatura_id', $invoice->id)->exists()
            || FiscalDocumentRequest::withTrashed()->where('invoice_id', $invoice->id)->exists()) {
            return $this->review($item, 'invoice_not_unique_or_not_open');
        }
        $payment = $this->settlement->settleInvoices([
            ['invoice_id' => $invoice->id, 'amount' => $amount],
        ], [
            'bank_statement_id' => $bank->id,
            'method' => 'transferencia',
            'source' => Payment::SOURCE_RECONCILIATION,
            'user_id' => $invoice->user_id,
            'create_credit' => false,
            'metadata' => ['payment_email_evidence_id' => $item->id],
            'map_rule' => 'gmail_exact_invoice_reference',
        ]);
        $item->fill([
            'settled_payment_id' => $payment->id,
            'status' => 'reconciled',
            'reason' => 'canonical_payment_confirmed',
        ])->save();

        return true;
    }

    private function review(PaymentEmailEvidence $item, string $reason): bool
    {
        $item->fill(['status' => 'review_allocation', 'reason' => $reason])->save();

        return false;
    }
}
