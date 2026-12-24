<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\AccountCredit;
use App\Models\BankStatement;
use App\Models\FiscalDocumentRequest;
use App\Models\Movement;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentEmailEvidence;
use Illuminate\Support\Collection;

/**
 * Read-only composition of the original receipt of funds, not of a single
 * obligation. Never turns a credit or a sale into a fiscal donation.
 */
final class FiscalPaymentReceiptCoverage
{
    public const REASON = 'payment_total_requires_grouped_fiscal_document';

    public function inspect(FiscalDocumentRequest $request, Collection $payments): array
    {
        $result = ['payment_id' => null, 'payment_total_cents' => null, 'bank_total_cents' => null,
            'bank_verified' => false, 'proof_verified' => false, 'balance_verified' => false,
            'payment_reversed' => false, 'credits' => [],
            'request_cents' => $this->cents($request->amount), 'proof_total_cents' => null, 'allocations' => [],
            'credit_cents' => 0, 'unallocated_cents' => 0, 'difference_cents' => null,
            'requires_review' => false, 'exact_bank_receipt' => false];
        if (! in_array($request->document_type, ['receipt', 'invoice_receipt'], true)) {
            return $result;
        }
        if ($payments->count() !== 1) {
            $result['requires_review'] = $payments->count() > 1 || filled($request->bank_statement_id);

            return $result;
        }

        $payment = $payments->first();
        $bank = $payment->bank_statement_id ? BankStatement::query()->find($payment->bank_statement_id) : null;
        $allocations = $payment->allocations()->confirmed()->with(['invoice', 'financialEntry'])->orderBy('id')->get();
        // Movement-based entries intentionally share a generic accounting
        // category. Resolve their original business type in one bounded query.
        $movementIds = $allocations->pluck('financialEntry')->filter()
            ->where('origem_tipo', 'movement')->pluck('origem_id')->filter()->unique();
        $movements = Movement::query()->whereIn('id', $movementIds)->get()->keyBy('id');
        $credits = $payment->credits()->where('status', '!=', AccountCredit::STATUS_CANCELLED)->get();
        $total = $this->cents($payment->amount);
        $bankTotal = $bank ? $this->cents($bank->valor) : null;
        $allocated = $allocations->sum(fn ($row) => $this->cents($row->amount));
        $credit = $credits->sum(fn ($row) => $this->cents($row->amount));
        $unallocated = $this->cents($payment->unallocated_amount);
        $evidenceId = data_get($payment->metadata, 'payment_email_evidence_id');
        $evidence = $evidenceId ? PaymentEmailEvidence::query()->find($evidenceId) : null;
        $proof = $evidence?->proof;
        $proofMatches = ! $evidenceId || ($evidence && $evidence->status === 'reconciled'
            && $evidence->settled_payment_id === $payment->id
            && $evidence->candidate_bank_statement_id === $bank?->id
            && ($proof['amount_cents'] ?? null) === $total);
        $bankMatches = (! $payment->bank_statement_id && ! $request->bank_statement_id) || ($bank && $bankTotal === $total
            && (! $request->bank_statement_id || $request->bank_statement_id === $bank->id));
        $only = $allocations->count() === 1 ? $allocations->first() : null;
        $bankVerified = $bankMatches && $bank && $bank->conciliado && $bank->conciliacao_status === 'reconciled'
            && $this->cents($bank->valor_conciliado) === $total
            && $bank->valor_por_conciliar !== null && $this->cents($bank->valor_por_conciliar) === 0
            && ! Payment::query()->confirmed()->where('bank_statement_id', $bank->id)->whereKeyNot($payment->id)->exists();
        $reversed = $payment->reversals()->exists();
        $result = array_merge($result, [
            'payment_id' => $payment->id,
            'payment_total_cents' => $total,
            'bank_verified' => $bankVerified,
            'proof_verified' => $proofMatches,
            'balance_verified' => $total > 0 && $allocated + $credit + $unallocated === $total
                && $allocated === $this->cents($payment->allocated_amount) && $unallocated >= 0,
            'payment_reversed' => $reversed,
            'bank_total_cents' => $bankTotal,
            'allocations' => $allocations->map(function (PaymentAllocation $row) use ($movements): array {
                $entry = $row->financialEntry;
                $movementId = data_get($row->metadata, 'movement_id');
                $fromMovement = ! $row->invoice_id && ($entry?->origem_tipo === 'movement' || filled($movementId));
                $movement = $fromMovement ? $movements->get($entry?->origem_id) : null;
                $verified = (! $row->financial_entry_id || $entry) && (! $fromMovement || ($movement
                    && $entry->origem_tipo === 'movement' && (! filled($movementId) || $movementId === $movement->id)
                    && $entry->tipo === 'receita' && $movement->classificacao === 'receita'
                    && $movement->user_id === $entry->user_id && $movement->supplier_id === null
                    && $this->cents($movement->valor_total) === $this->cents($entry->valor)
                    && filled($movement->tipo)
                    && ($movement->origem_tipo !== 'season_registration' || $movement->tipo === 'inscricao')));

                return [
                    'allocation_id' => $row->id,
                    'invoice_id' => $row->invoice_id, 'financial_entry_id' => $row->financial_entry_id,
                    'type' => $fromMovement
                        ? ($verified ? $movement->tipo : 'unknown')
                        : ($row->invoice?->tipo ?? $entry?->categoria ?? 'unknown'),
                    'source_verified' => $verified,
                    'description' => $row->invoice?->observacoes ?: ($entry?->descricao ?: ($row->invoice?->tipo ?? 'Obrigação')),
                    'existing_document' => ($row->invoice && (filled($row->invoice->numero_recibo)
                        || filled($row->invoice->recibo_pdf_path) || $row->invoice->receipt_import_item_id || $row->invoice->recibo_emitido_em))
                        || ($fromMovement && (filled($movement?->numero_recibo) || filled($movement?->documento_original)
                            || filled($entry?->documento_original))),
                    'amount_cents' => $this->cents($row->amount),
                ];
            })->all(),
            'credits' => $credits->sortBy('id')->values()->map(fn ($row) => [
                'id' => $row->id, 'amount_cents' => $this->cents($row->amount),
            ])->all(),
            'credit_cents' => $credit,
            'unallocated_cents' => $unallocated,
            'difference_cents' => ($bankTotal ?? $total) - $result['request_cents'],
            'proof_total_cents' => $proof['amount_cents'] ?? null,
            'requires_review' => $total <= 0 || ! $bankMatches || ! $proofMatches
                || $total !== $result['request_cents'] || $allocated + $credit + $unallocated !== $total
                || ! $only || $only->invoice_id !== $request->invoice_id
                || $only->financial_entry_id !== null || $credit !== 0 || $unallocated !== 0,
        ]);
        // The narrow automatic path is only for a fully settled, unique bank
        // movement and one currently paid monthly fee. All other cases need
        // a grouped document and an explicit fiscal classification.
        $result['exact_bank_receipt'] = ! $result['requires_review'] && $bankVerified
            && $this->cents($payment->allocated_amount) === $total
            && $only?->invoice?->tipo === 'mensalidade'
            && $only->invoice->user_id === $request->user_id
            && $request->user_id === $payment->user_id
            && $this->cents($only->invoice->valor_total) === $total
            && $this->cents($only->invoice->valor_pago) === $total
            && $this->cents($only->invoice->valor_em_aberto) === 0
            && ! $reversed
            && ! PaymentAllocation::query()->confirmed()->where('invoice_id', $request->invoice_id)->whereKeyNot($only->id)->exists()
            && ! FiscalDocumentRequest::query()->where('invoice_id', $request->invoice_id)
                ->whereIn('document_type', ['receipt', 'invoice_receipt'])->whereKeyNot($request->id)
                ->whereNotIn('status', ['cancelled', 'not_applicable'])->exists();

        return $result;
    }

    private function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }
}
