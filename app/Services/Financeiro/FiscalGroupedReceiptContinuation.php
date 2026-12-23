<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Jobs\Financeiro\ContinueGroupedFiscalReceipt;
use App\Models\FiscalDocumentRequest;
use App\Models\Payment;
use App\Services\Financeiro\FiscalProvider\GroupedFiscalReceiptProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** One durable provider operation per approved bank payment. */
final class FiscalGroupedReceiptContinuation
{
    public function __construct(private readonly FiscalGroupedReceiptApprovalService $approval, private readonly ReceiptImportService $archive) {}

    public function enabled(): bool
    {
        return config('fiscal.operation_mode') === 'provider_api'
            && (bool) config('fiscal.auto_grouped_receipt_enabled', false)
            && app()->bound(GroupedFiscalReceiptProvider::class);
    }

    public function dispatch(int $limit = 25): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $count = 0;
        $query = Payment::query()->confirmed()->whereNotNull('metadata->grouped_fiscal_approval->token')
            ->whereNull('metadata->receipt_import_item_id')
            ->where(fn ($query) => $query->whereNull('metadata->grouped_fiscal_issue->state')
                ->orWhereIn('metadata->grouped_fiscal_issue->state', ['running', 'retrying']));
        foreach ($query->lazyById(100) as $payment) {
            $attempt = data_get($payment->metadata, 'grouped_fiscal_issue', []);
            if ($this->due($attempt)) {
                ContinueGroupedFiscalReceipt::dispatch($payment->id);
                if (++$count >= max(1, min(100, $limit))) {
                    break;
                }
            }
        }

        return $count;
    }

    public function continuePayment(string $paymentId): void
    {
        if (! $this->enabled()) {
            return;
        }
        $reservation = $this->reserve($paymentId);
        if (! $reservation) {
            return;
        }
        try {
            // The reservation is already committed before any external call.
            $artifact = app(GroupedFiscalReceiptProvider::class)->issueGroupedReceiptIdempotently(
                $reservation['payload'], $reservation['key']
            );
        } catch (Throwable) {
            $this->fail($paymentId, $reservation, 'provider_unavailable', retryable: true);

            return;
        }
        try {
            $this->archive->archiveApprovedGroupedReceipt($paymentId, $reservation['token'], $artifact);
        } catch (ValidationException) {
            $this->fail($paymentId, $reservation, 'original_or_approval_mismatch', retryable: false);
        } catch (Throwable) {
            $this->fail($paymentId, $reservation, 'archive_unavailable', retryable: true);
        }
    }

    private function reserve(string $paymentId): ?array
    {
        return DB::transaction(function () use ($paymentId): ?array {
            $payment = Payment::query()->confirmed()->find($paymentId);
            if (! $payment || ! $payment->bank_statement_id) {
                return null;
            }
            $payment = $this->approval->lockPayment($payment);
            $previous = data_get($payment->metadata, 'grouped_fiscal_issue', []);
            if (! $this->enabled() || blank(data_get($payment->metadata, 'grouped_fiscal_approval.token'))
                || filled(data_get($payment->metadata, 'receipt_import_item_id'))
                || ! $this->due($previous)) {
                return null;
            }
            $ids = $payment->allocations()->confirmed()->pluck('invoice_id')->filter()->unique();
            $request = FiscalDocumentRequest::query()->whereIn('invoice_id', $ids)
                ->whereIn('document_type', ['receipt', 'invoice_receipt'])->orderBy('id')->first();
            $preview = $request ? $this->approval->preview($request) : null;
            if (! $preview || ! $preview['approval_current'] || $preview['payment_id'] !== $payment->id
                || (isset($previous['token']) && $previous['token'] !== $preview['approval_token'])) {
                $this->state($payment, $previous === [] ? [
                    'state' => 'needs_review', 'reason' => 'approval_changed_before_submission',
                    'attempts' => 0, 'next_attempt_at' => null, 'review_requested_at' => now()->toIso8601String(),
                ] : array_merge($previous, ['state' => 'needs_review', 'reason' => 'approval_changed', 'next_attempt_at' => null]));

                return null;
            }
            $token = $preview['approval_token'];
            $payload = [
                'payment_id' => $payment->id,
                'document_type' => $request->document_type,
                'customer' => $preview['customer'],
                'payment_date' => $payment->payment_date->toDateString(),
                'amount_cents' => $preview['total_received_cents'],
                'lines' => array_map(fn ($line) => [
                    'article' => $line['requested_article'], 'description' => $line['description'],
                    'amount_cents' => $line['amount_cents'],
                ], $preview['lines']),
            ];
            $fingerprint = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $attempts = (int) ($previous['attempts'] ?? 0);
            if ($attempts >= 3 || (isset($previous['fingerprint']) && $previous['fingerprint'] !== $fingerprint)) {
                $this->state($payment, array_merge($previous, ['state' => 'needs_review', 'reason' => 'attempt_limit_or_payload_changed', 'next_attempt_at' => null]));

                return null;
            }
            $key = 'clubos-grouped-fiscal-'.$payment->id;
            $requestIds = collect($preview['lines'])->pluck('fiscal_request_id')->filter()->unique()->sort()->values()->all();
            $requests = FiscalDocumentRequest::query()->whereIn('id', $requestIds)->orderBy('id')->get();
            if ($requests->count() !== count($requestIds) || $requestIds === []
                || $requests->contains(fn ($row) => filled(data_get($row->metadata, 'grouped_issue.token'))
                    && data_get($row->metadata, 'grouped_issue.token') !== $token)) {
                $this->state($payment, array_merge($previous, [
                    'state' => 'needs_review', 'reason' => 'reservation_conflict', 'next_attempt_at' => null,
                ]));

                return null;
            }
            foreach ($requests as $row) {
                $row->forceFill(['metadata' => array_merge((array) $row->metadata, [
                    'grouped_issue' => ['payment_id' => $payment->id, 'token' => $token],
                ])])->save();
            }
            $attempt = [
                'state' => 'running', 'key' => $key, 'token' => $token, 'fingerprint' => $fingerprint,
                'attempts' => $attempts + 1, 'last_attempt_at' => now()->toIso8601String(),
                'next_attempt_at' => now()->addMinutes(15)->toIso8601String(),
            ];
            $this->state($payment, $attempt);

            return $attempt + ['payload' => $payload];
        }, 3);
    }

    private function due(array $attempt): bool
    {
        return in_array($attempt['state'] ?? null, [null, 'running', 'retrying'], true)
            && (! filled($attempt['next_attempt_at'] ?? null) || Carbon::parse($attempt['next_attempt_at'])->lte(now()));
    }

    private function fail(string $paymentId, array $reservation, string $reason, bool $retryable): void
    {
        DB::transaction(function () use ($paymentId, $reservation, $reason, $retryable): void {
            $payment = Payment::query()->lockForUpdate()->find($paymentId);
            $attempt = data_get($payment?->metadata, 'grouped_fiscal_issue', []);
            if (! $payment || ($attempt['state'] ?? null) !== 'running'
                || ($attempt['attempts'] ?? null) !== $reservation['attempts']
                || ($attempt['token'] ?? null) !== $reservation['token']) {
                return;
            }
            $retry = $retryable && $attempt['attempts'] < 3;
            $this->state($payment, array_merge($attempt, [
                'state' => $retry ? 'retrying' : 'needs_review', 'reason' => $reason,
                'next_attempt_at' => $retry ? now()->addMinutes(5 * $attempt['attempts'])->toIso8601String() : null,
            ]));
        }, 3);
    }

    private function state(Payment $payment, array $state): void
    {
        $payment->forceFill(['metadata' => array_merge((array) $payment->metadata, ['grouped_fiscal_issue' => $state])])->save();
    }
}
