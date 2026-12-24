<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\FiscalDocumentRequest;
use Illuminate\Support\Str;

/**
 * One draft per canonical Payment. It is not a provider payload and cannot
 * authorise issuance: shared document recording/archive is a separate step.
 */
final class FiscalGroupedReceiptPlan
{
    public function build(array $coverage): array
    {
        $allocations = collect($coverage['allocations']);
        $invoiceIds = $allocations->pluck('invoice_id')->filter()->unique()->values();
        $entryIds = $allocations->pluck('financial_entry_id')->filter()->unique()->values();
        $requests = FiscalDocumentRequest::withTrashed()
            ->whereIn('document_type', ['receipt', 'invoice_receipt'])
            ->where(fn ($query) => $query->whereIn('invoice_id', $invoiceIds)->orWhereIn('financial_entry_id', $entryIds))
            ->orderBy('id')->get();

        $issues = [];
        if (! $coverage['balance_verified']) {
            $issues[] = 'payment_distribution_mismatch';
        }
        if (! $coverage['bank_verified'] || ! $coverage['proof_verified']) {
            $issues[] = 'payment_evidence_needs_review';
        }
        if ($coverage['payment_reversed']) {
            $issues[] = 'payment_reversed';
        }
        if ($coverage['unallocated_cents'] > 0) {
            $issues[] = 'undistributed_amount';
        }

        $lines = [];
        $linkedRequests = collect();
        foreach ($allocations as $allocation) {
            $type = $this->type($allocation['type']);
            $verified = $allocation['source_verified'] ?? true;
            if (! $verified) {
                $issues[] = 'obligation_allocation_needs_review';
            }
            $candidates = $requests->filter(fn ($row) =>
                ($allocation['invoice_id'] && $row->invoice_id === $allocation['invoice_id'])
                || ($allocation['financial_entry_id'] && $row->financial_entry_id === $allocation['financial_entry_id']));
            if ($allocation['existing_document'] || $candidates->contains(fn ($row) =>
                $row->status === FiscalDocumentRequest::STATUS_ISSUED || filled($row->external_document_number)
                || filled($row->external_document_id) || $row->issued_at !== null)) {
                $issues[] = 'already_documented_obligation';
            }
            $pending = $candidates->filter(fn ($row) => ! $row->trashed()
                && in_array($row->status, [FiscalDocumentRequest::STATUS_PENDING, FiscalDocumentRequest::STATUS_IN_PROGRESS], true));
            if ($pending->count() !== 1) {
                $issues[] = 'fiscal_request_missing_or_ambiguous';
            }
            $request = $pending->count() === 1 ? $pending->first() : null;
            if ($request) {
                $linkedRequests->push($request);
                if ((int) round((float) $request->amount * 100) !== (int) $allocation['amount_cents']
                    || ($allocation['invoice_id'] && $allocation['financial_entry_id'])) {
                    $issues[] = 'obligation_allocation_needs_review';
                }
            }

            $lines[] = [
                'kind' => $type,
                'description' => $request?->description ?: $allocation['description'],
                'amount_cents' => $allocation['amount_cents'],
                'requested_article' => $verified ? $this->requestedArticle($type) : null,
                'classification_needs_confirmation' => ! $verified || ! in_array($type, ['monthly_fee', 'registration'], true),
                'allocation_id' => $allocation['allocation_id'],
                'invoice_id' => $allocation['invoice_id'],
                'financial_entry_id' => $allocation['financial_entry_id'],
                'fiscal_request_id' => $request?->id,
                'credit_id' => null,
            ];
        }
        foreach ($coverage['credits'] as $credit) {
            // Document the original cash inflow; spending the credit does not
            // change this amount or create a new receipt of money.
            $lines[] = [
                'kind' => 'credit', 'description' => 'Crédito constituído',
                'amount_cents' => $credit['amount_cents'],
                'requested_article' => 'Donativo',
                'classification_needs_confirmation' => true,
                'allocation_id' => null, 'invoice_id' => null, 'financial_entry_id' => null,
                'fiscal_request_id' => null, 'credit_id' => $credit['id'],
            ];
        }
        if ($coverage['unallocated_cents'] > 0) {
            $lines[] = [
                'kind' => 'undistributed', 'description' => 'Montante por distribuir',
                'amount_cents' => $coverage['unallocated_cents'],
                'requested_article' => null, 'classification_needs_confirmation' => true,
                'allocation_id' => null, 'invoice_id' => null, 'financial_entry_id' => null,
                'fiscal_request_id' => null, 'credit_id' => null,
            ];
        }
        if (collect($lines)->contains('classification_needs_confirmation', true)) {
            $issues[] = 'fiscal_classification_needs_confirmation';
        }
        if ($linkedRequests->count() !== $linkedRequests->unique('id')->count()
            || $linkedRequests->contains(fn ($row) => blank($row->customer_tax_number) || blank($row->customer_name))
            || $linkedRequests->pluck('customer_tax_number')->unique()->count() !== 1
            || $linkedRequests->pluck('provider')->unique()->count() !== 1
            || $linkedRequests->pluck('document_type')->unique()->count() !== 1) {
            $issues[] = 'fiscal_recipient_or_document_needs_review';
        }
        $total = array_sum(array_column($lines, 'amount_cents'));
        if ($total !== $coverage['payment_total_cents'] || collect($lines)->contains(fn ($line) => $line['amount_cents'] <= 0)) {
            $issues[] = 'payment_distribution_mismatch';
        }

        return [
            'payment_id' => $coverage['payment_id'],
            'total_received_cents' => $coverage['payment_total_cents'],
            'bank_total_cents' => $coverage['bank_total_cents'],
            'proof_total_cents' => $coverage['proof_total_cents'],
            'lines_total_cents' => $total,
            'lines' => $lines,
            'needs_review' => $issues !== [],
            'issues' => array_values(array_unique($issues)),
            'safe_to_issue' => false,
        ];
    }

    private function type(?string $type): string
    {
        return match (Str::ascii(Str::lower(trim((string) $type)))) {
            'mensalidade' => 'monthly_fee',
            'inscricao', 'inscricao_anual' => 'registration',
            'material' => 'material',
            'donativo', 'donativos' => 'donation',
            default => 'other',
        };
    }

    private function requestedArticle(string $type): ?string
    {
        return match ($type) {
            'monthly_fee' => 'Mensalidade',
            'registration' => 'Inscrição',
            'material', 'donation', 'other' => 'Donativo',
            default => null,
        };
    }
}
