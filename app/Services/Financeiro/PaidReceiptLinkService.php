<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\FiscalDocumentRequest;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ReceiptImportItem;
use App\Models\User;
use App\Services\AccessControl\UserTypeAccessControlService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PaidReceiptLinkService
{
    public function __construct(
        private readonly UserTypeAccessControlService $access,
        private readonly ExternalFiscalReceiptRecordingService $recording,
    ) {}

    public function authorize(User $actor): void
    {
        abort_unless($this->access->canAccessPermission($actor, 'financeiro.dashboard', 'edit'), 403);
    }

    public function candidates(string $userId): \Illuminate\Support\Collection
    {
        return Invoice::query()->where('user_id', $userId)
            ->where('estado_pagamento', 'pago')
            ->whereNull('receipt_import_item_id')->whereNull('recibo_pdf_path')
            ->whereHas('paymentAllocations', fn ($query) => $query->confirmed()
                ->whereHas('payment', fn ($payment) => $payment->confirmed()))
            ->orderByDesc('data_pagamento')->orderBy('id')
            ->get(['id', 'user_id', 'tipo', 'mes', 'valor_total', 'estado_pagamento', 'numero_recibo', 'data_pagamento'])
            ->map(fn (Invoice $invoice) => [
                'id' => $invoice->id, 'user_id' => $invoice->user_id,
                'tipo' => $invoice->tipo, 'mes' => $invoice->mes,
                'valor_total' => (float) $invoice->valor_total,
                'estado_pagamento' => $invoice->estado_pagamento,
                'numero_recibo' => $invoice->numero_recibo,
                'data_pagamento' => $invoice->data_pagamento?->toDateString(),
            ]);
    }

    // ReceiptCommitService holds the item and document locks and has checked the original PDF.
    public function link(ReceiptImportItem $item, User $actor, bool $authorizeDelivery = false): void
    {
        $this->authorize($actor);
        if (data_get($item->metadata, 'paid_group')) {
            app(PaidReceiptGroupLinkService::class)->link($item, $actor, $authorizeDelivery);

            return;
        }
        if (DB::transactionLevel() && app(PaidReceiptGroupLinkService::class)->preview($item, lock: true)) {
            throw ValidationException::withMessages(['items' => 'Reveja o pagamento completo antes de confirmar.']);
        }
        if (!DB::transactionLevel() || !$item->recibo_emitido_em || $item->recibo_emitido_em->isFuture()
            || $item->bank_statement_id || ($item->metadata['invoice_ids'] ?? []) !== [$item->invoice_id]
            || mb_strlen($item->numero_recibo) > 100) {
            throw ValidationException::withMessages(['items' => 'Selecione uma operação paga e confirme o número e a data do recibo.']);
        }

        $requests = FiscalDocumentRequest::withTrashed()->where('invoice_id', $item->invoice_id)
            ->orderBy('id')->lockForUpdate()->get();
        $invoice = Invoice::query()->lockForUpdate()->findOrFail($item->invoice_id);
        $date = $item->recibo_emitido_em->toDateString();
        if ($invoice->user_id !== $item->user_id || $invoice->estado_pagamento !== 'pago'
            || $invoice->receipt_import_item_id || filled($invoice->recibo_pdf_path)
            || (filled($invoice->numero_recibo) && $invoice->numero_recibo !== $item->numero_recibo)
            || ($invoice->recibo_emitido_em && $invoice->recibo_emitido_em->toDateString() !== $date)
            || ($invoice->data_emissao && $invoice->data_emissao->toDateString() > $date)
            || Invoice::query()->whereKeyNot($invoice->id)->where('numero_recibo', $item->numero_recibo)->exists()
            || FiscalDocumentRequest::withTrashed()->where('external_document_number', $item->numero_recibo)
                ->where(fn ($query) => $query->whereNull('invoice_id')->orWhere('invoice_id', '!=', $invoice->id))->exists()) {
            throw ValidationException::withMessages(['items' => 'Titular, operação ou documento incompatível com o histórico.']);
        }

        $rows = $invoice->paymentAllocations()->confirmed()->orderBy('id')->lockForUpdate()->get();
        $ids = $rows->pluck('payment_id')->unique()->values();
        $payments = Payment::query()->confirmed()->whereKey($ids->all())->orderBy('id')->lockForUpdate()->get();
        $cents = static fn ($value) => (int) round((float) $value * 100);
        $amount = $cents($item->valor);
        if ($amount <= 0 || $payments->count() !== $ids->count()
            || $rows->contains(fn ($row) => $cents($row->amount) <= 0)
            || $rows->sum(fn ($row) => $cents($row->amount)) !== $amount
            || $cents($invoice->valor_total) !== $amount || $cents($invoice->valor_pago) !== $amount
            || $cents($invoice->valor_em_aberto) !== 0) {
            throw ValidationException::withMessages(['items' => 'O total não coincide com as alocações confirmadas da operação paga.']);
        }

        $request = $requests->first();
        $previous = $request?->status;
        if ($request) {
            if ($request->trashed() || $requests->count() !== 1 || $request->document_type !== FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT
                || $cents($request->amount) !== $amount) {
                throw ValidationException::withMessages(['items' => 'Reveja os pedidos fiscais associados antes de anexar o original.']);
            }
            if ($previous === FiscalDocumentRequest::STATUS_ISSUED) {
                if ($request->external_document_number !== $item->numero_recibo || $request->issued_at?->toDateString() !== $date) {
                    throw ValidationException::withMessages(['items' => 'O documento emitido tem outro número ou data.']);
                }
            } elseif ($previous === FiscalDocumentRequest::STATUS_PENDING) {
                $result = $this->recording->record($request->id, [
                    'apply' => true, 'confirm_manual_receipt' => true, 'actor_id' => $actor->id,
                    'receipt_number' => $item->numero_recibo, 'issued_at' => $date,
                ]);
                if (!$result['applied']) {
                    throw ValidationException::withMessages(['items' => 'O pedido fiscal não admite registo manual. Verifique a data, o estado e o valor.']);
                }
            } else {
                throw ValidationException::withMessages(['items' => 'O pedido fiscal requer revisão ou está em processamento.']);
            }
        }

        $invoice->forceFill([
            'receipt_import_item_id' => $item->id, 'recibo_pdf_path' => $item->storage_path,
            'numero_recibo' => $item->numero_recibo, 'recibo_emitido_em' => $date,
        ])->save();
        if ($request && data_get($request->metadata, 'receipt_archive.state') === 'needs_review') {
            $request->forceFill(['metadata' => array_merge((array) $request->metadata, [
                'receipt_archive' => array_merge((array) data_get($request->metadata, 'receipt_archive', []), [
                    'state' => 'completed',
                    'receipt_item_id' => $item->id,
                    'archived_at' => now()->toIso8601String(),
                    'resolved_by' => $actor->id,
                    'next_attempt_at' => null,
                ]),
            ])])->save();
        }
        $item->forceFill([
            'status' => ReceiptImportItem::STATUS_IMPORTED, 'committed_at' => now(),
            'metadata' => array_merge($item->metadata, [
                'actor_id' => $actor->id, 'payment_ids' => $ids->all(),
                'payment_allocation_ids' => $rows->modelKeys(), 'fiscal_request_id' => $request?->id,
                'previous_fiscal_status' => $previous,
            ]),
        ])->save();
    }
}
