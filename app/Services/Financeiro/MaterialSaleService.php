<?php

namespace App\Services\Financeiro;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Canonical material sale obligation for store orders and billed requisitions.
 * The source aggregate must be locked by the caller in the same transaction.
 * Stock is deliberately outside this service.
 */
final class MaterialSaleService
{
    public const ORIGINS = ['store_order', 'logistics_request'];

    public function prepare(string $origin, string $sourceId, ?string $linkedId, array $attributes, iterable $items): Invoice
    {
        if (! in_array($origin, self::ORIGINS, true) || DB::transactionLevel() < 1) {
            throw new \LogicException('A venda exige uma origem suportada e uma transação ativa.');
        }

        $existing = Invoice::query()
            ->where('origem_tipo', $origin)
            ->where('origem_id', $sourceId)
            ->lockForUpdate()
            ->get();

        if ($existing->count() > 1 || ($linkedId && $existing->first()?->id !== $linkedId)) {
            throw ValidationException::withMessages([
                'fatura_id' => 'A referência financeira da venda é inválida ou duplicada.',
            ]);
        }

        if ($invoice = $existing->first()) {
            if ((string) $invoice->user_id !== (string) $attributes['user_id']
                || $invoice->tipo !== 'material'
                || abs((float) $invoice->valor_total - (float) $attributes['valor_total']) > 0.009) {
                throw ValidationException::withMessages([
                    'fatura_id' => 'A obrigação financeira existente não corresponde à venda de material.',
                ]);
            }

            return $invoice;
        }

        if (! InvoiceType::query()->where('codigo', 'material')->where('ativo', true)->exists()) {
            throw ValidationException::withMessages([
                'tipo' => 'Não existe um tipo de fatura ativo para vendas de material.',
            ]);
        }

        $invoice = Invoice::query()->create(array_merge($attributes, [
            'valor_pago' => 0,
            'valor_em_aberto' => $attributes['valor_total'],
            'estado_pagamento' => 'pendente',
            'oculta' => true,
            'tipo' => 'material',
            'origem_tipo' => $origin,
            'origem_id' => $sourceId,
        ]));

        foreach ($items as $item) {
            InvoiceItem::query()->create(array_merge($item, [
                'fatura_id' => $invoice->id,
                'centro_custo_id' => $attributes['centro_custo_id'] ?? null,
                'imposto_percentual' => 0,
            ]));
        }

        return $invoice;
    }

    public function publish(Invoice $invoice): void
    {
        if ($invoice->oculta) {
            $invoice->update(['oculta' => false]);
        }

        DB::afterCommit(function (): void {
            foreach (['financeiro:index', 'financeiro:faturas', 'financeiro:fatura_itens', 'financeiro:movimentos', 'financeiro:movimento_itens', 'financeiro:lancamentos', 'financeiro:fiscal_requests', 'dashboard:stats'] as $key) {
                Cache::forget($key);
            }
        });
    }
}
