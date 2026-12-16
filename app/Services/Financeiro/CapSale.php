<?php

namespace App\Services\Financeiro;

use App\Models\{BankStatement, Movement, MovementItem, Payment, Product};
use App\Services\Financeiro\Wintouch\OpeningEvidence;
use App\Services\Inventario\StockLedgerService;
use App\Services\Members\MemberIdentityDisplayResolver;
use Illuminate\Support\Facades\DB;

final class CapSale
{
    private const TRANSFERS = [
        '7385461811f906b7861480f76fbf529f07a4babd9e00102398dc8cf40a5a0faa' => 55,
        '9d1a0a2f01a1c7da421272239b122d42c9730e8d6613a9a0bf21f79a88d81a97' => 55,
        'df245df7d3554656a7a9486c6d376f91720107978abfcc6e92d42600cf278527' => 100,
        '8d8dcea22668cf2b94f7dd52c1a4c0c65db68fd6afdb66b58573e2d73f6d9eb8' => 85,
    ];

    public function eligible(BankStatement $s): bool
    {
        return $s->availableForReceipt() === 5.0 && $s->data_movimento
            && (float) $s->valor === (float) (self::TRANSFERS[OpeningEvidence::key($s)] ?? 0);
    }

    public function apply(BankStatement $s, string $actor): array
    {
        abort_unless(DB::transactionLevel() && $this->eligible($s)
            && DB::table('wintouch_settings')->where('id', 1)->value('enterprise_code') === '0653', 409);
        $payment = Payment::confirmed()->where('bank_statement_id', $s->id)->lockForUpdate()->sole();
        abort_unless((float) $payment->unallocated_amount === 5.0, 409, 'Pagamento sem saldo de 5 €.');
        $fees = $payment->allocations()->confirmed()->with('invoice.user.dadosPessoais')->get()
            ->pluck('invoice')->filter(fn ($f) => $f && $f->tipo === 'mensalidade' && $f->mes === '2026-09'
                && $f->estado_pagamento === 'pago');
        abort_unless($fees->count() === 1, 409, 'Não foi possível identificar uma mensalidade de setembro.');
        $fee = $fees->first();
        $owner = $fee->user;
        $center = $s->centro_custo_id ?: $fee->centro_custo_id;
        abort_unless($owner && $center, 409, 'Verifique o atleta e o centro de custo.');
        $article = Product::where('codigo','007')->where('nome','Toucas - BSCN')->lockForUpdate()->sole();
        $date = $s->data_movimento->toDateString();
        $reference = 'touca-'.$s->id;
        abort_if(Movement::where('referencia_pagamento', $reference)->exists()
            || Movement::where('user_id', $owner->id)->whereDate('data_emissao', $date)
                ->whereHas('items', fn ($q) => $q->where('produto_id', $article->id))->exists(),
            409, 'Já existe uma venda de touca para este pagamento ou atleta nesta data.');
        $name = app(MemberIdentityDisplayResolver::class)->displayName($owner);
        $movement = Movement::create([
            'classificacao' => 'receita', 'tipo' => 'material', 'origem_tipo' => 'stock',
            'user_id' => $owner->id, 'centro_custo_id' => $center, 'valor_total' => 5,
            'estado_pagamento' => 'pendente', 'data_emissao' => $date, 'data_vencimento' => $date,
            'referencia_pagamento' => $reference, 'observacoes' => 'Touca BSCN · 1 unidade',
        ]);
        $item = MovementItem::create([
            'movimento_id' => $movement->id, 'produto_id' => $article->id, 'centro_custo_id' => $center,
            'descricao' => $article->nome, 'quantidade' => 1, 'valor_unitario' => 5, 'total_linha' => 5,
        ]);
        $before = $article->stock;
        app(StockLedgerService::class)->registerExit($article, 1, [
            'source_type' => 'manual_movement_stock_create', 'source_id' => $item->id,
            'created_by' => $actor, 'occurred_at' => $date, 'notes' => 'Venda de touca BSCN · setembro 2026 · acerto com fatura de compra',
            'idempotency_key' => 'manual_movement_stock_create-'.$item->id,
            'allow_negative_stock' => true, 'allow_negative_available' => true,
        ]);
        app(FinancialSettlementService::class)->settleMixedAllocations($s, [
            ['movement_id' => $movement->id, 'amount' => 5],
        ], ['created_by' => $actor, 'allocated_at' => $date, 'map_rule' => 'cap_sale']);
        abort_unless($s->fresh()->conciliado && $movement->fresh()->estado_pagamento === 'pago'
            && ($before - 1) === $article->refresh()->stock, 409, 'Operação incompleta. Alterações revertidas.');
        return ['name' => $name, 'stock' => $article->stock];
    }
}
