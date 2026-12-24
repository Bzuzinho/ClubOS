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
use Illuminate\Support\Carbon;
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
        $document = ($proof['source'] ?? null) === 'attachment';
        if ($document && ! $this->authorisedDocument($proof, $item->proof_fingerprint)) {
            return $this->review($item, 'document_extraction_requires_review');
        }
        $reference = $proof['reference'] ?? '';
        $cents = $proof['amount_cents'] ?? 0;
        $account = (string) config('payment_evidence.statement_account');
        $proofDate = $proof['date'] ?? null;
        if (! is_string($reference) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{7,79}$/D', $reference)
            || ! is_int($cents) || $cents <= 0 || ! filled($account) || ! $item->candidate_bank_statement_id
            || ! is_string($proofDate) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $proofDate)
            || ! checkdate((int) substr($proofDate, 5, 2), (int) substr($proofDate, 8, 2), (int) substr($proofDate, 0, 4))) {
            return $this->review($item, 'explicit_invoice_reference_required');
        }
        if (PaymentEmailEvidence::query()->where('mailbox', $item->mailbox)
            ->where('proof_fingerprint', $item->proof_fingerprint)->whereKeyNot($item->id)->exists()) {
            return $this->review($item, 'duplicate_claim');
        }
        $bank = BankStatement::query()->lockForUpdate()->find($item->candidate_bank_statement_id);
        $amount = $cents / 100;
        $date = Carbon::createFromFormat('!Y-m-d', $proofDate, 'Europe/Lisbon');
        $start = $date->copy()->subDays(3)->toDateString();
        $end = $date->copy()->addDays(7)->toDateString();
        $bankDate = $bank?->data_movimento?->toDateString();
        $crossDate = $bankDate !== null && $bankDate !== $proofDate;
        if ($crossDate && ! config('payment_evidence.auto_exact_window_enabled')) {
            $item->fill(['status' => 'review_bank', 'reason' => 'window_amount_review'])->save();

            return false;
        }
        if (! $bank || $bank->conta !== $account || ! $bankDate || $bankDate < $start || $bankDate > $end
            || ($crossDate && ($proofDate > Carbon::today('Europe/Lisbon')->toDateString()
                || $bankDate > Carbon::today('Europe/Lisbon')->toDateString()))
            || (int) round((float) $bank->valor * 100) !== $cents || (int) round($bank->availableForReceipt() * 100) !== $cents
            || ! in_array($reference, [$bank->referencia, $bank->descricao], true)
            || BankStatement::query()->where('conta', $account)->where('valor', $amount)
                ->whereDate('data_movimento', $bankDate)->whereKeyNot($bank->id)
                ->where(fn ($query) => $query->where('referencia', $reference)->orWhere('descricao', $reference))->exists()
            || Payment::query()->where('bank_statement_id', $bank->id)->exists()
            || MapaConciliacao::query()->where('extrato_id', $bank->id)->exists()) {
            return $this->review($item, 'bank_changed_or_previously_allocated');
        }

        // Recheck the whole matching window under the existing bank lock.
        // For attachments or a cross-date match, another equal-valued line requires review.
        if (($document || $crossDate) && (BankStatement::query()->where('conta', $account)->where('valor', $amount)
            ->whereDate('data_movimento', '>=', $start)
            ->whereDate('data_movimento', '<=', $end)
            ->whereKeyNot($bank->id)->exists()
            || PaymentEmailEvidence::query()->whereKeyNot($item->id)
                ->where('candidate_bank_statement_id', $bank->id)->exists())) {
            return $this->review($item, $crossDate ? 'window_bank_match_ambiguous' : 'document_bank_match_ambiguous');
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
        $earliestDate = min($proofDate, $bankDate);
        if (($document || $crossDate) && (! $invoice->data_emissao || ! $invoice->data_fatura
            || $invoice->data_emissao->toDateString() > $earliestDate
            || $invoice->data_fatura->toDateString() > $earliestDate)) {
            return $this->review($item, $crossDate ? 'window_invoice_date_requires_review' : 'document_invoice_date_requires_review');
        }
        $payment = $this->settlement->settleInvoices([
            ['invoice_id' => $invoice->id, 'amount' => $amount],
        ], [
            'bank_statement_id' => $bank->id,
            'method' => 'transferencia',
            'source' => Payment::SOURCE_RECONCILIATION,
            'user_id' => $invoice->user_id,
            'create_credit' => false,
            'metadata' => ['payment_email_evidence_id' => $item->id, ...($crossDate ? ['evidence_transfer_date' => $proofDate, 'evidence_bank_date' => $bankDate] : [])],
            'map_rule' => $document ? 'gmail_document_exact_invoice_reference' : 'gmail_exact_invoice_reference',
        ]);
        $item->fill([
            'settled_payment_id' => $payment->id,
            'status' => 'reconciled',
            'reason' => 'canonical_payment_confirmed',
        ])->save();

        return true;
    }

    private function authorisedDocument(array $proof, ?string $fingerprint): bool
    {
        $iban = strtoupper(preg_replace('/\s+/', '', (string) config('payment_evidence.beneficiary_iban')));
        $sha = $proof['document_beneficiary_sha256'] ?? null;
        $date = $proof['date'] ?? null;
        $reference = $proof['reference'] ?? null;
        $cents = $proof['amount_cents'] ?? null;
        if (! is_string($date) || ! is_string($reference) || ! is_int($cents) || ! $fingerprint) {
            return false;
        }
        $fields = ['date' => $date, 'amount_cents' => $cents, 'reference' => $reference];

        return config('payment_evidence.documents_enabled') && config('payment_evidence.auto_document_reconcile_enabled')
            && preg_match('/^PT50\d{21}$/D', $iban) === 1
            && is_string($sha) && hash_equals(hash('sha256', $iban), $sha)
            && hash_equals(hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), $fingerprint)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1
            && $date <= Carbon::today('Europe/Lisbon')->toDateString();
    }

    private function review(PaymentEmailEvidence $item, string $reason): bool
    {
        $item->fill(['status' => 'review_allocation', 'reason' => $reason])->save();

        return false;
    }
}
