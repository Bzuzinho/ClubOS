<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\CommunicationCampaign;
use App\Models\FiscalDocumentRequest;
use App\Models\Invoice;
use App\Models\Movement;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ReceiptImportItem;
use App\Models\User;
use App\Services\Communication\Adapters\EmailChannelAdapter;
use App\Services\Communication\CommunicationCampaignService;
use App\Services\Financeiro\Wintouch\ReceiptTrial;
use App\Support\Communication\CommunicationSendResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class FiscalReceiptDeliveryService
{
    public function enabled(): bool
    {
        return config('fiscal.operation_mode') === 'provider_api'
            && (bool) config('fiscal.auto_receipt_delivery_enabled', false);
    }

    public function dispatch(int $limit = 25): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $count = 0;
        $query = FiscalDocumentRequest::query()->issued()
            ->where('metadata->receipt_archive->state', 'completed')
            ->where(fn ($query) => $query->where('metadata->automatic_issue->state', 'completed')
                ->orWhere('metadata->grouped_receipt->delivery_requested', true))
            ->where(fn ($query) => $query->whereNull('metadata->receipt_delivery->state')
                ->orWhere('metadata->receipt_delivery->state', 'needs_contact'));
        foreach ($query->lazyById(100) as $candidate) {
            if ($this->queue($candidate->id) && ++$count >= max(1, min(100, $limit))) {
                break;
            }
        }

        return $count;
    }

    private function queue(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $request = FiscalDocumentRequest::query()->lockForUpdate()->find($id);
            if (! $this->enabled() || ! $request || ! in_array(data_get($request->metadata, 'receipt_delivery.state'), [null, 'needs_contact'], true)) {
                return false;
            }
            $item = $this->original($request);
            if (! $item) {
                $this->state($request, ['state' => 'needs_review', 'reason' => 'original_identity_mismatch']);

                return false;
            }
            [, $email, $contactId] = $this->recipientDetails($request, $item);
            if (! $email || ! $contactId) {
                if (data_get($request->metadata, 'receipt_delivery.state') !== 'needs_contact') {
                    $this->state($request, ['state' => 'needs_contact']);
                }

                return false;
            }
            $campaign = app(CommunicationCampaignService::class)->queueIndividualCommunication([
                'title' => 'Envio de recibo fiscal',
                'alert_category' => 'geral',
                'recipient_user_ids' => [$contactId],
                'channels' => [['channel' => 'email', 'subject' => 'Recibo BSCN', 'message_body' => 'Segue o recibo em anexo.']],
                'source_type' => 'fiscal_receipt',
                'source_id' => $request->id,
                'idempotency_key' => hash('sha256', 'fiscal_receipt:'.$request->id),
            ]);
            $this->state($request, [
                'state' => 'queued',
                'campaign_id' => $campaign->id,
                'recipient_id' => $contactId,
                'recipient_hash' => hash('sha256', $email),
            ]);

            return true;
        });
    }

    private function state(FiscalDocumentRequest $request, array $state): void
    {
        $request->forceFill(['metadata' => array_merge((array) $request->metadata, [
            'receipt_delivery' => $state,
        ])])->save();
    }

    private function original(FiscalDocumentRequest $request): ?ReceiptImportItem
    {
        if (data_get($request->metadata, 'grouped_receipt.payment_id')) {
            return $this->groupedOriginal($request);
        }
        if ($request->status !== FiscalDocumentRequest::STATUS_ISSUED
            || data_get($request->metadata, 'automatic_issue.state') !== 'completed'
            || data_get($request->metadata, 'receipt_archive.state') !== 'completed'
            || ! in_array($request->document_type, ['receipt', 'invoice_receipt'], true)) {
            return null;
        }
        $invoice = $request->invoice;
        $item = $invoice?->receiptImportItem;
        $cents = static fn ($value): int => (int) round((float) $value * 100);
        if (! $invoice || ! $item || $item->status !== ReceiptImportItem::STATUS_IMPORTED
            || $item->id !== data_get($request->metadata, 'receipt_archive.receipt_item_id')
            || $item->invoice_id !== $invoice->id || $item->user_id !== $request->user_id || $invoice->user_id !== $request->user_id
            || $invoice->estado_pagamento !== 'pago' || $cents($invoice->valor_em_aberto) !== 0
            || ! filled($request->external_document_id) || ! filled($request->external_document_number)
            || $invoice->numero_recibo !== $request->external_document_number || $item->numero_recibo !== $request->external_document_number
            || $item->recibo_emitido_em?->toDateString() !== $request->issued_at?->toDateString()
            || $invoice->recibo_emitido_em?->toDateString() !== $request->issued_at?->toDateString()
            || ! filled($request->customer_tax_number) || $item->extracted_nif !== $request->customer_tax_number
            || $cents($request->amount) <= 0 || $cents($item->valor) !== $cents($request->amount)
            || $cents($invoice->valor_total) !== $cents($request->amount) || $cents($invoice->valor_pago) !== $cents($request->amount)
            || $item->storage_path !== $invoice->recibo_pdf_path
            || ! str_starts_with((string) $item->storage_path, 'private/imports/receipts/batches/')
            || str_contains($item->storage_path, '..') || str_contains($item->storage_path, '\\')
            || ! preg_match('/^[a-f0-9]{64}$/D', (string) $item->file_hash)) {
            return null;
        }

        return $item;
    }

    /** Verified grouped PDF with import consent or confirmed provider delivery policy. */
    private function groupedOriginal(FiscalDocumentRequest $request): ?ReceiptImportItem
    {
        $link = data_get($request->metadata, 'grouped_receipt', []);
        if (($link['delivery_requested'] ?? false) !== true || ($link['delivery_request_id'] ?? null) !== $request->id
            || ! filled($link['delivery_authorized_by'] ?? null)) {
            return null;
        }
        $payment = Payment::query()->confirmed()->find($link['payment_id']);
        $group = data_get($payment?->metadata, 'grouped_fiscal_receipt', []);
        $familyScope = $group['family_scope'] ?? null;
        $item = ReceiptImportItem::query()->find($link['receipt_item_id'] ?? null);
        $cents = static fn ($value): int => (int) round((float) $value * 100);
        if (! $payment || ! $item || $item->status !== ReceiptImportItem::STATUS_IMPORTED
            || ($group['delivery_request_id'] ?? null) !== $request->id
            || ($group['delivery_authorized_by'] ?? null) !== $link['delivery_authorized_by']
            || ($group['receipt_item_id'] ?? null) !== $item->id
            || data_get($payment->metadata, 'receipt_import_item_id') !== $item->id
            || $item->bank_statement_id !== $payment->bank_statement_id
            || (! $familyScope && ($item->user_id !== $payment->user_id || $request->user_id !== $payment->user_id))
            || ! filled($item->numero_recibo) || ! $item->recibo_emitido_em || ! filled($item->extracted_nif)
            || $cents($item->valor) <= 0 || $cents($item->valor) !== ($group['total_cents'] ?? null)
            || ! str_starts_with((string) $item->storage_path, 'private/imports/receipts/batches/')
            || str_contains($item->storage_path, '..') || str_contains($item->storage_path, '\\')
            || ! preg_match('/^[a-f0-9]{64}$/D', (string) $item->file_hash)) {
            return null;
        }

        $providerOriginal = data_get($item->metadata, 'automatic') === true;
        $externalId = data_get($item->metadata, 'external_document_id');
        if ($familyScope && ($providerOriginal || filled($externalId)
            || ($link['delivery_authorization_source'] ?? null) !== 'import_confirmation'
            || ($group['delivery_authorization_source'] ?? null) !== 'import_confirmation'
            || $familyScope !== data_get($item->metadata, 'paid_group.family_scope'))) {
            return null;
        }
        if ($providerOriginal) {
            $issue = data_get($payment->metadata, 'grouped_fiscal_issue', []);
            $token = data_get($item->metadata, 'approval_token');
            if (($link['delivery_authorization_source'] ?? null) !== 'provider_policy'
                || ($group['delivery_authorization_source'] ?? null) !== 'provider_policy'
                || ($issue['state'] ?? null) !== 'completed' || ($issue['delivery_requested'] ?? false) !== true
                || ! filled($externalId) || ($issue['external_id'] ?? null) !== $externalId
                || ! filled($token) || ($issue['token'] ?? null) !== $token
                || data_get($payment->metadata, 'grouped_fiscal_approval.token') !== $token
                || data_get($payment->metadata, 'grouped_fiscal_approval.approved_by') !== $link['delivery_authorized_by']) {
                return null;
            }
        }

        $coverage = app(FiscalPaymentReceiptCoverage::class)->inspect($request, collect([$payment]));
        $ids = $group['request_ids'] ?? [];
        $allocationIds = array_column($coverage['allocations'], 'allocation_id');
        $creditIds = array_column($coverage['credits'], 'id');
        if (! $coverage['bank_verified'] || ! $coverage['proof_verified'] || ! $coverage['balance_verified']
            || $coverage['payment_reversed'] || $coverage['unallocated_cents'] !== 0
            || $coverage['payment_total_cents'] !== $group['total_cents']
            || $coverage['credit_cents'] !== ($group['credit_cents'] ?? null)
            || $allocationIds !== ($group['allocation_ids'] ?? null) || $creditIds !== ($group['credit_ids'] ?? null)
            || $ids !== data_get($item->metadata, 'fiscal_request_ids')
            || $allocationIds !== data_get($item->metadata, 'payment_allocation_ids')
            || $creditIds !== data_get($item->metadata, 'credit_ids')
            || data_get($item->metadata, 'payment_ids') !== [$payment->id]
            || ! in_array($request->id, $ids, true) || ! $request->invoice_id || count($ids) !== count($allocationIds)) {
            return null;
        }
        $requests = FiscalDocumentRequest::query()->whereIn('id', $ids)->with(['invoice', 'financialEntry'])->orderBy('id')->get();
        if ($requests->count() !== count($ids)
            || $requests->contains(fn ($row) => ! $row->invoice_id && ! $row->financial_entry_id)
            || (isset($group['registration']) && $requests->contains(fn ($row) => $row->invoice_id && $row->financial_entry_id))
            || $requests->unique(fn ($row) => $row->invoice_id ? 'invoice:'.$row->invoice_id : 'entry:'.$row->financial_entry_id)->count() !== count($ids)
            || $requests->first(fn ($row) => $row->invoice_id)?->id !== $request->id
            || $requests->whereNull('invoice_id')->count() > 1
            || (bool) ($group['registration'] ?? null) !== $requests->whereNull('invoice_id')->isNotEmpty()) {
            return null;
        }
        if ($familyScope) {
            $ownerIds = $requests->pluck('invoice.user_id')->filter()->unique()->sort()->values()->all();
            if ($creditIds !== [] || $coverage['credit_cents'] !== 0 || $requests->whereNull('invoice_id')->isNotEmpty()
                || app(PaidReceiptGroupLinkService::class)->familyFacts($payment, $item, $requests, $ownerIds) !== $familyScope) {
                return null;
            }
        }
        $allocations = collect($coverage['allocations'])->keyBy(fn ($row) => $row['invoice_id'] ? 'invoice:'.$row['invoice_id'] : 'entry:'.$row['financial_entry_id']);
        foreach ($requests as $row) {
            $invoice = $row->invoice;
            $allocation = $allocations->get($row->invoice_id ? 'invoice:'.$row->invoice_id : 'entry:'.$row->financial_entry_id);
            if (! $allocation || ! $allocation['source_verified']
                || (bool) $allocation['invoice_id'] === (bool) $allocation['financial_entry_id']
                || $row->status !== FiscalDocumentRequest::STATUS_ISSUED || $row->provider !== 'wintouch'
                || ! in_array($row->document_type, ['receipt', 'invoice_receipt'], true)
                || $row->user_id !== ($familyScope ? $invoice?->user_id : $item->user_id)
                || ($familyScope && data_get($row->metadata, 'grouped_receipt.delivery_authorization_source') !== 'import_confirmation')
                || $row->customer_tax_number !== $item->extracted_nif
                || $row->external_document_number !== $item->numero_recibo
                || ($providerOriginal && ($row->external_document_id !== $externalId
                    || data_get($row->metadata, 'grouped_receipt.delivery_authorization_source') !== 'provider_policy'))
                || $row->issued_at?->toDateString() !== $item->recibo_emitido_em->toDateString()
                || data_get($row->metadata, 'receipt_archive.state') !== 'completed'
                || data_get($row->metadata, 'receipt_archive.receipt_item_id') !== $item->id
                || data_get($row->metadata, 'grouped_receipt.payment_id') !== $payment->id
                || data_get($row->metadata, 'grouped_receipt.receipt_item_id') !== $item->id
                || data_get($row->metadata, 'grouped_receipt.total_cents') !== $group['total_cents']
                || data_get($row->metadata, 'grouped_receipt.delivery_request_id') !== $request->id
                || $allocation['amount_cents'] <= 0 || $allocation['amount_cents'] !== $cents($row->amount)
                || ! app(PaidReceiptGroupLinkService::class)->matchesArchivedGroupedObligation($row, $item, $group, $item->storage_path)) {
                return null;
            }

            if ($row->invoice_id) {
                if (! $invoice || ! in_array($invoice->user_id, $familyScope ? $familyScope['owner_ids'] : [$item->user_id], true)
                    || $invoice->numero_recibo !== $item->numero_recibo
                    || $invoice->recibo_emitido_em?->toDateString() !== $item->recibo_emitido_em->toDateString()
                    || $invoice->estado_pagamento !== 'pago' || $cents($invoice->valor_em_aberto) !== 0
                    || $allocation['amount_cents'] !== $cents($invoice->valor_pago)
                    || $allocation['amount_cents'] !== $cents($invoice->valor_total)
                    || PaymentAllocation::query()->confirmed()->where('invoice_id', $row->invoice_id)
                        ->whereKeyNot($allocation['allocation_id'])->exists()) {
                    return null;
                }

                continue;
            }

            $entry = $row->financialEntry;
            $registration = $group['registration'];
            $movement = Movement::query()->find($registration['movement_id']);
            if ($payment->family_id || ! $entry || ! $movement || $allocation['type'] !== 'inscricao'
                || $entry->user_id !== $item->user_id || $entry->tipo !== 'receita' || $entry->fatura_id
                || $entry->estado !== 'pago' || $entry->payment_id !== $payment->id
                || $entry->bank_statement_id !== $payment->bank_statement_id || $entry->fiscal_document_request_id !== $row->id
                || $cents($entry->valor_em_aberto) !== 0 || $cents($entry->valor_pago) !== $allocation['amount_cents']
                || $cents($entry->valor) !== $allocation['amount_cents'] || ($registration['amount_cents'] ?? null) !== $allocation['amount_cents']
                || $movement->user_id !== $item->user_id || $movement->origem_tipo !== 'season_registration'
                || ! Invoice::query()->whereKey($movement->origem_id)->where('user_id', $item->user_id)->where('tipo', 'mensalidade')->exists()
                || $movement->estado_pagamento !== 'pago' || $movement->estado_conciliacao !== 'conciliado'
                || $movement->financialEntries()->whereKeyNot($entry->id)->exists()
                || PaymentAllocation::query()->confirmed()->where('financial_entry_id', $entry->id)
                    ->whereKeyNot($allocation['allocation_id'])->exists()) {
                return null;
            }
        }

        return $item;
    }

    /** Original identity is checked before calling this method. */
    private function recipientDetails(FiscalDocumentRequest $request, ReceiptImportItem $item): array
    {
        $trial = app(ReceiptTrial::class);
        $family = data_get($item->metadata, 'paid_group.family_scope');
        if ($family) {
            return $trial->familyResponsibleDetails(User::query()->find($family['responsible_id']));
        }

        return $trial->recipientDetails($request->user);
    }

    public function recipients(CommunicationCampaign $campaign, string $channel): Collection
    {
        if (! $this->enabled() || $channel !== 'email' || $campaign->status === 'cancelada') {
            return collect();
        }
        $request = FiscalDocumentRequest::query()->find($campaign->source_id);
        if (! $request || data_get($request->metadata, 'receipt_delivery.campaign_id') !== $campaign->id) {
            return collect();
        }
        $item = $this->original($request);
        if (! $item) {
            return collect();
        }
        [, $email, $id] = $this->recipientDetails($request, $item);
        if (! $email || ! $id || $id !== data_get($request->metadata, 'receipt_delivery.recipient_id')
            || hash('sha256', $email) !== data_get($request->metadata, 'receipt_delivery.recipient_hash')) {
            return collect();
        }

        return collect([['user_id' => $id, 'email' => $email]]);
    }

    public function send(CommunicationCampaign $campaign, string $channel, array $recipient, string $key): array
    {
        $failure = static fn (string $code, string $message, bool $retry = false): array =>
            CommunicationSendResult::failure('mail:smtp', $code, $message)->toArray() + ['retryable' => $retry];

        if (! $this->enabled()) {
            return $failure('delivery_disabled', 'Envio automático desativado.', true);
        }
        try {
            $campaign = $campaign->fresh();
            $contact = $campaign ? $this->recipients($campaign, $channel)->first() : null;
            if (! $contact || $contact['email'] !== ($recipient['email'] ?? null) || $contact['user_id'] !== ($recipient['user_id'] ?? null)) {
                return $failure('contact_changed', 'Confirmar o contacto do destinatário antes de enviar o recibo.');
            }
            $request = FiscalDocumentRequest::query()->find($campaign->source_id);
            $item = $request ? $this->original($request) : null;
            if (! $item) {
                return $failure('original_changed', 'Confirmar o original arquivado antes de enviar.');
            }
            $pdf = Storage::disk('local')->get($item->storage_path);
            if ($pdf === null) {
                return $failure('original_unavailable', 'Original temporariamente indisponível.', true);
            }
            if (strlen($pdf) > 10 * 1024 * 1024 || ! hash_equals($item->file_hash, hash('sha256', $pdf))
                || ! str_starts_with($pdf, '%PDF-') || ! str_ends_with(trim($pdf), '%%EOF')) {
                return $failure('original_changed', 'O original guardado não corresponde ao recibo arquivado.');
            }
        } catch (Throwable) {
            return $failure('preparation_failed', 'Não foi possível preparar o recibo.', true);
        }

        // Once transport is invoked, failure can mean acceptance followed by a lost
        // response. Never automatically repeat an unconfirmed SMTP submission.
        try {
            return app(EmailChannelAdapter::class)->sendReceipt($contact['email'], $pdf, $key)->toArray() + ['retryable' => false];
        } catch (Throwable) {
            return $failure('delivery_unconfirmed', 'Envio por confirmar. Verificar a caixa de enviados antes de repetir.');
        }
    }
}
