<?php

namespace App\Services\Financeiro;

use App\Models\{BankStatement, FinancialEntry, FiscalDocumentRequest, MapaConciliacao, Movement, Payment, PaymentAllocation, Product, StockMovement};
use App\Services\Inventario\StockLedgerService;
use Illuminate\Support\Facades\DB;

/**
 * Corrects only sales created by the retired cap_sale shortcut.
 * This is a misallocation correction, not a refund of the bank transfer.
 */
final class CapSaleCorrection
{
    public function reverse(BankStatement $statement, string $actor): array
    {
        return DB::transaction(function () use ($statement, $actor): array {
            $s = BankStatement::query()->lockForUpdate()->findOrFail($statement->id);
            $maps = MapaConciliacao::query()->where('extrato_id', $s->id)
                ->where('regra_usada', 'cap_sale')->where('status', 'confirmado')
                ->lockForUpdate()->get();
            abort_unless($maps->count() === 1 && $s->data_movimento?->format('Y-m') === '2026-09', 409, 'Não existe uma venda inferida de setembro pendente de correção.');
            $map = $maps->first();
            $payment = Payment::query()->confirmed()->lockForUpdate()->find($map->payment_id);
            $movement = Movement::query()->lockForUpdate()->find($map->movimento_id);
            abort_unless($payment && $movement && $payment->bank_statement_id === $s->id
                && $movement->tipo === 'material' && $movement->origem_tipo === 'stock'
                && $movement->origem_id === null && $movement->classificacao === 'receita'
                && $movement->estado_pagamento === 'pago' && $movement->estado_conciliacao === 'conciliado'
                && $movement->referencia_pagamento === 'touca-'.$s->id
                && (float) $movement->valor_total === 5.0 && (float) $map->valor_conciliado === 5.0
                && blank($movement->numero_recibo), 409, 'O movimento não corresponde à venda inferida original.');

            $entries = FinancialEntry::query()->where('origem_tipo', 'movement')
                ->where('origem_id', $movement->id)->lockForUpdate()->get();
            abort_unless($entries->count() === 1, 409, 'Entrada financeira ambígua.');
            $entry = $entries->first();
            $allocations = PaymentAllocation::query()->confirmed()->where('financial_entry_id', $entry->id)->lockForUpdate()->get();
            abort_unless($allocations->count() === 1 && $entry->id === $map->lancamento_id
                && $entry->estado === 'pago' && (float) $entry->valor === 5.0
                && (float) $entry->valor_pago === 5.0, 409, 'Alocações do movimento alteradas.');
            $allocation = $allocations->first();
            abort_unless($allocation->id === $map->payment_allocation_id && $allocation->payment_id === $payment->id
                && (float) $allocation->amount === 5.0
                && MapaConciliacao::query()->where('movimento_id', $movement->id)->count() === 1
                && $payment->allocations()->confirmed()->where('id', '!=', $allocation->id)->exists(),
                409, 'A parcela não pode ser separada em segurança.');

            $requests = FiscalDocumentRequest::withTrashed()->where(function ($query) use ($entry, $map): void {
                $query->where('financial_entry_id', $entry->id)->orWhere('mapa_conciliacao_id', $map->id);
            })->lockForUpdate()->get();
            abort_if($requests->contains(fn ($request) => filled($request->external_document_id)
                || filled($request->external_document_number) || filled($request->external_document_url)
                || $request->issued_at !== null
                || !in_array($request->status, [FiscalDocumentRequest::STATUS_PENDING, FiscalDocumentRequest::STATUS_CANCELLED], true))
                || $movement->documents()->whereIn('document_type', ['invoice', 'receipt', 'invoice_receipt', 'credit_note'])->exists(),
                409, 'Existe documentação fiscal ou um pedido que requer revisão manual.');

            $items = $movement->items()->lockForUpdate()->get();
            abort_unless($items->count() === 1, 409, 'O material do movimento foi alterado.');
            $item = $items->first();
            $product = Product::query()->lockForUpdate()->find($item->produto_id);
            abort_unless($product && $product->codigo === '007' && $product->nome === 'Toucas - BSCN'
                && (int) $item->quantidade === 1 && (float) $item->total_linha === 5.0,
                409, 'O artigo não corresponde à touca original.');
            $ledger = StockMovement::query()->where('reference_type', 'manual_movement_stock_create')
                ->where('reference_id', $item->id)->lockForUpdate()->get();
            abort_unless($ledger->count() === 1, 409, 'Saída de stock original não identificada.');
            $exit = $ledger->first();
            abort_unless($exit->article_id === $product->id && $exit->movement_type === 'exit'
                && $exit->product_variant_id === null && (int) $exit->quantity === 1
                && str_contains((string) $exit->notes, 'idempotency_key:manual_movement_stock_create-'.$item->id)
                && !StockMovement::query()->where('reference_type', 'cap_sale_correction')
                    ->where('reference_id', $item->id)->exists(), 409, 'O stock já foi corrigido ou a saída não é inequívoca.');

            $before = (float) $s->valor_por_conciliar;
            $stockBefore = (int) $product->stock;
            $reason = 'Correção de venda inferida pelo residual bancário; sem devolução de dinheiro.';
            $allocation->forceFill([
                'notes' => trim((string) $allocation->notes.' '.$reason),
                'metadata' => array_merge((array) $allocation->metadata, [
                    'cap_sale_correction' => ['actor' => $actor, 'map_id' => $map->id, 'bank_statement_id' => $s->id, 'at' => now()->toIso8601String()],
                ]),
            ])->save();

            app(FinancialSettlementService::class)->reopenMovement($movement, 'pendente', ['created_by' => $actor]);

            $entry->refresh()->forceFill(['estado' => 'cancelado', 'valor_pago' => 0, 'valor_em_aberto' => 0])->save();
            $movement->refresh()->forceFill([
                'estado_pagamento' => 'cancelado', 'estado_conciliacao' => 'nao_conciliado',
                'observacoes' => trim((string) $movement->observacoes.' '.$reason.' Referência original: touca-'.$s->id),
            ])->save();
            app(MovementDocumentControlService::class)->refresh($movement->fresh());

            app(StockLedgerService::class)->registerReturn($product, 1, [
                'source_type' => 'cap_sale_correction', 'source_id' => $item->id,
                'created_by' => $actor, 'notes' => $reason,
                'idempotency_key' => 'cap_sale_correction-'.$item->id,
                'allow_negative_stock' => true, 'allow_negative_available' => true,
            ]);

            $s->refresh();
            $stockAfter = (int) $product->refresh()->stock;
            abort_unless(round((float) $s->valor_por_conciliar - $before, 2) === 5.0
                && $payment->fresh()->status === Payment::STATUS_CONFIRMED
                && $stockAfter === $stockBefore + 1,
                409, 'A correção não preservou os saldos esperados. Alterações revertidas.');

            return ['movement_id' => $movement->id, 'stock' => $stockAfter, 'available' => $s->availableForReceipt()];
        });
    }
}
