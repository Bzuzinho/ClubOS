<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\BankStatement;
use App\Models\FiscalDocumentRequest as Fiscal;
use App\Models\Invoice;

final class RecoveryObservation
{
    /** Independent views. Never add bank balances to payments recorded on invoices. */
    public function report(?string $from, ?string $to): array
    {
        $items = [];
        $statements = BankStatement::query()->where('valor', '>', 0)
            ->when($from, fn ($q) => $q->whereDate('data_movimento', '>=', $from)->whereDate('data_movimento', '<=', $to))
            ->with(['suggestions' => fn ($q) => $q->where('status', 'suggested')->orderByDesc('score'), 'suggestions.user:id,name'])
            ->orderByDesc('data_movimento')->get();
        foreach ($statements as $statement) {
            $available = $statement->availableForReceipt();
            if ($available <= 0) {
                continue;
            }
            $items[] = [
                'id' => $statement->id, 'kind' => 'bank', 'date' => $statement->data_movimento->toDateString(),
                'title' => $statement->descricao, 'cents' => (int) round($available * 100),
                'suggestions' => $statement->suggestions->map(fn ($s) => [
                    'name' => $s->user?->name, 'score' => $s->score, 'family' => (bool) $s->family_id,
                ])->all(),
            ];
        }

        $fees = Invoice::query()->where('tipo', 'mensalidade')->where('oculta', false)
            ->whereIn('estado_pagamento', ['pago', 'parcial', 'pago_parcial'])
            ->whereNull('receipt_import_item_id')->whereNull('recibo_emitido_em')
            ->where(fn ($q) => $q->whereNull('numero_recibo')->orWhere('numero_recibo', ''))
            ->where(fn ($q) => $q->whereNull('recibo_pdf_path')->orWhere('recibo_pdf_path', ''))
            ->with(['user:id,name', 'fiscalDocumentRequests', 'paymentAllocations.payment'])
            ->orderByDesc('data_pagamento')->get();
        foreach ($fees as $fee) {
            $requests = $fee->fiscalDocumentRequests;
            if ($requests->contains(fn ($r) => filled($r->external_document_number)
                || in_array($r->status, [Fiscal::STATUS_ISSUED, Fiscal::STATUS_NOT_APPLICABLE], true))) {
                continue;
            }
            $active = $requests->whereIn('status', [Fiscal::STATUS_PENDING, Fiscal::STATUS_IN_PROGRESS]);
            $kind = $active->isNotEmpty() ? 'queued' : ($requests->isEmpty() ? 'check' : 'review');
            $payments = $fee->paymentAllocations
                ->filter(fn ($a) => $a->status === 'confirmed' && $a->payment?->status === 'confirmed')
                ->map(fn ($a) => [
                    'date' => substr((string) $a->payment->payment_date, 0, 10),
                    'cents' => (int) round($a->amount * 100),
                    'bank' => (bool) $a->payment->bank_statement_id,
                ]);
            if ($fee->paymentAllocations->isEmpty()) {
                $payments->push([
                    'date' => $fee->data_pagamento?->toDateString(),
                    'cents' => (int) round($fee->valor_pago * 100),
                    'bank' => false,
                ]);
            }
            $selected = $payments->filter(fn ($p) => $p['date'] && (!$from || ($p['date'] >= $from && $p['date'] <= $to)));
            if ($selected->sum('cents') <= 0) {
                continue;
            }
            $items[] = [
                'id' => $fee->id, 'kind' => $kind, 'date' => $selected->max('date'),
                'title' => ($fee->user?->name ?? 'Titular por identificar').' · '.$fee->mes,
                'cents' => $selected->sum('cents'), 'bank' => $selected->contains('bank', true),
                'partial' => $fee->estado_pagamento !== 'pago',
            ];
        }

        return compact('items');
    }
}
