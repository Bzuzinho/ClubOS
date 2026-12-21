<?php

namespace App\Services\Financeiro;

use App\Models\BankStatement;
use App\Models\BankTransactionAllocation;
use App\Models\Invoice;
use App\Models\FiscalDocumentRequest;
use App\Models\Payment;
use Illuminate\Support\Facades\Storage;
use App\Models\ReceiptImportBatch;
use App\Models\ReceiptImportItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ReceiptCommitService
{
    public function __construct(
        private readonly FinancialSettlementService $financialSettlementService,
        private readonly ReconciliationAliasService $aliasService,
        private readonly PaidReceiptLinkService $paidLinks,
        private readonly BankDescriptionParser $descriptionParser,
    ) {
    }

    public function commitItems(ReceiptImportBatch $batch, array $itemIds, User $actor, array $linkIds = [], ?array $reviews = null, array $sendGroupIds = []): ReceiptImportBatch
    {
        return DB::transaction(function () use ($batch, $itemIds, $actor, $linkIds, $reviews, $sendGroupIds) {
            $batch = ReceiptImportBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $items = ReceiptImportItem::query()
                ->orderBy('id')
                ->where('batch_id', $batch->id)
                ->whereIn('id', $itemIds)
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty() || $items->count() !== count($itemIds)) {
                throw ValidationException::withMessages([
                    'items' => 'Selecione pelo menos um recibo para confirmar.',
                ]);
            }

            if (array_diff($sendGroupIds, $linkIds) || array_diff($sendGroupIds, $itemIds)) {
                throw ValidationException::withMessages(['items' => 'Autorize o envio apenas dos originais agrupados selecionados.']);
            }
            foreach ($items->whereIn('id', $sendGroupIds) as $item) {
                if (! data_get($item->metadata, 'paid_group')) {
                    throw ValidationException::withMessages(['items' => 'O envio selecionado não corresponde a um recibo agrupado.']);
                }
            }

            $items = $items->reject(fn ($item) => $item->status === ReceiptImportItem::STATUS_IMPORTED);
            if ($items->isEmpty()) {
                return $batch->fresh(['items.user', 'items.invoice', 'items.bankStatement']);
            }

            foreach ($items as $item) {
                if (($reviews !== null || !empty($item->metadata['amounts']) || !empty($item->metadata['family_id']) || !empty($item->metadata['paid_group']))
                    && ($reviews[$item->id] ?? null) !== $item->reviewHash()) {
                    throw ValidationException::withMessages(['items' => 'A distribuição foi alterada. Atualize e reveja os montantes antes de confirmar.']);
                }
                if (($item->metadata['link_paid'] ?? false) !== in_array($item->id, $linkIds, true)) {
                    throw ValidationException::withMessages(['items' => 'O modo de confirmação mudou. Atualize e reveja a seleção.']);
                }
                $this->commitItem($item, $actor, in_array($item->id, $sendGroupIds, true));
            }

            $batch->forceFill([
                'status' => ReceiptImportBatch::STATUS_COMMITTED,
                'imported_count' => ReceiptImportItem::query()
                    ->where('batch_id', $batch->id)
                    ->where('status', ReceiptImportItem::STATUS_IMPORTED)
                    ->count(),
                'committed_by' => $actor->id,
                'committed_at' => now(),
            ])->save();

            Log::info('Receipt import batch committed.', [
                'batch_id' => $batch->id,
                'item_ids' => $items->pluck('id')->all(),
                'actor_id' => $actor->id,
            ]);

            return $batch->fresh(['items.user', 'items.invoice', 'items.bankStatement']);
        }, 3);
    }

    private function commitItem(ReceiptImportItem $item, User $actor, bool $authorizeDelivery): void
    {
        if (!$item->invoice_id || (!($item->metadata['link_paid'] ?? false) && !$item->bank_statement_id) || !$item->user_id || blank($item->numero_recibo)) {
            throw ValidationException::withMessages(['items' => 'Indique titular, operações, recibo e movimento bancário.']);
        }

        if (in_array($item->status, [ReceiptImportItem::STATUS_DUPLICATE, ReceiptImportItem::STATUS_FAILED], true)) {
            throw ValidationException::withMessages([
                'items' => 'Não é possível confirmar um recibo duplicado ou com erro de extração.',
            ]);
        }

        $disk = Storage::disk('local');
        if (!$disk->exists($item->storage_path) || !hash_equals($item->file_hash, hash_file('sha256', $disk->path($item->storage_path)) ?: '')) {
            throw ValidationException::withMessages(['items' => 'PDF original indisponível ou alterado.']);
        }

        // Different batches can be confirmed concurrently against different bank lines.
        if (DB::getDriverName() === 'pgsql') {
            foreach (['number:'.$item->numero_recibo, 'hash:'.$item->file_hash] as $key) {
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['receipt:'.$key]);
            }
        }
        if (ReceiptImportItem::query()->where('status', ReceiptImportItem::STATUS_IMPORTED)
            ->where(fn ($query) => $query->where('file_hash', $item->file_hash)->orWhere('numero_recibo', $item->numero_recibo))->exists()) {
            throw ValidationException::withMessages(['items' => 'Este documento já foi importado.']);
        }

        if ($item->metadata['link_paid'] ?? false) {
            $this->paidLinks->link($item, $actor, $authorizeDelivery);

            return;
        }

        $bankStatement = BankStatement::query()->lockForUpdate()->findOrFail($item->bank_statement_id);
        if ($bankStatement->availableForReceipt() <= 0) {
            throw ValidationException::withMessages(['bank_statement_id' => 'O recibo exige um recebimento bancário ainda disponível.']);
        }

        $ids = $item->metadata['invoice_ids'] ?? [$item->invoice_id];
        $invoices = Invoice::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        if ($invoices->count() !== count($ids) || !in_array($item->invoice_id, $ids, true)
            || Invoice::query()->where('numero_recibo', $item->numero_recibo)->exists()
            || FiscalDocumentRequest::query()->where('external_document_number', $item->numero_recibo)->exists()
            || FiscalDocumentRequest::query()->whereIn('invoice_id', $ids)->where('status', '!=', FiscalDocumentRequest::STATUS_CANCELLED)->exists()) {
            throw ValidationException::withMessages(['items' => 'Verifique as operações, o número do recibo e os pedidos fiscais existentes.']);
        }

        $family = $item->metadata['family_id'] ?? null;
        $owners = ReceiptFamilyScope::owners($item->user_id, $family);
        $existing = Payment::query()->confirmed()->where('bank_statement_id', $bankStatement->id)->lockForUpdate()->get();
        if ($existing->count() > 1 || $existing->contains(fn ($payment) =>
            ($family && $payment->family_id !== $family)
            || ($payment->user_id && !in_array($payment->user_id, $owners, true)))) {
            throw ValidationException::withMessages(['family_id' => 'O pagamento deste movimento não corresponde ao agregado.']);
        }
        $rows = [];
        $outstanding = [];
        foreach ($invoices as $invoice) {
            if (!in_array($invoice->user_id, $owners, true) || filled($invoice->numero_recibo)
                || filled($invoice->recibo_pdf_path) || $invoice->recibo_emitido_em
                || !in_array($invoice->estado_pagamento, ['pendente', 'vencido', 'parcial'], true)) {
                throw ValidationException::withMessages(['items' => 'Operação indisponível ou de outro titular.']);
            }
            $open = $invoice->valor_em_aberto ?? $invoice->valor_total;
            $amount = $item->metadata['amounts'][$invoice->id] ?? $open;
            $remaining = (int) round((float) $open * 100) - (int) round((float) $amount * 100);
            if ($remaining < 0) {
                throw ValidationException::withMessages(['amounts' => 'O montante excede o saldo atual da operação.']);
            }
            if ($remaining > 0 && !$invoice->receipt_import_item_id && (float) $invoice->valor_pago > 0) {
                throw ValidationException::withMessages(['items' => 'Reveja os pagamentos anteriores antes de lançar outra parcela.']);
            }
            if ($invoice->receipt_import_item_id) {
                $prior = $invoice->bankTransactionAllocations()->where('status', 'confirmed')
                    ->whereNotNull('receipt_import_item_id')->lockForUpdate()->get();
                if ($invoice->estado_pagamento !== 'parcial'
                    || !$prior->contains('receipt_import_item_id', $invoice->receipt_import_item_id)
                    || round($prior->sum('valor_alocado') * 100) !== round((float) $invoice->valor_pago * 100)) {
                    throw ValidationException::withMessages(['items' => 'Reveja o histórico documental da operação parcial.']);
                }
            }
            $outstanding[$invoice->id] = $remaining;
            $rows[] = ['invoice_id' => $invoice->id, 'amount' => $amount];
        }
        $plan = ReceiptAllocationPlan::validate($rows, $item->valor, $bankStatement->availableForReceipt());

        // Mark the original before InvoiceObserver sees the transition to paid.
        foreach ($invoices as $invoice) {
            // A shared or instalment PDF belongs to its allocation, never to the full invoice.
            if ($family || $outstanding[$invoice->id] > 0 || $invoice->receipt_import_item_id || (float) $invoice->valor_pago > 0) {
                if (!$invoice->receipt_import_item_id) {
                    $invoice->forceFill(['receipt_import_item_id' => $item->id])->save();
                }
                continue;
            }
            $invoice->forceFill([
                'numero_recibo' => $item->numero_recibo,
                'recibo_emitido_em' => $item->recibo_emitido_em,
                'recibo_pdf_path' => $item->storage_path,
                'receipt_import_item_id' => $item->id,
            ])->save();
        }

        $payment = $this->financialSettlementService->settleInvoices(array_map(
            fn ($row) => $row + ['metadata' => ['receipt_import_item_id' => $item->id]], $plan
        ), [
            'bank_statement_id' => $bankStatement->id,
            'user_id' => $item->user_id,
            'family_id' => $family,
            'amount' => $item->valor,
            'payment_date' => optional($item->recibo_emitido_em)?->toDateString() ?? optional($bankStatement->data_movimento)?->toDateString() ?? now()->toDateString(),
            'method' => 'transferencia',
            'reference' => $item->numero_recibo,
            'description' => sprintf('Importacao recibo %s', $item->numero_recibo),
            'notes' => 'Importacao assistida de recibo antigo.',
            'source' => Payment::SOURCE_IMPORT,
            'created_by' => $actor->id,
            'map_rule' => 'receipt_import',
            'map_metadata' => [
                'receipt_import_item_id' => $item->id,
                'batch_id' => $item->batch_id,
            ],
            'metadata' => [
                'receipt_import_item_id' => $item->id,
                'batch_id' => $item->batch_id,
            ],
        ]);

        foreach ($invoices as $invoice) {
            $allocation = $payment->allocations->first(fn ($row) => $row->invoice_id === $invoice->id
                && ($row->metadata['receipt_import_item_id'] ?? null) === $item->id);
            if (!$allocation || $invoice->refresh()->estado_pagamento !== ($outstanding[$invoice->id] ? 'parcial' : 'pago')
                || (int) round((float) $invoice->valor_em_aberto * 100) !== $outstanding[$invoice->id]) {
                throw ValidationException::withMessages(['items' => 'Liquidação incompleta.']);
            }
            BankTransactionAllocation::query()->create([
                'bank_statement_id' => $bankStatement->id,
                'invoice_id' => $invoice->id,
                'user_id' => $invoice->user_id,
                'payment_id' => $payment->id,
                'payment_allocation_id' => $allocation->id,
                'receipt_import_item_id' => $item->id,
                'mapa_conciliacao_id' => $bankStatement->reconciliationMaps()->where('payment_allocation_id', $allocation->id)->value('id'),
                'valor_alocado' => $allocation->amount,
                'status' => 'confirmed',
                'origem' => 'importacao_recibos',
                'metadata' => ['numero_recibo' => $item->numero_recibo],
                'created_by' => $actor->id,
                'committed_by' => $actor->id,
                'committed_at' => now(),
            ]);
        }

        $item->forceFill([
            'status' => ReceiptImportItem::STATUS_IMPORTED,
            'metadata' => array_merge($item->metadata ?? [], [
                'allocations' => $plan,
                'owners' => $invoices->pluck('user_id', 'id')->all(),
                'actor_id' => $actor->id,
            ]),
            'committed_at' => now(),
        ])->save();

        if (!$family) {
            $this->storeAliasFromStatement($bankStatement, $item->user_id, $actor->id);
        }

        Log::info('Receipt import item committed.', [
            'item_id' => $item->id,
            'invoice_ids' => $ids,
            'bank_statement_id' => $bankStatement->id,
            'payment_id' => $payment->id,
            'actor_id' => $actor->id,
        ]);
    }

    private function storeAliasFromStatement(BankStatement $bankStatement, string $userId, string $createdBy): void
    {
        $rawDescription = trim((string) $bankStatement->descricao);
        $extracted = $this->descriptionParser->extractAliasAfterDe($rawDescription);
        $normalizedAlias = $this->descriptionParser->normalizeAlias($extracted);

        if ($rawDescription === '' || $normalizedAlias === '') {
            return;
        }

        $this->aliasService->createAlias([
            'user_id' => $userId,
            'type' => 'payer_name',
            'value' => $extracted,
            'normalized_value' => $extracted,
            'raw_description' => $rawDescription,
            'extracted_after_de' => $extracted,
            'normalized_alias' => $normalizedAlias,
            'source' => 'receipt_import',
            'confidence' => 80,
            'confidence_score' => 80,
            'usage_count' => 1,
            'last_used_at' => now(),
            'last_matched_at' => now(),
            'match_count' => 1,
            'created_by' => $createdBy,
        ]);
    }
}