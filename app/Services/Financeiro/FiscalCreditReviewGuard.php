<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\AccountCredit;
use App\Models\AccountCreditUsage;
use App\Models\FiscalDocumentRequest;
use App\Models\FinancialEntry;
use App\Models\MapaConciliacao;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use Illuminate\Support\Collection;

/** A residual or credit is an explicit manual fiscal decision, never an automatic receipt. */
final class FiscalCreditReviewGuard
{
    public const REASON = 'payment_credit_requires_manual_review';

    public function requiresManualReview(FiscalDocumentRequest $request, bool $lockPayments = false): bool
    {
        return $this->blockedRequestIds(collect([$request]), $lockPayments)->contains($request->id);
    }

    /** Batch projection for the existing fiscal queue. Never modifies obligations or credits. */
    public function blockedRequestIds(Collection $requests, bool $lockPayments = false): Collection
    {
        $requests = $requests->filter(fn ($request) => in_array($request->document_type, [
            FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT, FiscalDocumentRequest::DOCUMENT_TYPE_INVOICE_RECEIPT,
        ], true));
        if ($requests->isEmpty()) {
            return collect();
        }

        $invoiceIds = $requests->pluck('invoice_id')->filter()->unique()->values();
        $entryIds = $requests->pluck('financial_entry_id')->filter()->unique()->values();
        $bankIds = $requests->pluck('bank_statement_id')->filter()->unique()->values();
        $mapIds = $requests->pluck('mapa_conciliacao_id')->filter()->unique()->values();
        $allocations = PaymentAllocation::query()->confirmed()
            ->where(fn ($query) => $query->whereIn('invoice_id', $invoiceIds)->orWhereIn('financial_entry_id', $entryIds))
            ->get(['invoice_id', 'financial_entry_id', 'payment_id']);
        $maps = MapaConciliacao::query()->whereIn('id', $mapIds)->get(['id', 'payment_id'])->keyBy('id');
        $entries = FinancialEntry::query()->whereIn('id', $entryIds)->get(['id', 'payment_id', 'origem_tipo']);
        $paymentIds = $allocations->pluck('payment_id')->concat($maps->pluck('payment_id'))
            ->concat($entries->pluck('payment_id'))->filter()->unique()->values();

        // The issuing path calls this inside its transaction; credit creation locks
        // the same payment row, so recheck current balances before any provider call.
        $paymentQuery = Payment::query()->confirmed()
            ->where(fn ($query) => $query->whereIn('id', $paymentIds)->orWhereIn('bank_statement_id', $bankIds))
            ->orderBy('id');
        if ($lockPayments) {
            $paymentQuery->lockForUpdate();
        }
        $payments = $paymentQuery->get(['id', 'bank_statement_id', 'unallocated_amount', 'metadata']);
        // Original credit amount, not remaining balance: spending a credit does
        // not retroactively authorise an automatic receipt for the original payment.
        $creditPaymentIds = AccountCredit::withTrashed()->whereIn('payment_id', $payments->pluck('id'))
            ->where('amount', '>', 0)->pluck('payment_id')->unique();
        $blockedPayments = $payments->filter(fn (Payment $payment) =>
            (float) $payment->unallocated_amount > 0.009 || $creditPaymentIds->contains($payment->id));
        $blockedIds = $blockedPayments->pluck('id');
        $blockedBanks = $blockedPayments->pluck('bank_statement_id')->filter();
        $blockedAllocations = $allocations->filter(fn ($allocation) => $blockedIds->contains($allocation->payment_id));
        $blockedInvoices = $blockedAllocations->pluck('invoice_id')->filter()->concat(
            AccountCreditUsage::query()->applied()->whereIn('invoice_id', $invoiceIds)->pluck('invoice_id')
        )->unique();
        $blockedEntries = $blockedAllocations->pluck('financial_entry_id')->filter()->concat(
            $entries->filter(fn ($entry) => $blockedIds->contains($entry->payment_id)
                || in_array($entry->origem_tipo, ['account_credit', 'account_credit_usage'], true))->pluck('id')
        )->unique();

        return $requests->filter(fn (FiscalDocumentRequest $request) =>
            ($request->invoice_id && $blockedInvoices->contains($request->invoice_id))
            || ($request->financial_entry_id && $blockedEntries->contains($request->financial_entry_id))
            || ($request->bank_statement_id && $blockedBanks->contains($request->bank_statement_id))
            || ($request->mapa_conciliacao_id && $blockedIds->contains($maps->get($request->mapa_conciliacao_id)?->payment_id))
        )->reject(function (FiscalDocumentRequest $request) use ($blockedPayments, $allocations): bool {
            // The invoice observer can create the fiscal request before its bank
            // reference is known. Its confirmed allocation is the canonical link.
            if (! $request->invoice_id) {
                return false;
            }
            $ids = $allocations->where('invoice_id', $request->invoice_id)->pluck('payment_id')->unique();
            $candidates = $blockedPayments->whereIn('id', $ids)->values();
            $payment = $candidates->count() === 1 ? $candidates->first() : null;

            return $payment && app(FiscalCreditApprovalService::class)->isApproved($request, $payment);
        })->pluck('id')->values();
    }
}
