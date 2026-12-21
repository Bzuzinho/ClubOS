<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Jobs\Financeiro\ArchiveIssuedFiscalReceipt;
use App\Models\FiscalDocumentRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Retry retrieval independently from issuance; this path never calls issueReceipt. */
final class FiscalReceiptArchiveContinuation
{
    public function __construct(
        private readonly FiscalDocumentRequestProcessingService $processor,
        private readonly ReceiptImportService $receipts,
    ) {}

    private function enabled(): bool
    {
        return config('fiscal.operation_mode') === 'provider_api'
            && (bool) config('fiscal.auto_archive_enabled', false);
    }

    private function eligible(FiscalDocumentRequest $request): bool
    {
        $state = data_get($request->metadata, 'receipt_archive.state');
        $next = data_get($request->metadata, 'receipt_archive.next_attempt_at');

        return $request->status === FiscalDocumentRequest::STATUS_ISSUED
            && data_get($request->metadata, 'automatic_issue.state') === 'completed'
            && in_array($state, [null, 'retrying'], true)
            && (int) data_get($request->metadata, 'receipt_archive.attempts', 0) < 3
            && (! $next || Carbon::parse($next)->lte(now()));
    }

    public function dispatch(int $limit = 25): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $count = 0;
        $query = FiscalDocumentRequest::query()->issued()
            ->where('metadata->automatic_issue->state', 'completed')
            ->where(fn ($query) => $query->whereNull('metadata->receipt_archive->state')
                ->orWhere('metadata->receipt_archive->state', 'retrying'));
        foreach ($query->lazyById(100) as $request) {
            if ($this->eligible($request) && $this->processor->receiptArtifactProvider($request->provider)) {
                ArchiveIssuedFiscalReceipt::dispatch($request->id);
                if (++$count >= max(1, min(100, $limit))) {
                    break;
                }
            }
        }

        return $count;
    }

    public function archive(string $id): void
    {
        if (! $this->enabled()) {
            return;
        }
        $request = FiscalDocumentRequest::query()->find($id);
        if (! $request || ! $this->eligible($request)) {
            return;
        }
        $provider = $this->processor->receiptArtifactProvider($request->provider);
        if (! $provider) {
            return;
        }
        if (! filled($request->external_document_id)) {
            $this->recordFailure($id, false);

            return;
        }
        try {
            // No arbitrary URL from a receipt or email is fetched here.
            $artifact = $provider->fetchIssuedReceipt($request->external_document_id);
            if ($this->enabled()) {
                $this->receipts->archiveIssuedReceipt($id, $artifact);
            }
        } catch (ValidationException) {
            $this->recordFailure($id, false);
        } catch (Throwable) {
            // Only retrieval is retried. Never expose the provider response,
            // credentials, PDF or personal data in operational metadata.
            $this->recordFailure($id, true);
        }
    }

    private function recordFailure(string $id, bool $retryable): void
    {
        DB::transaction(function () use ($id, $retryable): void {
            $request = FiscalDocumentRequest::query()->lockForUpdate()->find($id);
            if (! $request || ! $this->eligible($request)) {
                return;
            }
            $attempts = (int) data_get($request->metadata, 'receipt_archive.attempts', 0) + 1;
            $retry = $retryable && $attempts < 3;
            $request->forceFill(['metadata' => array_merge((array) $request->metadata, [
                'receipt_archive' => [
                    'state' => $retry ? 'retrying' : 'needs_review',
                    'attempts' => $attempts,
                    'last_attempt_at' => now()->toIso8601String(),
                    'next_attempt_at' => $retry ? now()->addMinutes(5 * $attempts)->toIso8601String() : null,
                    'reason' => $retryable ? 'original_unavailable' : 'original_identity_mismatch',
                ],
            ])])->save();
            // The document stays issued even when its PDF is unavailable.
        });
    }
}
