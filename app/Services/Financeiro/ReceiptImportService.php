<?php

namespace App\Services\Financeiro;

use App\Models\Invoice;
use App\Models\Movement;
use App\Models\Payment;
use App\Models\FiscalDocumentRequest;
use App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact;
use Illuminate\Validation\ValidationException;
use App\Models\ReceiptImportBatch;
use App\Models\ReceiptImportItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

class ReceiptImportService
{
    public const PENDING_DIRECTORY = 'private/imports/receipts/pending';
    private const BATCH_DIRECTORY = 'private/imports/receipts/batches';

    public function __construct(
        private readonly ReceiptPdfTextExtractor $pdfTextExtractor,
        private readonly ReceiptMatchingService $matchingService,
    ) {
    }

    /**
     * Archive an original obtained from a verified provider for an already issued
     * request. No matching, payment, reconciliation or fiscal issuance occurs.
     */
    public function archiveIssuedReceipt(string $requestId, FiscalReceiptArtifact $artifact): ReceiptImportItem
    {
        return DB::transaction(function () use ($requestId, $artifact): ReceiptImportItem {
            $request = FiscalDocumentRequest::query()->lockForUpdate()->findOrFail($requestId);
            $invoice = $request->invoice_id ? Invoice::query()->lockForUpdate()->find($request->invoice_id) : null;
            $cents = static fn ($value): int => (int) round((float) $value * 100);
            $invalid = static function (): never {
                throw ValidationException::withMessages(['receipt' => 'O original não corresponde inequivocamente ao recibo emitido.']);
            };

            if (! $invoice || $request->status !== FiscalDocumentRequest::STATUS_ISSUED
                || data_get($request->metadata, 'automatic_issue.state') !== 'completed'
                || ! in_array($request->document_type, [FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT, FiscalDocumentRequest::DOCUMENT_TYPE_INVOICE_RECEIPT], true)
                || ! filled($request->external_document_id) || $request->external_document_id !== $artifact->externalId
                || ! filled($request->external_document_number) || $request->external_document_number !== $artifact->number
                || $request->issued_at?->toDateString() !== $artifact->issuedDate
                || ! filled($request->customer_tax_number) || $request->customer_tax_number !== $artifact->taxNumber
                || $artifact->amountCents <= 0 || $cents($request->amount) !== $artifact->amountCents
                || $invoice->user_id !== $request->user_id || $invoice->estado_pagamento !== 'pago'
                || $invoice->numero_recibo !== $artifact->number
                || $invoice->recibo_emitido_em?->toDateString() !== $artifact->issuedDate
                || $cents($invoice->valor_total) !== $artifact->amountCents
                || $cents($invoice->valor_pago) !== $artifact->amountCents
                || $cents($invoice->valor_em_aberto) !== 0
                || strlen($artifact->pdf) > 10 * 1024 * 1024
                || ! str_starts_with($artifact->pdf, '%PDF-') || ! str_ends_with(trim($artifact->pdf), '%%EOF')) {
                $invalid();
            }

            $hash = hash('sha256', $artifact->pdf);
            $disk = Storage::disk('local');
            if ($invoice->receipt_import_item_id) {
                $existing = ReceiptImportItem::query()->find($invoice->receipt_import_item_id);
                if ($existing && $existing->status === ReceiptImportItem::STATUS_IMPORTED
                    && $existing->invoice_id === $invoice->id && $existing->numero_recibo === $artifact->number
                    && $existing->storage_path === $invoice->recibo_pdf_path
                    && hash_equals($existing->file_hash, $hash)
                    && $disk->exists($existing->storage_path)
                    && hash_equals($hash, hash('sha256', $disk->get($existing->storage_path)))) {
                    $this->markProviderArchiveComplete($request, $existing);

                    return $existing;
                }
                $invalid();
            }

            if (filled($invoice->recibo_pdf_path)
                || FiscalDocumentRequest::withTrashed()->whereKeyNot($request->id)
                    ->where(fn ($query) => $query->where('external_document_id', $artifact->externalId)
                        ->orWhere('external_document_number', $artifact->number))->exists()
                || Invoice::query()->whereKeyNot($invoice->id)->where('numero_recibo', $artifact->number)->exists()
                || ReceiptImportItem::query()->where(fn ($query) => $query->where('numero_recibo', $artifact->number)
                    ->orWhere('file_hash', $hash))->exists()) {
                $invalid();
            }

            // Stable location: replay after a DB rollback can reuse only the
            // identical PDF, never overwrite a different original.
            $path = self::BATCH_DIRECTORY.'/'.$request->id.'/original.pdf';
            if ($disk->exists($path)) {
                if (! hash_equals($hash, hash('sha256', $disk->get($path)))) {
                    $invalid();
                }
            } elseif (! $disk->put($path, $artifact->pdf, 'private')) {
                throw new RuntimeException('Não foi possível guardar o original.');
            }
            if (! hash_equals($hash, hash('sha256', $disk->get($path)))) {
                throw new RuntimeException('Não foi possível verificar o original guardado.');
            }

            $batch = ReceiptImportBatch::query()->create([
                'source_type' => 'provider_archive',
                'source_name' => $request->provider,
                'status' => ReceiptImportBatch::STATUS_COMMITTED,
                'items_count' => 1, 'processed_count' => 1, 'imported_count' => 1,
                'committed_at' => now(),
                'metadata' => ['fiscal_request_id' => $request->id, 'automatic' => true],
            ]);
            $item = $batch->items()->create([
                'status' => ReceiptImportItem::STATUS_IMPORTED,
                'file_name' => 'original.pdf',
                'storage_path' => $path,
                'file_hash' => $hash,
                'invoice_id' => $invoice->id,
                'user_id' => $invoice->user_id,
                'numero_recibo' => $artifact->number,
                'recibo_emitido_em' => $artifact->issuedDate,
                'valor' => $artifact->amountCents / 100,
                'extracted_nif' => $artifact->taxNumber,
                'committed_at' => now(),
                'metadata' => ['fiscal_request_id' => $request->id, 'external_document_id' => $artifact->externalId, 'automatic' => true],
            ]);
            $invoice->forceFill([
                'receipt_import_item_id' => $item->id,
                'recibo_pdf_path' => $path,
            ])->save();

            $this->markProviderArchiveComplete($request, $item);

            return $item;
        });
    }

    /**
     * Record the verified original returned by a grouped provider operation.
     * The approval token refers to the entire payment, never a partial invoice.
     * No provider communication, settlement, or mail occurs here.
     */
    public function archiveApprovedGroupedReceipt(string $paymentId, string $token, FiscalReceiptArtifact $artifact): ReceiptImportItem
    {
        return DB::transaction(function () use ($paymentId, $token, $artifact): ReceiptImportItem {
            $invalid = static function (): never {
                throw ValidationException::withMessages(['receipt' => 'O original não corresponde inequivocamente à composição fiscal aprovada.']);
            };
            $payment = Payment::query()->confirmed()->find($paymentId);
            if (! $payment || ! $payment->bank_statement_id || ! preg_match('/^[a-f0-9]{64}$/D', $token)
                || blank($artifact->externalId) || mb_strlen($artifact->externalId) > 255
                || blank($artifact->number) || mb_strlen($artifact->number) > 100
                || blank($artifact->taxNumber) || $artifact->amountCents <= 0
                || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $artifact->issuedDate)
                || strlen($artifact->pdf) > 10 * 1024 * 1024
                || ! str_starts_with($artifact->pdf, '%PDF-') || ! str_ends_with(trim($artifact->pdf), '%%EOF')) {
                $invalid();
            }
            [$year, $month, $day] = array_map('intval', explode('-', $artifact->issuedDate));
            if (! checkdate($month, $day, $year)) {
                $invalid();
            }
            $date = Carbon::parse($artifact->issuedDate);
            if ($date->toDateString() !== $artifact->issuedDate || $date->isFuture()) {
                $invalid();
            }

            $hash = hash('sha256', $artifact->pdf);
            // Match the duplicate-lock protocol used by manual receipt imports;
            // two different payments cannot reuse one provider document or PDF.
            if (DB::getDriverName() === 'pgsql') {
                foreach (['number:'.$artifact->number, 'hash:'.$hash, 'external:'.$artifact->externalId] as $key) {
                    DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['receipt:'.$key]);
                }
            }
            $approval = app(FiscalGroupedReceiptApprovalService::class);
            $payment = $approval->lockPayment($payment);
            $disk = Storage::disk('local');
            $path = self::BATCH_DIRECTORY.'/grouped-'.$payment->id.'/original.pdf';
            $group = data_get($payment->metadata, 'grouped_fiscal_receipt', []);
            $attempt = data_get($payment->metadata, 'grouped_fiscal_issue', []);
            if (($attempt !== [] && ($attempt['token'] ?? null) !== $token)
                || (filled($attempt['artifact_fingerprint'] ?? null) && ! hash_equals($attempt['artifact_fingerprint'], $artifact->fingerprint()))) {
                $invalid();
            }
            if (filled(data_get($payment->metadata, 'receipt_import_item_id'))) {
                $existing = ReceiptImportItem::query()->find(data_get($payment->metadata, 'receipt_import_item_id'));
                $ids = $group['request_ids'] ?? [];
                $requests = FiscalDocumentRequest::query()->whereIn('id', $ids)->with('invoice')->get();
                if ($existing && $existing->status === ReceiptImportItem::STATUS_IMPORTED
                    && data_get($existing->metadata, 'approval_token') === $token
                    && data_get($existing->metadata, 'external_document_id') === $artifact->externalId
                    && $existing->id === ($group['receipt_item_id'] ?? null)
                    && data_get($existing->metadata, 'payment_ids') === [$payment->id]
                    && $existing->numero_recibo === $artifact->number && $existing->extracted_nif === $artifact->taxNumber
                    && $existing->recibo_emitido_em?->toDateString() === $artifact->issuedDate
                    && (int) round((float) $existing->valor * 100) === $artifact->amountCents
                    && $existing->storage_path === $path && hash_equals($existing->file_hash, $hash)
                    && $disk->exists($path) && hash_equals($hash, hash('sha256', $disk->get($path)))
                    && $ids !== [] && $requests->count() === count($ids)
                    && ! $requests->contains(fn ($row) => $row->status !== FiscalDocumentRequest::STATUS_ISSUED
                        || $row->external_document_id !== $artifact->externalId || $row->external_document_number !== $artifact->number
                        || ! $this->matchesArchivedGroupedObligation($row, $existing, $group, $path))) {
                    return $existing;
                }
                $invalid();
            }

            $invoiceIds = $payment->allocations()->confirmed()->pluck('invoice_id')->filter()->unique();
            $request = FiscalDocumentRequest::query()->whereIn('invoice_id', $invoiceIds)
                ->whereIn('document_type', ['receipt', 'invoice_receipt'])->orderBy('id')->first();
            $preview = $request ? $approval->preview($request) : null;
            $actor = User::query()->find(data_get($payment->metadata, 'grouped_fiscal_approval.approved_by'));
            if (! $preview || ! $preview['approval_current'] || ! $actor
                || $preview['payment_id'] !== $payment->id || ! hash_equals($preview['approval_token'], $token)
                || $preview['total_received_cents'] !== $artifact->amountCents
                || $preview['customer']['tax_number'] !== $artifact->taxNumber) {
                $invalid();
            }

            if (ReceiptImportItem::query()->where(fn ($query) => $query->where('numero_recibo', $artifact->number)
                    ->orWhere('file_hash', $hash))->exists()
                || FiscalDocumentRequest::withTrashed()->where(fn ($query) => $query->where('external_document_id', $artifact->externalId)
                    ->orWhere('external_document_number', $artifact->number))->exists()
                || Invoice::query()->where('numero_recibo', $artifact->number)->exists()) {
                $invalid();
            }
            $links = app(PaidReceiptGroupLinkService::class);
            $candidate = new ReceiptImportItem([
                'invoice_id' => $request->invoice_id, 'user_id' => $payment->user_id,
                'numero_recibo' => $artifact->number, 'recibo_emitido_em' => $artifact->issuedDate,
                'valor' => $artifact->amountCents / 100, 'extracted_nif' => $artifact->taxNumber,
                'metadata' => ['approval_token' => $token],
            ]);
            $groupPreview = $links->preview($candidate, lock: true);
            if (! $groupPreview || $groupPreview['payment_id'] !== $payment->id) {
                $invalid();
            }
            // Stable path: a failed transaction may leave bytes behind, but a
            // retry may only reuse the identical PDF, never replace an original.
            if ($disk->exists($path)) {
                if (! hash_equals($hash, hash('sha256', $disk->get($path)))) {
                    $invalid();
                }
            } elseif (! $disk->put($path, $artifact->pdf, 'private')) {
                throw new RuntimeException('Não foi possível guardar o original agrupado.');
            }
            if (! hash_equals($hash, hash('sha256', $disk->get($path)))) {
                throw new RuntimeException('Não foi possível verificar o original agrupado.');
            }

            $batch = ReceiptImportBatch::query()->create([
                'source_type' => 'provider_archive', 'source_name' => 'wintouch',
                'status' => ReceiptImportBatch::STATUS_COMMITTED,
                'items_count' => 1, 'processed_count' => 1, 'imported_count' => 1,
                'committed_at' => now(), 'committed_by' => $actor->id,
                'metadata' => ['payment_id' => $payment->id, 'automatic' => true],
            ]);
            $item = $batch->items()->create([
                'status' => ReceiptImportItem::STATUS_MATCHED,
                'file_name' => 'original.pdf', 'storage_path' => $path, 'file_hash' => $hash,
                'invoice_id' => $request->invoice_id, 'user_id' => $payment->user_id,
                'numero_recibo' => $artifact->number, 'recibo_emitido_em' => $artifact->issuedDate,
                'valor' => $artifact->amountCents / 100, 'extracted_nif' => $artifact->taxNumber,
                'metadata' => ['approval_token' => $token, 'external_document_id' => $artifact->externalId, 'automatic' => true],
            ]);
            $item->forceFill(['metadata' => array_merge($item->metadata, ['paid_group' => $groupPreview])])->save();
            $links->link($item, $actor, externalDocumentId: $artifact->externalId);
            if ($attempt !== []) {
                $payment->refresh()->forceFill(['metadata' => array_merge((array) $payment->metadata, [
                    'grouped_fiscal_issue' => array_merge($attempt, [
                        'state' => 'completed', 'next_attempt_at' => null, 'reason' => null,
                        'completed_at' => now()->toIso8601String(),
                    ]),
                ])])->save();
            }

            return $item->fresh();
        });
    }

    private function matchesArchivedGroupedObligation(FiscalDocumentRequest $request, ReceiptImportItem $item, array $group, string $path): bool
    {
        if ($request->invoice_id) {
            return $request->invoice?->receipt_import_item_id === $item->id
                && $request->invoice?->recibo_pdf_path === $path;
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

    private function markProviderArchiveComplete(FiscalDocumentRequest $request, ReceiptImportItem $item): void
    {
        if (data_get($request->metadata, 'receipt_archive.state') === 'completed'
            && data_get($request->metadata, 'receipt_archive.receipt_item_id') === $item->id) {
            return;
        }
        $request->forceFill(['metadata' => array_merge((array) $request->metadata, [
            'receipt_archive' => [
                'state' => 'completed',
                'receipt_item_id' => $item->id,
                'archived_at' => now()->toIso8601String(),
                'attempts' => (int) data_get($request->metadata, 'receipt_archive.attempts', 0) + 1,
            ],
        ])])->save();
    }

    public function createBatchFromZip(UploadedFile $zipFile, User $actor, array $options = []): ReceiptImportBatch
    {
        $zip = new ZipArchive();
        $status = $zip->open($zipFile->getRealPath());

        if ($status !== true) {
            throw new RuntimeException('Nao foi possivel abrir o ZIP de recibos.');
        }

        $files = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            if (!str_ends_with(Str::lower($name), '.pdf')) {
                continue;
            }

            $contents = $zip->getFromIndex($index);
            if ($contents === false) {
                continue;
            }

            $files[] = [
                'name' => basename($name),
                'contents' => $contents,
            ];
        }

        $zip->close();

        return $this->createBatchFromPayloads($files, $actor, array_merge($options, [
            'source_type' => 'zip_upload',
            'source_name' => $zipFile->getClientOriginalName(),
        ]));
    }

    public function createBatchFromPendingDirectory(?string $relativeDirectory, User $actor, array $options = []): ReceiptImportBatch
    {
        $directory = trim((string) ($relativeDirectory ?: self::PENDING_DIRECTORY), '/');
        $disk = Storage::disk('local');

        $files = collect($disk->files($directory))
            ->filter(fn (string $path) => str_ends_with(Str::lower($path), '.pdf'))
            ->map(fn (string $path) => [
                'name' => basename($path),
                'contents' => $disk->get($path),
                'original_path' => $path,
            ])
            ->values()
            ->all();

        return $this->createBatchFromPayloads($files, $actor, array_merge($options, [
            'source_type' => 'pending_directory',
            'source_name' => basename($directory),
            'source_path' => $directory,
        ]));
    }

    public function createBatchFromPayloads(array $files, User $actor, array $options = []): ReceiptImportBatch
    {
        return DB::transaction(function () use ($files, $actor, $options) {
            $batch = ReceiptImportBatch::query()->create([
                'source_type' => $options['source_type'] ?? 'manual_upload',
                'source_name' => $options['source_name'] ?? null,
                'source_path' => $options['source_path'] ?? null,
                'status' => ReceiptImportBatch::STATUS_PENDING_REVIEW,
                'created_by' => $actor->id,
                'metadata' => Arr::except($options, ['source_type', 'source_name', 'source_path']),
            ]);

            $processedCount = 0;
            foreach ($files as $file) {
                $item = $this->createItemForPayload($batch, $file);
                if ($item->status !== ReceiptImportItem::STATUS_FAILED) {
                    $processedCount++;
                }
            }

            $batch->forceFill([
                'items_count' => $batch->items()->count(),
                'processed_count' => $processedCount,
                'status' => $processedCount > 0 ? ReceiptImportBatch::STATUS_PROCESSED : ReceiptImportBatch::STATUS_FAILED,
            ])->save();

            return $batch->fresh(['items.user', 'items.invoice']);
        });
    }

    private function createItemForPayload(ReceiptImportBatch $batch, array $file): ReceiptImportItem
    {
        $disk = Storage::disk('local');
        $fileName = (string) ($file['name'] ?? 'recibo.pdf');
        $contents = $file['contents'] ?? null;

        if (!is_string($contents) || $contents === '') {
            return $batch->items()->create([
                'file_name' => $fileName,
                'storage_path' => '',
                'file_hash' => hash('sha256', $fileName.'-missing'),
                'status' => ReceiptImportItem::STATUS_FAILED,
                'failure_reason' => 'Conteudo do PDF vazio ou invalido.',
            ]);
        }

        $hash = hash('sha256', $contents);
        $storedPath = self::BATCH_DIRECTORY.'/'.$batch->id.'/'.$this->sanitizeFileName($fileName);
        $disk->put($storedPath, $contents);
        $absolutePath = $disk->path($storedPath);

        $item = $batch->items()->create([
            'file_name' => $fileName,
            'storage_path' => $storedPath,
            'file_hash' => $hash,
            'status' => ReceiptImportItem::STATUS_PENDING_REVIEW,
            'metadata' => [
                'original_path' => $file['original_path'] ?? null,
            ],
        ]);

        try {
            $text = $this->pdfTextExtractor->extract($absolutePath);
            $extracted = $this->extractReceiptData($text, $fileName);
            $duplicate = $this->resolveDuplicate($item, $hash, $extracted['numero_recibo'] ?? null);

            $item->fill([
                'numero_recibo' => $extracted['numero_recibo'],
                'recibo_emitido_em' => $extracted['recibo_emitido_em'],
                'valor' => $extracted['valor'],
                'extracted_name' => $extracted['extracted_name'],
                'extracted_nif' => $extracted['extracted_nif'],
                'extracted_member_number' => $extracted['extracted_member_number'],
                'extracted_email' => $extracted['extracted_email'],
                'extracted_period_label' => $extracted['extracted_period_label'],
                'extracted_period_start' => $extracted['extracted_period_start'],
                'extracted_period_end' => $extracted['extracted_period_end'],
                'extracted_text' => $text,
                'extraction_payload' => $extracted,
                'duplicate_of_item_id' => $duplicate?->id,
                'status' => $duplicate ? ReceiptImportItem::STATUS_DUPLICATE : ReceiptImportItem::STATUS_PENDING_REVIEW,
                'failure_reason' => $duplicate ? 'Recibo duplicado por hash ou numero de recibo.' : null,
            ]);
            $item->save();

            if (!$duplicate) {
                $item = $this->matchingService->matchItem($item->fresh());
            }
        } catch (Throwable $exception) {
            Log::warning('Receipt import failed during extraction.', [
                'batch_id' => $batch->id,
                'item_id' => $item->id,
                'file_name' => $fileName,
                'error' => $exception->getMessage(),
            ]);

            $item->update([
                'status' => ReceiptImportItem::STATUS_FAILED,
                'failure_reason' => $exception->getMessage(),
            ]);
        }

        return $item->fresh();
    }

    private function resolveDuplicate(ReceiptImportItem $item, string $hash, ?string $receiptNumber): ?ReceiptImportItem
    {
        $duplicate = ReceiptImportItem::query()
            ->whereKeyNot($item->id)
            ->where('file_hash', $hash)
            ->first();

        if ($duplicate) {
            return $duplicate;
        }

        if ($receiptNumber) {
            $duplicate = ReceiptImportItem::query()
                ->whereKeyNot($item->id)
                ->where('numero_recibo', $receiptNumber)
                ->first();

            if ($duplicate) {
                return $duplicate;
            }

            $invoiceId = Invoice::query()->where('numero_recibo', $receiptNumber)->value('id');
            if ($invoiceId) {
                return ReceiptImportItem::query()->firstWhere('invoice_id', $invoiceId);
            }
        }

        return null;
    }

    private function extractReceiptData(string $text, string $fileName): array
    {
        $receiptNumber = $this->match('/recibo\s*(?:n[uú]mero|n\.?[oº°]?)?\s*[:#-]?\s*([A-Z0-9\/-]+)/iu', $text)
            ?? $this->match('/([A-Z]{1,4}[-\/]\d{3,})/', $fileName);
        $issuedAt = $this->parseDate($this->match('/(\d{2}[\/\.-]\d{2}[\/\.-]\d{4}|20\d{2}-\d{2}-\d{2})/', $text));
        $amount = $this->parseAmount($text);
        $periodLabel = $this->extractPeriodLabel($text);
        $periodStart = $this->parsePeriodStart($periodLabel, $issuedAt);

        return [
            'numero_recibo' => $receiptNumber,
            'recibo_emitido_em' => $issuedAt?->toDateString(),
            'valor' => $amount,
            'extracted_name' => $this->match('/(?:cliente|nome|socio|atleta)\s*:?\s*([A-ZÁÀÂÃÉÈÊÍÌÎÓÒÔÕÚÙÛÇ][^\n]+)/iu', $text),
            'extracted_nif' => $this->match('/\b(?:NIF|Contribuinte)\s*:?\s*(\d{9})\b/iu', $text),
            'extracted_member_number' => $this->match('/(?:socio|s[oó]cio|membro)\s*(?:n\.?|numero)?\s*:?\s*([A-Z0-9-]+)/iu', $text),
            'extracted_email' => $this->match('/([A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,})/iu', $text),
            'extracted_period_label' => $periodLabel,
            'extracted_period_start' => $periodStart?->startOfMonth()->toDateString(),
            'extracted_period_end' => $periodStart?->endOfMonth()->toDateString(),
        ];
    }

    private function extractPeriodLabel(string $text): ?string
    {
        $months = ['janeiro', 'fevereiro', 'marco', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
        $normalized = Str::lower(Str::ascii($text));
        preg_match_all('/\b('.implode('|', $months).')\h+(?:de\h+)?(20\d{2})\b/', $normalized, $named, PREG_SET_ORDER);
        $periods = [];
        foreach ($named as $match) {
            $periods[] = sprintf('%s-%02d', $match[2], array_search($match[1], $months, true) + 1);
        }
        preg_match_all('/(?<![\d\/.-])\b(20\d{2})[\/-](0[1-9]|1[0-2])\b(?![\/.-]\d)/', $text, $numeric, PREG_SET_ORDER);
        foreach ($numeric as $match) {
            $periods[] = $match[1].'-'.$match[2];
        }

        return count(array_unique($periods)) > 1 ? 'Vários períodos' : ($periods[0] ?? null);
    }

    private function parsePeriodStart(?string $label, ?Carbon $fallback): ?Carbon
    {
        if ($label === null) {
            return $fallback?->copy()->startOfMonth();
        }

        return $label === 'Vários períodos' ? null : Carbon::createFromFormat('!Y-m', $label);
    }

    private function parseAmount(string $text): ?float
    {
        preg_match_all('/(?<![\d.,])((?:\d{1,3}(?:[.\h]\d{3})+|\d+),\d{2}|\d+\.\d{2})(?![\d.,])\s*(?:EUR|€)?/iu', $text, $matches);
        $values = collect($matches[1] ?? [])
            ->map(function (string $value): float {
                $normalized = preg_replace('/\s/u', '', $value);
                if (str_contains($normalized, ',')) {
                    $normalized = str_replace('.', '', $normalized);
                    $normalized = str_replace(',', '.', $normalized);
                }

                return round((float) $normalized, 2);
            })
            ->filter(fn (float $value) => $value > 0)
            ->values();

        // Multiple amounts need review. A maximum may be the gross value before discounts.
        return $values->unique()->count() === 1 ? $values->first() : null;
    }

    private function parseDate(?string $value): ?Carbon
    {
        if (!$value) {
            return null;
        }

        foreach (['d/m/Y', 'd-m-Y', 'd.m.Y', 'Y-m-d'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
                if ($date && $date->format($format) === $value) {
                    return $date;
                }
            } catch (Throwable) {
            }
        }

        return null;
    }

    private function match(string $pattern, string $subject): ?string
    {
        if (!preg_match($pattern, $subject, $matches)) {
            return null;
        }

        $value = trim((string) ($matches[1] ?? ''));

        return $value !== '' ? $value : null;
    }

    private function sanitizeFileName(string $fileName): string
    {
        $extension = pathinfo($fileName, PATHINFO_EXTENSION) ?: 'pdf';
        $name = pathinfo($fileName, PATHINFO_FILENAME);

        return Str::slug($name).'-'.Str::random(8).'.'.Str::lower($extension);
    }
}