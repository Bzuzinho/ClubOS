<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\AccountCredit;
use App\Models\AccountCreditUsage;
use App\Models\BankStatement;
use App\Models\FiscalDocumentRequest;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentEmailEvidence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One explicit decision for a canonical automatic monthly credit payment.
 * Approval covers only the exact invoice receipt payloads displayed to the
 * operator. It never approves the credit itself as a receipt.
 */
final class FiscalCreditApprovalService
{
    public function __construct(private readonly FiscalDocumentIssuePreflightService $preflight) {}

    public function preview(FiscalDocumentRequest $request): array
    {
        $payment = $this->paymentForRequest($request);

        return $this->snapshot($payment, $request);
    }

    public function approve(FiscalDocumentRequest $request, string $actorId, string $token): array
    {
        return DB::transaction(function () use ($request, $actorId, $token): array {
            $payment = Payment::query()->lockForUpdate()->findOrFail($this->paymentForRequest($request)->id);
            $snapshot = $this->snapshot($payment, $request->fresh());
            if (! hash_equals($snapshot['token'], $token)) {
                $this->invalid('Os dados do pagamento ou dos documentos mudaram. Reveja a proposta antes de aprovar.');
            }
            $existing = data_get($payment->metadata, 'fiscal_credit_approval');
            if (data_get($existing, 'token') !== $token) {
                $payment->forceFill(['metadata' => array_merge((array) $payment->metadata, [
                    'fiscal_credit_approval' => [
                        'token' => $token,
                        'payment_fingerprint' => $snapshot['payment_fingerprint'],
                        'requests' => $snapshot['request_fingerprints'],
                        'approved_by' => $actorId,
                        'approved_at' => now()->toIso8601String(),
                    ],
                ])])->save();
            }

            return ['approved' => true, 'request_count' => count($snapshot['documents'])];
        }, 3);
    }

    /** Invoked by the existing credit guard, including the locked issuing path. */
    public function isApproved(FiscalDocumentRequest $request, Payment $payment): bool
    {
        $approval = data_get($payment->metadata, 'fiscal_credit_approval');
        $expected = data_get($approval, 'requests.'.$request->id);
        if (! is_string($expected) || ! filled(data_get($approval, 'approved_by'))
            || ! filled(data_get($approval, 'approved_at'))) {
            return false;
        }
        try {
            $payment = $payment->fresh();
            $facts = $this->paymentFacts($payment);
            $current = $this->requestFacts($request, $payment, $facts['allocations']);

            return hash_equals((string) data_get($approval, 'payment_fingerprint'), $this->fingerprint($facts))
                && hash_equals($expected, $this->fingerprint($current));
        } catch (ValidationException) {
            return false;
        }
    }

    public function hasCurrentApproval(FiscalDocumentRequest $request): bool
    {
        try {
            return $this->isApproved($request, $this->paymentForRequest($request));
        } catch (ValidationException) {
            return false;
        }
    }

    private function paymentForRequest(FiscalDocumentRequest $request): Payment
    {
        $ids = PaymentAllocation::query()->confirmed()->where('invoice_id', $request->invoice_id)
            ->whereNotNull('invoice_id')->pluck('payment_id')->unique()->values();
        $payment = $ids->count() === 1 ? Payment::query()->confirmed()->find($ids->first()) : null;
        if (! $payment || ! $payment->bank_statement_id
            || ($request->bank_statement_id && $request->bank_statement_id !== $payment->bank_statement_id)) {
            $this->invalid('Não foi identificado um único pagamento elegível para aprovação.');
        }

        return $payment;
    }

    private function paymentFacts(Payment $payment): array
    {
        if ($payment->status !== Payment::STATUS_CONFIRMED || ! $payment->bank_statement_id
            || data_get($payment->metadata, 'manual_credit_review') !== true
            || ! PaymentEmailEvidence::query()->whereKey(data_get($payment->metadata, 'payment_email_evidence_id'))
                ->where('settled_payment_id', $payment->id)->where('status', 'reconciled')->exists()
            || $payment->reversals()->exists() || $this->cents($payment->unallocated_amount) !== 0) {
            $this->invalid('O pagamento não corresponde a um excedente automático concluído.');
        }

        $bank = BankStatement::query()->find($payment->bank_statement_id);
        $credits = AccountCredit::withTrashed()->where('payment_id', $payment->id)->limit(2)->get();
        $credit = $credits->count() === 1 ? $credits->first() : null;
        $allocations = PaymentAllocation::withTrashed()->where('payment_id', $payment->id)->orderBy('id')->get();
        if (! $bank || ! $bank->conciliado || $this->cents($bank->valor) !== $this->cents($payment->amount)
            || $this->cents($bank->valor_por_conciliar) !== 0
            || $this->cents($bank->valor_conciliado) !== $this->cents($payment->amount)
            || Payment::query()->confirmed()->where('bank_statement_id', $bank->id)->whereKeyNot($payment->id)->exists()
            || ! $credit || $credit->trashed() || $credit->status === AccountCredit::STATUS_CANCELLED
            || $credit->source !== AccountCredit::SOURCE_PAYMENT_OVERALLOCATION || $this->cents($credit->amount) <= 0
            || $credit->user_id !== $payment->user_id || $credit->family_id !== $payment->family_id
            || (! $credit->user_id && ! $credit->family_id)
            || $allocations->isEmpty() || $allocations->count() > 100
            || $allocations->pluck('invoice_id')->unique()->count() !== $allocations->count()
            || $allocations->contains(fn ($allocation) => $allocation->trashed()
                || $allocation->status !== PaymentAllocation::STATUS_CONFIRMED
                || ! $allocation->invoice_id || $allocation->financial_entry_id || $this->cents($allocation->amount) <= 0)) {
            $this->invalid('A conciliação, o crédito ou a distribuição do pagamento não são inequívocos.');
        }
        $parts = $allocations->map(fn ($allocation) => [
            'id' => $allocation->id, 'invoice_id' => $allocation->invoice_id, 'amount_cents' => $this->cents($allocation->amount),
        ])->all();
        $allocated = array_sum(array_column($parts, 'amount_cents'));
        if ($allocated !== $this->cents($payment->allocated_amount)
            || $allocated + $this->cents($credit->amount) !== $this->cents($payment->amount)) {
            $this->invalid('O total pago não corresponde à distribuição e ao crédito.');
        }

        return [
            'payment_id' => $payment->id,
            'bank_id' => $bank->id,
            'bank_date' => $bank->data_movimento->toDateString(),
            'bank_account' => $bank->conta,
            'payment_date' => $payment->payment_date?->toDateString(),
            'user_id' => $payment->user_id,
            'family_id' => $payment->family_id,
            'paid_cents' => $this->cents($payment->amount),
            'allocated_cents' => $allocated,
            'credit_id' => $credit->id,
            // Credit usage does not change the original amount or approval.
            'credit_cents' => $this->cents($credit->amount),
            'allocations' => $parts,
        ];
    }

    private function requestFacts(FiscalDocumentRequest $request, Payment $payment, array $allocations): array
    {
        $allocation = collect($allocations)->firstWhere('invoice_id', $request->invoice_id);
        if (! $allocation || $request->status !== FiscalDocumentRequest::STATUS_PENDING
            || ! in_array($request->document_type, [FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT, FiscalDocumentRequest::DOCUMENT_TYPE_INVOICE_RECEIPT], true)
            || ($request->bank_statement_id && $request->bank_statement_id !== $payment->bank_statement_id)
            || $this->cents($request->amount) !== $allocation['amount_cents']
            || PaymentAllocation::query()->confirmed()->where('invoice_id', $request->invoice_id)->whereKeyNot($allocation['id'])->exists()
            || AccountCreditUsage::query()->applied()->where('invoice_id', $request->invoice_id)->exists()
            || FiscalDocumentRequest::query()->where('invoice_id', $request->invoice_id)->whereKeyNot($request->id)
                ->whereIn('document_type', [FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT, FiscalDocumentRequest::DOCUMENT_TYPE_INVOICE_RECEIPT])
                ->whereNotIn('status', [FiscalDocumentRequest::STATUS_CANCELLED, FiscalDocumentRequest::STATUS_NOT_APPLICABLE])->exists()) {
            $this->invalid('Existe um pedido fiscal que não corresponde integralmente à obrigação paga.');
        }
        $item = $this->preflight->creditReviewSnapshot($request);
        if (! data_get($item, 'readiness.ready')
            || data_get($item, 'payment_allocation.payment_id') !== $payment->id
            || data_get($item, 'payment_allocation.allocation_id') !== $allocation['id']
            || data_get($item, 'payment_allocation.bank_statement_id') !== $payment->bank_statement_id
            || data_get($item, 'invoice.tipo') !== 'mensalidade'
            || $this->cents(data_get($item, 'invoice.valor_total')) !== $allocation['amount_cents']
            || $this->cents(data_get($item, 'invoice.valor_pago')) !== $allocation['amount_cents']
            || blank(data_get($item, 'provider_payload_preview.customer.name'))
            || collect(data_get($item, 'provider_payload_preview.line_items', []))
                ->sum(fn ($line) => $this->cents($line['total'])) !== $allocation['amount_cents']) {
            $this->invalid('Corrija primeiro os dados fiscais ou financeiros dos documentos abrangidos.');
        }

        return [
            'request_id' => $request->id,
            'invoice' => $item['invoice'],
            'allocation' => $item['payment_allocation'],
            'payload' => $item['provider_payload_preview'],
        ];
    }

    private function snapshot(Payment $payment, FiscalDocumentRequest $request): array
    {
        $facts = $this->paymentFacts($payment);
        $requests = FiscalDocumentRequest::query()->whereIn('invoice_id', array_column($facts['allocations'], 'invoice_id'))
            ->whereIn('document_type', [FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT, FiscalDocumentRequest::DOCUMENT_TYPE_INVOICE_RECEIPT])
            ->whereNotIn('status', [FiscalDocumentRequest::STATUS_CANCELLED, FiscalDocumentRequest::STATUS_NOT_APPLICABLE])
            ->orderBy('id')->get();
        if ($requests->count() !== count($facts['allocations'])
            || $requests->pluck('invoice_id')->unique()->count() !== $requests->count()
            || ! $requests->contains('id', $request->id)) {
            $this->invalid('Os pedidos fiscais do pagamento não estão completos ou existem documentos concorrentes.');
        }

        $documents = [];
        $hashes = [];
        foreach ($requests as $row) {
            $current = $this->requestFacts($row, $payment, $facts['allocations']);
            $hashes[$row->id] = $this->fingerprint($current);
            $documents[] = [
                'customer' => $current['payload']['customer']['name'],
                'nif' => $current['payload']['customer']['tax_number'],
                'amount_cents' => $this->cents($row->amount),
                'description' => implode('; ', array_column($current['payload']['line_items'], 'description')),
            ];
        }
        $paymentHash = $this->fingerprint($facts);

        return [
            'paid_cents' => $facts['paid_cents'],
            'allocated_cents' => $facts['allocated_cents'],
            'credit_cents' => $facts['credit_cents'],
            'documents' => $documents,
            'payment_fingerprint' => $paymentHash,
            'request_fingerprints' => $hashes,
            'token' => $this->fingerprint([$paymentHash, $hashes]),
        ];
    }

    private function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private function fingerprint(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['credit_review' => $message]);
    }
}
