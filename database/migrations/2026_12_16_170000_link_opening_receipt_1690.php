<?php

use App\Models\{BankStatement, FiscalDocumentRequest, Invoice, PaymentAllocation};
use App\Services\Financeiro\Wintouch\OpeningEvidence;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            if (DB::table('wintouch_settings')->where('id', 1)->value('enterprise_code') !== '0653') {
                return;
            }
            // Conciliação 1091: 180 dos 210 euros. Não tocar na parcela de setembro.
            $bank = BankStatement::whereDate('data_movimento', '2026-09-23')->where('valor', 210)
                ->lockForUpdate()->get()->filter(fn ($row) => OpeningEvidence::key($row)
                    === '0ba7faac1e8547589be5d087e39dd29b707294987eaf1ba3dd66e7bf3e0bdb2b');
            if ($bank->count() !== 1) {
                return;
            }
            $links = PaymentAllocation::where('status', 'confirmed')->where('amount', 30)
                ->whereHas('payment', fn ($q) => $q->where('bank_statement_id', $bank->first()->id)->where('status', 'confirmed'))
                ->whereHas('invoice', fn ($q) => $q->whereBetween('mes', ['2026-02','2026-07']))
                ->lockForUpdate()->get();
            $fees = Invoice::whereIn('id', $links->pluck('invoice_id'))->where('tipo', 'mensalidade')
                ->where('estado_pagamento', 'pago')->where('valor_total', 30)->where('valor_pago', 30)
                ->whereNull('numero_recibo')->whereNull('receipt_import_item_id')->lockForUpdate()->get();
            if ($links->count() !== 6 || $fees->count() !== 6 || $fees->pluck('mes')->unique()->count() !== 6
                || $fees->pluck('user_id')->unique()->count() !== 1) {
                return;
            }
            $requests = FiscalDocumentRequest::whereIn('invoice_id', $fees->modelKeys())
                ->whereNotIn('status', ['cancelled','not_applicable'])->lockForUpdate()->get();
            if ($requests->count() !== 6 || $requests->pluck('invoice_id')->unique()->count() !== 6
                || !$requests->every(fn ($r) => in_array($r->status, ['pending','error_data'], true)
                    && $r->provider === 'wintouch' && (float) $r->amount === 30.0
                    && !$r->external_document_number && !$r->external_document_id && !$r->issued_at)) {
                return;
            }
            // A folha comprova o número, não a data de emissão.
            foreach ($requests as $request) {
                $request->forceFill(['status' => 'issued', 'external_document_number' => '1690',
                    'last_error' => null, 'metadata' => array_merge($request->metadata ?? [],
                        ['historical_reference' => '2526/17 + Conciliação 1091'])])->saveQuietly();
            }
            Invoice::whereIn('id', $fees->modelKeys())->update(['numero_recibo' => '1690']);
        });
    }

    public function down(): void
    {
        // Preservar referências fiscais reais mesmo após reversão de código.
    }
};
