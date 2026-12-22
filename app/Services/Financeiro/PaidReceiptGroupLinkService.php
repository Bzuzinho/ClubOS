<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\AccountCredit;
use App\Models\BankStatement;
use App\Models\BankTransactionAllocation;
use App\Models\FiscalDocumentRequest;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ReceiptImportItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Attach an already issued original; never settle, issue or send anything. */
final class PaidReceiptGroupLinkService
{
    public function __construct(private readonly FiscalDocumentRequestService $requests) {}

    /** A single paid invoice is the anchor; expand only an unambiguous original payment. */
    public function preview(ReceiptImportItem $item, bool $lock = false): ?array
    {
        $anchor = $item->invoice_id;
        if (! $anchor) {
            return null;
        }
        $ids = PaymentAllocation::query()->confirmed()->where('invoice_id', $anchor)->pluck('payment_id')->unique();
        if ($ids->count() !== 1) {
            return null;
        }
        $payment = Payment::query()->confirmed()->find($ids->first());
        if (! $payment) {
            return null;
        }
        $grouped = $payment->allocations()->confirmed()->count() > 1
            || $payment->credits()->where('status', '!=', AccountCredit::STATUS_CANCELLED)->where('amount', '>', 0)->exists();
        if (! $grouped) {
            return null;
        }
        if ($lock) {
            // Same original bank and payment must not be changed concurrently.
            BankStatement::query()->whereKey($payment->bank_statement_id)->lockForUpdate()->first();
            $payment = Payment::query()->confirmed()->lockForUpdate()->findOrFail($payment->id);
        }
        $allocations = $payment->allocations()->confirmed()->orderBy('id');
        $credits = $payment->credits()->where('status', '!=', AccountCredit::STATUS_CANCELLED)->orderBy('id');
        if ($lock) {
            $allocations->lockForUpdate();
            $credits->lockForUpdate();
        }
        $allocations = $allocations->get();
        $credits = $credits->get();
        $invoiceIds = $allocations->pluck('invoice_id')->filter()->unique()->sort()->values();
        $invoiceQuery = Invoice::query()->whereIn('id', $invoiceIds)->orderBy('id');
        $requestQuery = FiscalDocumentRequest::withTrashed()->whereIn('invoice_id', $invoiceIds)
            ->whereIn('document_type', ['receipt', 'invoice_receipt'])->orderBy('id');
        $invoices = ($lock ? $invoiceQuery->lockForUpdate() : $invoiceQuery)->get()->keyBy('id');
        $requests = ($lock ? $requestQuery->lockForUpdate() : $requestQuery)->get();
        $anchorRequest = $requests->firstWhere('invoice_id', $anchor);

        if (! $anchorRequest || ! $item->recibo_emitido_em || $item->recibo_emitido_em->isFuture()
            || blank($item->numero_recibo) || mb_strlen($item->numero_recibo) > 100 || blank($item->extracted_nif)
            || $payment->user_id !== $item->user_id || filled(data_get($payment->metadata, 'receipt_import_item_id'))
            || filled(data_get($payment->metadata, 'grouped_fiscal_receipt.receipt_item_id'))
            || $invoiceIds->count() !== $allocations->count() || $invoices->count() !== $invoiceIds->count()
            || $requests->count() !== $invoiceIds->count() || $requests->pluck('invoice_id')->unique()->count() !== $requests->count()
            || $allocations->contains(fn ($row) => $row->financial_entry_id || $this->cents($row->amount) <= 0)
            || $credits->contains(fn ($row) => $row->source !== AccountCredit::SOURCE_PAYMENT_OVERALLOCATION
                || $row->user_id !== $payment->user_id || $row->family_id !== $payment->family_id
                || $this->cents($row->amount) <= 0)) {
            $this->invalid();
        }
        $coverage = app(FiscalPaymentReceiptCoverage::class)->inspect($anchorRequest, collect([$payment]));
        $total = $coverage['payment_total_cents'];
        $date = $item->recibo_emitido_em->toDateString();
        if (! $coverage['bank_verified'] || ! $coverage['proof_verified'] || ! $coverage['balance_verified']
            || $coverage['payment_reversed'] || $coverage['unallocated_cents'] !== 0
            || $total !== $this->cents($item->valor)
            || ! $payment->payment_date || $payment->payment_date->toDateString() > $date) {
            $this->invalid();
        }
        $plan = app(FiscalGroupedReceiptPlan::class)->build($coverage);
        // Classification is not approved by attaching an already issued PDF.
        // Every other inconsistency must be resolved first.
        if (array_diff($plan['issues'], ['fiscal_classification_needs_confirmation'])
            || Invoice::query()->where('numero_recibo', $item->numero_recibo)->exists()
            || FiscalDocumentRequest::withTrashed()->where('external_document_number', $item->numero_recibo)->exists()) {
            $this->invalid();
        }
        foreach ($allocations as $row) {
            $invoice = $invoices->get($row->invoice_id);
            $request = $requests->firstWhere('invoice_id', $row->invoice_id);
            $amount = $this->cents($row->amount);
            if ($invoice->user_id !== $item->user_id || $invoice->estado_pagamento !== 'pago'
                || $this->cents($invoice->valor_total) !== $amount || $this->cents($invoice->valor_pago) !== $amount
                || $this->cents($invoice->valor_em_aberto) !== 0 || $invoice->receipt_import_item_id
                || filled($invoice->numero_recibo) || filled($invoice->recibo_pdf_path) || $invoice->recibo_emitido_em
                || ($invoice->data_emissao && $invoice->data_emissao->toDateString() > $date)
                || PaymentAllocation::query()->confirmed()->where('invoice_id', $invoice->id)->whereKeyNot($row->id)->exists()
                || $request->trashed() || $request->status !== FiscalDocumentRequest::STATUS_PENDING
                || $request->handled_at || $request->provider !== 'wintouch'
                || $request->user_id !== $item->user_id || $request->customer_tax_number !== $item->extracted_nif
                || $this->cents($request->amount) !== $amount || (int) data_get($request->metadata, 'automatic_issue.attempts', 0) > 0
                || ($request->bank_statement_id && $request->bank_statement_id !== $payment->bank_statement_id)) {
                $this->invalid();
            }
        }

        return [
            'payment_id' => $payment->id, 'bank_statement_id' => $payment->bank_statement_id,
            'total_cents' => $total, 'invoice_ids' => $invoiceIds->all(),
            'request_ids' => $requests->modelKeys(), 'allocation_ids' => $allocations->modelKeys(),
            'credit_ids' => $credits->modelKeys(), 'credit_cents' => $coverage['credit_cents'],
            'lines' => $plan['lines'],
        ];
    }

    /** Called only by the authorised receipt commit, after PDF/hash/duplicate checks. */
    public function link(ReceiptImportItem $item, User $actor, bool $authorizeDelivery = false, ?string $externalDocumentId = null): void
    {
        if (! DB::transactionLevel()) {
            $this->invalid();
        }
        $preview = $this->preview($item, lock: true);
        if (! $preview || $preview !== data_get($item->metadata, 'paid_group')) {
            throw ValidationException::withMessages(['items' => 'A composição do pagamento mudou. Reveja o original antes de confirmar.']);
        }
        $payment = Payment::query()->findOrFail($preview['payment_id']);
        $date = $item->recibo_emitido_em->toDateString();
        $link = [
            'payment_id' => $payment->id, 'receipt_item_id' => $item->id,
            'total_cents' => $preview['total_cents'], 'actor_id' => $actor->id,
            'linked_at' => now()->toIso8601String(),
            'delivery_request_id' => $authorizeDelivery ? $preview['request_ids'][0] : null,
            'delivery_authorized_by' => $authorizeDelivery ? $actor->id : null,
        ];
        foreach (FiscalDocumentRequest::query()->whereIn('id', $preview['request_ids'])->orderBy('id')->get() as $request) {
            $this->requests->markIssued($request, [
                'external_document_number' => $item->numero_recibo, 'issued_at' => $date,
                'external_document_id' => $externalDocumentId,
            ], $actor->id, $externalDocumentId ? data_get($item->metadata, 'approval_token') : null);
            $request->refresh()->forceFill(['metadata' => array_merge((array) $request->metadata, [
                'grouped_receipt' => $link + ['delivery_requested' => $authorizeDelivery && $request->id === $link['delivery_request_id']],
                'receipt_archive' => ['state' => 'completed', 'receipt_item_id' => $item->id, 'archived_at' => now()->toIso8601String()],
            ])])->save();
            Invoice::query()->whereKey($request->invoice_id)->update([
                'receipt_import_item_id' => $item->id, 'recibo_pdf_path' => $item->storage_path,
            ]);
        }
        // Link existing reconciliation projections only; never create another
        // bank transaction allocation for money already settled.
        $bankRows = BankTransactionAllocation::query()->whereIn('payment_allocation_id', $preview['allocation_ids'])
            ->where('status', BankTransactionAllocation::STATUS_CONFIRMED)->lockForUpdate()->get();
        foreach ($bankRows as $row) {
            if ($row->payment_id !== $payment->id || $row->bank_statement_id !== $payment->bank_statement_id || $row->receipt_import_item_id) {
                $this->invalid();
            }
            $row->update(['receipt_import_item_id' => $item->id]);
        }
        $payment->forceFill(['metadata' => array_merge((array) $payment->metadata, [
            'receipt_import_item_id' => $item->id,
            'grouped_fiscal_receipt' => $link + [
                'request_ids' => $preview['request_ids'], 'allocation_ids' => $preview['allocation_ids'],
                'credit_ids' => $preview['credit_ids'], 'credit_cents' => $preview['credit_cents'],
            ],
        ])])->save();
        $item->forceFill([
            'status' => ReceiptImportItem::STATUS_IMPORTED, 'committed_at' => now(),
            'bank_statement_id' => $payment->bank_statement_id,
            'metadata' => array_merge((array) $item->metadata, [
                'invoice_ids' => $preview['invoice_ids'], 'actor_id' => $actor->id,
                'payment_ids' => [$payment->id], 'payment_allocation_ids' => $preview['allocation_ids'],
                'fiscal_request_ids' => $preview['request_ids'], 'credit_ids' => $preview['credit_ids'],
            ]),
        ])->save();
    }

    private function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['items' => 'O original não corresponde inequivocamente a um pagamento único e todas as suas obrigações.']);
    }
}
