<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\AccountCredit;
use App\Models\BankStatement;
use App\Models\FiscalDocumentRequest;
use App\Models\FinancialEntry;
use App\Models\Movement;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Approve the exact composition of one bank receipt, never issue a document. */
final class FiscalGroupedReceiptApprovalService
{
    public function __construct(private readonly FiscalDocumentIssuePreflightService $preflight) {}

    public function preview(FiscalDocumentRequest $request): ?array
    {
        $plan = $this->preflight->groupedReceiptPreview($request);
        if (! $plan) {
            return null;
        }
        $payment = Payment::query()->confirmed()->find($plan['payment_id']);
        $facts = $payment ? $this->facts($request, $payment, $plan) : null;
        $token = $facts ? hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) : null;
        $approval = data_get($payment?->metadata, 'grouped_fiscal_approval');
        $issue = data_get($payment?->metadata, 'grouped_fiscal_issue', []);
        $reapproval = self::requiresReapproval($issue);

        return $plan + [
            'approval_eligible' => $token !== null,
            'approval_token' => $token,
            'approval_current' => ! $reapproval && $token !== null && $token === data_get($approval, 'token')
                && filled(data_get($approval, 'approved_by')) && filled(data_get($approval, 'approved_at')),
            'customer' => $facts['customer'] ?? null,
            'issue_state' => $issue['state'] ?? null,
            'issue_reapproval_required' => $reapproval,
            'issue_enabled' => config('fiscal.operation_mode') === 'provider_api'
                && (bool) config('fiscal.auto_grouped_receipt_enabled', false)
                && app()->bound(\App\Services\Financeiro\FiscalProvider\GroupedFiscalReceiptProvider::class),
        ];
    }

    public function approve(FiscalDocumentRequest $request, string $actorId, string $token): array
    {
        return DB::transaction(function () use ($request, $actorId, $token): array {
            $initial = $this->preflight->groupedReceiptPreview($request->fresh());
            $payment = Payment::query()->confirmed()->find($initial['payment_id'] ?? null);
            if (! $payment || ! $payment->bank_statement_id) {
                $this->invalid();
            }
            $payment = $this->lockPayment($payment);

            $preview = $this->preview($request->fresh());
            if (! $preview || $preview['payment_id'] !== $payment->id || ! $preview['approval_eligible']
                || ! hash_equals($preview['approval_token'], $token)) {
                $this->invalid();
            }
            $issue = data_get($payment->metadata, 'grouped_fiscal_issue', []);
            $reapproval = self::requiresReapproval($issue);
            if ((($issue['state'] ?? null) === 'needs_review' && ! $reapproval)
                || (filled($issue['token'] ?? null) && $issue['token'] !== $token)) {
                $this->invalid();
            }
            if (! $preview['approval_current']) {
                $metadata = (array) $payment->metadata;
                $newApproval = [
                    'token' => $token,
                    'approved_by' => $actorId,
                    'approved_at' => now()->toIso8601String(),
                ];
                if ($reapproval) {
                    $newApproval['reapproved_after'] = [
                        'previous_token' => data_get($metadata, 'grouped_fiscal_approval.token'),
                        'previous_approved_by' => data_get($metadata, 'grouped_fiscal_approval.approved_by'),
                        'previous_approved_at' => data_get($metadata, 'grouped_fiscal_approval.approved_at'),
                        'review_requested_at' => $issue['review_requested_at'] ?? null,
                    ];
                    unset($metadata['grouped_fiscal_issue']);
                }
                $metadata['grouped_fiscal_approval'] = $newApproval;
                $payment->forceFill(['metadata' => $metadata])->save();
            }

            return $this->preview($request->fresh());
        }, 3);
    }

    /** Only a pre-submission interruption can be cleared by a new approval. */
    private static function requiresReapproval(array $issue): bool
    {
        return ($issue['state'] ?? null) === 'needs_review'
            && ($issue['reason'] ?? null) === 'approval_changed_before_submission'
            && ($issue['attempts'] ?? null) === 0
            && blank($issue['key'] ?? null) && blank($issue['token'] ?? null) && blank($issue['fingerprint'] ?? null);
    }

    /** Shared lock order for approving and recording the provider original. */
    public function lockPayment(Payment $payment): Payment
    {
        if (! DB::transactionLevel() || ! $payment->bank_statement_id) {
            $this->invalid();
        }
        BankStatement::query()->whereKey($payment->bank_statement_id)->lockForUpdate()->first();
        $payment = Payment::query()->confirmed()->lockForUpdate()->findOrFail($payment->id);
        $allocations = PaymentAllocation::withTrashed()->where('payment_id', $payment->id)->orderBy('id')->lockForUpdate()->get();
        AccountCredit::withTrashed()->where('payment_id', $payment->id)->orderBy('id')->lockForUpdate()->get();
        $invoiceIds = $allocations->pluck('invoice_id')->filter()->unique();
        $entryIds = $allocations->pluck('financial_entry_id')->filter()->unique();
        $entries = FinancialEntry::query()->whereIn('id', $entryIds)->orderBy('id')->lockForUpdate()->get();
        Movement::query()->whereIn('id', $entries->where('origem_tipo', 'movement')->pluck('origem_id'))
            ->orderBy('id')->lockForUpdate()->get();
        Invoice::query()->whereIn('id', $invoiceIds)->orderBy('id')->lockForUpdate()->get();
        FiscalDocumentRequest::withTrashed()
            ->where(fn ($query) => $query->whereIn('invoice_id', $invoiceIds)->orWhereIn('financial_entry_id', $entryIds))
            ->orderBy('id')->lockForUpdate()->get();

        return $payment;
    }

    private function facts(FiscalDocumentRequest $request, Payment $payment, array $plan): ?array
    {
        if (array_diff($plan['issues'], ['fiscal_classification_needs_confirmation'])
            || ! $payment->bank_statement_id || ! $payment->payment_date || ! $payment->user_id
            || filled(data_get($payment->metadata, 'receipt_import_item_id'))
            || filled(data_get($payment->metadata, 'grouped_fiscal_receipt.receipt_item_id'))) {
            return null;
        }
        // One fully paid individual group; an independent entry must be a
        // single canonical annual registration, with optional original overpayment credit.
        // Family splits still require a separately validated fiscal recipient.
        $allocations = PaymentAllocation::withTrashed()->where('payment_id', $payment->id)->orderBy('id')->get();
        $credits = AccountCredit::withTrashed()->where('payment_id', $payment->id)->orderBy('id')->get();
        $invoiceIds = $allocations->pluck('invoice_id')->filter()->unique();
        $entryIds = $allocations->pluck('financial_entry_id')->filter()->unique();
        if ($invoiceIds->isEmpty() || $entryIds->count() > 1
            || ($entryIds->isNotEmpty() && $payment->family_id)
            || $allocations->isEmpty() || $allocations->count() > 100
            || ($allocations->count() === 1 && $credits->isEmpty())
            || $invoiceIds->count() + $entryIds->count() !== $allocations->count()
            || $allocations->contains(fn ($row) => $row->trashed() || $row->status !== PaymentAllocation::STATUS_CONFIRMED
                || (bool) $row->invoice_id === (bool) $row->financial_entry_id || $this->cents($row->amount) <= 0)
            || $credits->contains(fn ($row) => $row->trashed() || $row->status === AccountCredit::STATUS_CANCELLED
                || $row->source !== AccountCredit::SOURCE_PAYMENT_OVERALLOCATION
                || $row->user_id !== $payment->user_id || $row->family_id !== $payment->family_id
                || $this->cents($row->amount) <= 0)) {
            return null;
        }
        $bank = BankStatement::query()->find($payment->bank_statement_id);
        $invoices = Invoice::query()->whereIn('id', $invoiceIds)->get()->keyBy('id');
        $entries = FinancialEntry::query()->whereIn('id', $entryIds)->get()->keyBy('id');
        $movements = Movement::query()->whereIn('id', $entries->where('origem_tipo', 'movement')->pluck('origem_id'))->get()->keyBy('id');
        $requests = FiscalDocumentRequest::withTrashed()
            ->where(fn ($query) => $query->whereIn('invoice_id', $invoiceIds)->orWhereIn('financial_entry_id', $entryIds))
            ->whereIn('document_type', ['receipt', 'invoice_receipt'])->orderBy('id')->get();
        if (! $bank || ! $bank->data_movimento || $invoices->count() !== $invoiceIds->count()
            || $entries->count() !== $entryIds->count() || $requests->count() !== $allocations->count()
            || $requests->unique(fn ($row) => $row->invoice_id ? 'invoice:'.$row->invoice_id : 'entry:'.$row->financial_entry_id)->count() !== $requests->count()
            || ($entryIds->isNotEmpty() && $requests->contains(fn ($row) => (bool) $row->invoice_id === (bool) $row->financial_entry_id))
            || ! $requests->contains('id', $request->id)) {
            return null;
        }
        $identity = null;
        $requestFacts = [];
        foreach ($allocations as $row) {
            $fiscal = $row->invoice_id ? $requests->firstWhere('invoice_id', $row->invoice_id)
                : $requests->firstWhere('financial_entry_id', $row->financial_entry_id);
            $amount = $this->cents($row->amount);
            if (! $fiscal || $fiscal->user_id !== $payment->user_id
                || $fiscal->trashed() || $fiscal->status !== FiscalDocumentRequest::STATUS_PENDING || $fiscal->handled_at
                || $fiscal->provider !== 'wintouch' || $this->cents($fiscal->amount) !== $amount
                || ($fiscal->bank_statement_id && $fiscal->bank_statement_id !== $bank->id)
                || (int) data_get($fiscal->metadata, 'automatic_issue.attempts', 0) > 0) {
                return null;
            }
            $registration = null;
            if ($row->invoice_id) {
                $invoice = $invoices->get($row->invoice_id);
                if (! $invoice || $invoice->user_id !== $payment->user_id
                    || $invoice->estado_pagamento !== 'pago' || $this->cents($invoice->valor_total) !== $amount
                    || $this->cents($invoice->valor_pago) !== $amount || $this->cents($invoice->valor_em_aberto) !== 0
                    || $invoice->receipt_import_item_id || filled($invoice->numero_recibo) || filled($invoice->recibo_pdf_path) || $invoice->recibo_emitido_em
                    || PaymentAllocation::query()->confirmed()->where('invoice_id', $invoice->id)->whereKeyNot($row->id)->exists()) {
                    return null;
                }
            } else {
                $entry = $entries->get($row->financial_entry_id);
                $movement = $movements->get($entry?->origem_id);
                $registration = app(PaidReceiptGroupLinkService::class)->registrationFacts(
                    $payment, $row, $fiscal, $entry, $movement, $payment->user_id, now()->toDateString());
                if (! $registration) {
                    return null;
                }
                $registration += ['origin_invoice_id' => $movement->origem_id, 'issue_date' => $movement->data_emissao->toDateString()];
            }
            $customer = $this->preflight->creditReviewSnapshot($fiscal)['provider_payload_preview']['customer'];
            if (blank($fiscal->customer_name) || blank($fiscal->customer_tax_number)
                || blank($customer['name']) || blank($customer['tax_number'])
                || ($identity !== null && $identity !== $customer)) {
                return null;
            }
            $identity = $customer;
            $requestFacts[] = [
                'request_id' => $fiscal->id, 'invoice_id' => $row->invoice_id,
                'document_type' => $fiscal->document_type, 'amount_cents' => $amount,
            ] + ($registration ? ['registration' => $registration] : []);
        }

        return [
            'plan' => $plan,
            'customer' => $identity,
            'payment_id' => $payment->id, 'bank_id' => $bank->id,
            'bank_date' => $bank->data_movimento->toDateString(),
            'bank_account' => $bank->conta, 'bank_reference' => $bank->referencia,
            'payment_date' => $payment->payment_date->toDateString(),
            'user_id' => $payment->user_id, 'family_id' => $payment->family_id,
            'requests' => $requestFacts,
        ];
    }

    private function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages([
            'payment_receipt_preview' => 'A composição ou os dados fiscais mudaram, ou o pagamento ainda não é elegível. Reveja a proposta.',
        ]);
    }
}
