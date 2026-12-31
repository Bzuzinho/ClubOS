<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\AccountCredit;
use App\Models\BankStatement;
use App\Models\BankTransactionAllocation;
use App\Models\Familia;
use App\Models\FinancialEntry;
use App\Models\FiscalDocumentRequest;
use App\Models\Invoice;
use App\Models\Movement;
use App\Models\MovementDocument;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ReceiptImportItem;
use App\Models\User;
use App\Services\Members\MemberFiscalDataResolver;
use Illuminate\Support\Collection;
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
        $entryIds = $allocations->pluck('financial_entry_id')->filter()->unique()->sort()->values();
        $entryQuery = FinancialEntry::query()->whereIn('id', $entryIds)->orderBy('id');
        $entries = ($lock ? $entryQuery->lockForUpdate() : $entryQuery)->get()->keyBy('id');
        $movementIds = $entries->where('origem_tipo', 'movement')->pluck('origem_id')->filter()->unique();
        $movementQuery = Movement::query()->whereIn('id', $movementIds)->orderBy('id');
        $movements = ($lock ? $movementQuery->lockForUpdate() : $movementQuery)->get()->keyBy('id');
        $requestQuery = FiscalDocumentRequest::withTrashed()
            ->where(fn ($query) => $query->whereIn('invoice_id', $invoiceIds)->orWhereIn('financial_entry_id', $entryIds))
            ->whereIn('document_type', ['receipt', 'invoice_receipt'])->orderBy('id');
        $invoices = ($lock ? $invoiceQuery->lockForUpdate() : $invoiceQuery)->get()->keyBy('id');
        $requests = ($lock ? $requestQuery->lockForUpdate() : $requestQuery)->get();
        $anchorRequest = $requests->firstWhere('invoice_id', $anchor);
        $ownerIds = $invoices->pluck('user_id')->filter()->unique()->sort()->values()->all();
        $familyScope = null;
        if (count($ownerIds) > 1) {
            // A historical original can cover a settled family payment only
            // when the registered responsible is also its fiscal recipient.
            // Provider issuance across members remains guarded.
            if (! $payment->family_id || $entryIds->isNotEmpty() || $credits->isNotEmpty()
                || filled(data_get($item->metadata, 'approval_token'))
                || $invoices->get($anchor)?->user_id !== $item->user_id) {
                $this->invalid();
            }
            $familyScope = $this->familyFacts($payment, $item, $requests, $ownerIds, $lock);
            if (! $familyScope) {
                $this->invalid();
            }
        }

        if (! $anchorRequest || ! $item->recibo_emitido_em || $item->recibo_emitido_em->isFuture()
            || blank($item->numero_recibo) || mb_strlen($item->numero_recibo) > 100 || blank($item->extracted_nif)
            || (! $familyScope && $payment->user_id !== $item->user_id) || filled(data_get($payment->metadata, 'receipt_import_item_id'))
            || filled(data_get($payment->metadata, 'grouped_fiscal_receipt.receipt_item_id'))
            || $invoiceIds->count() + $entryIds->count() !== $allocations->count() || $invoices->count() !== $invoiceIds->count()
            || $entries->count() !== $entryIds->count() || $entryIds->count() > 1
            || ($entryIds->isNotEmpty() && $payment->family_id)
            || $requests->count() !== $allocations->count()
            || $requests->unique(fn ($row) => $row->invoice_id ? 'invoice:'.$row->invoice_id : 'entry:'.$row->financial_entry_id)->count() !== $requests->count()
            || ($entryIds->isNotEmpty() && $requests->contains(fn ($row) => (bool) $row->invoice_id === (bool) $row->financial_entry_id))
            || $allocations->contains(fn ($row) => (bool) $row->invoice_id === (bool) $row->financial_entry_id || $this->cents($row->amount) <= 0)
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
            || ($entryIds->isNotEmpty() && Movement::query()->where('numero_recibo', $item->numero_recibo)->exists())
            || FiscalDocumentRequest::withTrashed()->where('external_document_number', $item->numero_recibo)->exists()) {
            $this->invalid();
        }
        $registration = null;
        foreach ($allocations as $row) {
            $request = $row->invoice_id ? $requests->firstWhere('invoice_id', $row->invoice_id)
                : $requests->firstWhere('financial_entry_id', $row->financial_entry_id);
            $amount = $this->cents($row->amount);
            if (! $request || $request->trashed() || $request->status !== FiscalDocumentRequest::STATUS_PENDING
                || $request->handled_at || $request->provider !== 'wintouch'
                || $request->user_id !== ($familyScope ? $invoices->get($row->invoice_id)?->user_id : $item->user_id)
                || $request->customer_tax_number !== $item->extracted_nif
                || $this->cents($request->amount) !== $amount || (int) data_get($request->metadata, 'automatic_issue.attempts', 0) > 0
                || ($entryIds->isNotEmpty() && filled(data_get($request->metadata, 'grouped_issue.token'))
                    && (data_get($request->metadata, 'grouped_issue.token') !== data_get($item->metadata, 'approval_token')
                        || data_get($request->metadata, 'grouped_issue.payment_id') !== $payment->id
                        || data_get($payment->metadata, 'grouped_fiscal_approval.token') !== data_get($item->metadata, 'approval_token')))
                || ($request->bank_statement_id && $request->bank_statement_id !== $payment->bank_statement_id)) {
                $this->invalid();
            }
            if ($row->invoice_id) {
                $invoice = $invoices->get($row->invoice_id);
                if (! in_array($invoice->user_id, $familyScope ? $familyScope['owner_ids'] : [$item->user_id], true)
                    || $invoice->estado_pagamento !== 'pago'
                    || $this->cents($invoice->valor_total) !== $amount || $this->cents($invoice->valor_pago) !== $amount
                    || $this->cents($invoice->valor_em_aberto) !== 0 || $invoice->receipt_import_item_id
                    || filled($invoice->numero_recibo) || filled($invoice->recibo_pdf_path) || $invoice->recibo_emitido_em
                    || ($invoice->data_emissao && $invoice->data_emissao->toDateString() > $date)
                    || PaymentAllocation::query()->confirmed()->where('invoice_id', $invoice->id)->whereKeyNot($row->id)->exists()) {
                    $this->invalid();
                }

                continue;
            }

            $entry = $entries->get($row->financial_entry_id);
            $registration = $this->registrationFacts($payment, $row, $request, $entry,
                $movements->get($entry?->origem_id), $item->user_id, $date);
            if (! $registration) {
                $this->invalid();
            }
        }

        return [
            'payment_id' => $payment->id, 'bank_statement_id' => $payment->bank_statement_id,
            'total_cents' => $total, 'invoice_ids' => $invoiceIds->all(),
            'request_ids' => $requests->modelKeys(), 'allocation_ids' => $allocations->modelKeys(),
            'credit_ids' => $credits->modelKeys(), 'credit_cents' => $coverage['credit_cents'],
            'lines' => $plan['lines'],
        ] + ($registration ? ['registration' => $registration, 'delivery_eligible' => true] : [])
            + ($familyScope ? ['family_scope' => $familyScope, 'delivery_eligible' => true] : []);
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
        $registration = $preview['registration'] ?? null;
        $familyScope = $preview['family_scope'] ?? null;
        if ($familyScope && $externalDocumentId) {
            $this->invalid();
        }
        if ($registration && $externalDocumentId && blank(data_get($item->metadata, 'approval_token'))) {
            $this->invalid();
        }
        $payment = Payment::query()->findOrFail($preview['payment_id']);
        $date = $item->recibo_emitido_em->toDateString();
        $link = [
            'payment_id' => $payment->id, 'receipt_item_id' => $item->id,
            'total_cents' => $preview['total_cents'], 'actor_id' => $actor->id,
            'linked_at' => now()->toIso8601String(),
            'delivery_request_id' => $authorizeDelivery ? FiscalDocumentRequest::query()
                ->whereIn('id', $preview['request_ids'])->whereNotNull('invoice_id')->orderBy('id')->firstOrFail()->id : null,
            'delivery_authorized_by' => $authorizeDelivery ? $actor->id : null,
            'delivery_authorization_source' => $authorizeDelivery ? ($externalDocumentId ? 'provider_policy' : 'import_confirmation') : null,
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
            if ($request->invoice_id) {
                Invoice::query()->whereKey($request->invoice_id)->update([
                    'receipt_import_item_id' => $item->id,
                    // A family original must not be copied to individual athlete download paths.
                    'recibo_pdf_path' => $familyScope ? null : $item->storage_path,
                ]);
            } else {
                $movement = Movement::query()->findOrFail($registration['movement_id']);
                $movement->forceFill(['numero_recibo' => $item->numero_recibo])->save();
                // Store only a reference to the shared private original. A
                // grouped receipt total must not be copied as the entry value.
                $document = new MovementDocument([
                    'source_type' => 'grouped_receipt', 'source_id' => $item->id,
                    'document_type' => $request->document_type, 'document_number' => $item->numero_recibo,
                    'original_filename' => $item->file_name, 'sha256_hash' => $item->file_hash,
                    'mime_type' => 'application/pdf', 'issue_date' => $date, 'status' => 'valid',
                    'validated_at' => now(), 'validated_by' => $actor->id,
                    'notes' => 'Original agrupado. O montante integral encontra-se no recibo; a alocação está na conciliação.',
                ]);
                app(MovementDocumentControlService::class)->attachDocumentToMovement($document, $movement);
            }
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
            ] + ($registration ? ['registration' => $registration] : [])
                + ($familyScope ? ['family_scope' => $familyScope] : []),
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

    /** Shared canonical registration validation for approval and original linking. */
    public function registrationFacts(Payment $payment, PaymentAllocation $row, FiscalDocumentRequest $request, ?FinancialEntry $entry, ?Movement $movement, string $ownerId, string $date): ?array
    {
        $amount = $this->cents($row->amount);
        if (! $entry || ! $movement || $entry->origem_tipo !== 'movement' || $entry->tipo !== 'receita' || $entry->fatura_id
            || $entry->user_id !== $ownerId || $entry->estado !== 'pago'
            || $entry->payment_id !== $payment->id || $entry->bank_statement_id !== $payment->bank_statement_id
            || $entry->fiscal_document_request_id !== $request->id || filled($entry->documento_original)
            || $this->cents($entry->valor) !== $amount || $this->cents($entry->valor_pago) !== $amount
            || $this->cents($entry->valor_em_aberto) !== 0
            || $movement->user_id !== $ownerId || $movement->supplier_id
            || $movement->tipo !== 'inscricao' || $movement->origem_tipo !== 'season_registration'
            || $movement->classificacao !== 'receita' || $movement->estado_pagamento !== 'pago'
            || $movement->estado_conciliacao !== 'conciliado' || $this->cents($movement->valor_total) !== $amount
            || ! $movement->data_emissao || $movement->data_emissao->toDateString() > $date
            || filled($movement->numero_recibo) || filled($movement->documento_original)
            || ! Invoice::query()->whereKey($movement->origem_id)->where('user_id', $ownerId)->where('tipo', 'mensalidade')->exists()
            || $movement->financialEntries()->whereKeyNot($entry->id)->exists()
            || $movement->documents()->whereIn('document_type', ['invoice', 'receipt', 'invoice_receipt'])->exists()
            || PaymentAllocation::query()->confirmed()->where('financial_entry_id', $entry->id)->whereKeyNot($row->id)->exists()) {
            return null;
        }

        return [
            'movement_id' => $movement->id, 'financial_entry_id' => $entry->id,
            'request_id' => $request->id, 'amount_cents' => $amount,
        ];
    }

    /** Same fiscal scope at preview, archive and delivery; no family or contact inference. */
    public function familyFacts(Payment $payment, ReceiptImportItem $item, Collection $requests, array $ownerIds, bool $lock = false): ?array
    {
        if (! $payment->family_id || ! $item->user_id || count($ownerIds) < 2
            || $requests->firstWhere('invoice_id', $item->invoice_id)?->user_id !== $item->user_id) {
            return null;
        }
        $familyQuery = Familia::query()->whereKey($payment->family_id)->where('ativo', true);
        $family = ($lock ? $familyQuery->lockForUpdate() : $familyQuery)->first();
        if (! $family) {
            return null;
        }
        $members = $lock ? ReceiptFamilyScope::owners($item->user_id, $family->id)
            : $family->memberships()->pluck('user_id')->all();
        $responsibleQuery = User::query()->whereKey($family->responsavel_user_id);
        $responsible = ($lock ? $responsibleQuery->lockForUpdate() : $responsibleQuery)->first();
        $identity = $responsible ? app(MemberFiscalDataResolver::class)->resolve($responsible) : null;
        if (! $responsible || ! in_array($responsible->id, $members, true)
            || ! in_array($item->user_id, $members, true)
            || ($payment->user_id && ! in_array($payment->user_id, $members, true))
            || array_diff($ownerIds, $members)
            || blank($identity['nif'] ?? null) || blank($identity['nome'] ?? null)
            || $identity['nif'] !== $item->extracted_nif
            || $requests->contains(fn ($row) => $row->customer_tax_number !== $identity['nif']
                || $row->customer_name !== $identity['nome'])) {
            return null;
        }

        return [
            'family_id' => $family->id, 'responsible_id' => $responsible->id,
            'owner_ids' => $ownerIds,
            'recipient_fingerprint' => hash('sha256', json_encode([$identity['nif'], $identity['nome']], JSON_THROW_ON_ERROR)),
        ];
    }

    public function matchesArchivedGroupedObligation(FiscalDocumentRequest $request, ReceiptImportItem $item, array $group, string $path): bool
    {
        if ($request->invoice_id) {
            return $request->invoice?->receipt_import_item_id === $item->id
                && $request->invoice?->recibo_pdf_path === (isset($group['family_scope']) ? null : $path);
        }

        $registration = $group['registration'] ?? [];
        if (($registration['request_id'] ?? null) !== $request->id
            || ($registration['financial_entry_id'] ?? null) !== $request->financial_entry_id
            || ! $request->financial_entry_id || $request->financialEntry?->origem_tipo !== 'movement'
            || $request->financialEntry?->origem_id !== ($registration['movement_id'] ?? null)) {
            return false;
        }
        $movement = Movement::query()->find($registration['movement_id']);
        return $movement && $movement->numero_recibo === $item->numero_recibo
            && $movement->documents()->where('source_type', 'grouped_receipt')->where('source_id', $item->id)
                ->where('document_number', $item->numero_recibo)->where('sha256_hash', $item->file_hash)
                ->where('status', 'valid')->count() === 1;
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
