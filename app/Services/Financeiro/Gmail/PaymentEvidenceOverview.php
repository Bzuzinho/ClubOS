<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use App\Models\PaymentEmailEvidence;
use Illuminate\Support\Facades\Schema;

final class PaymentEvidenceOverview
{
    public function read(): array
    {
        $available = Schema::hasTable('payment_email_evidence');
        $items = $available ? PaymentEmailEvidence::query()->orderByDesc('received_at')->limit(20)
            ->get(['id', 'received_at', 'subject', 'status', 'reason', 'proof'])
            ->map(fn (PaymentEmailEvidence $item): array => [
                'id' => $item->id,
                'received_at' => $item->received_at->toIso8601String(),
                'subject' => $item->subject,
                'status' => $item->status,
                'reason' => $item->reason,
                'amount_cents' => $item->proof['amount_cents'] ?? null,
            ])->all() : [];

        return [
            'available' => $available,
            'enabled' => (bool) config('payment_evidence.gmail_enabled'),
            'total' => $available ? PaymentEmailEvidence::query()->count() : null,
            'waiting_statement' => $available ? PaymentEmailEvidence::query()->where('status', 'waiting_statement')->count() : null,
            'auto_reconcile_enabled' => (bool) config('payment_evidence.auto_reconcile_enabled'),
            'reconciled' => $available ? PaymentEmailEvidence::query()->where('status', 'reconciled')->count() : null,
            'bank_candidates' => $available ? PaymentEmailEvidence::query()->where('status', 'bank_candidate')->count() : null,
            'items' => $items,
        ];
    }
}
