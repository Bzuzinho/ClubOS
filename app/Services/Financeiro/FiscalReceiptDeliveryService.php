<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\CommunicationCampaign;
use App\Models\FiscalDocumentRequest;
use App\Models\ReceiptImportItem;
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
            ->where('metadata->automatic_issue->state', 'completed')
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
            if (! $this->original($request)) {
                $this->state($request, ['state' => 'needs_review', 'reason' => 'original_identity_mismatch']);

                return false;
            }
            [, $email, $contactId] = app(ReceiptTrial::class)->recipientDetails($request->user);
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

    public function recipients(CommunicationCampaign $campaign, string $channel): Collection
    {
        if (! $this->enabled() || $channel !== 'email' || $campaign->status === 'cancelada') {
            return collect();
        }
        $request = FiscalDocumentRequest::query()->find($campaign->source_id);
        if (! $request || data_get($request->metadata, 'receipt_delivery.campaign_id') !== $campaign->id || ! $this->original($request)) {
            return collect();
        }
        [, $email, $id] = app(ReceiptTrial::class)->recipientDetails($request->user);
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
