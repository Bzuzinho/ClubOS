<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use App\Models\BankReconciliationAlias;
use App\Models\BankReconciliationSuggestion;
use App\Models\BankStatement;
use App\Models\PaymentEmailEvidence;
use App\Services\Financeiro\BankAliasNormalizer;
use App\Services\Financeiro\BankDescriptionParser;
use App\Services\Financeiro\ReconciliationAliasService;
use Illuminate\Support\Facades\Schema;

final class PaymentEvidenceOverview
{
    public function read(): array
    {
        $available = Schema::hasTable('payment_email_evidence');
        $records = $available ? PaymentEmailEvidence::query()->orderByDesc('received_at')->limit(20)
            ->get(['id', 'received_at', 'subject', 'status', 'reason', 'proof', 'candidate_bank_statement_id']) : collect();
        $bankIds = $records->pluck('candidate_bank_statement_id')->filter()->unique()->values();
        $banks = $bankIds->isEmpty() ? collect() : BankStatement::query()->whereIn('id', $bankIds)
            ->where('conta', (string) config('payment_evidence.statement_account'))->get()->keyBy('id');
        $items = $records->map(fn (PaymentEmailEvidence $item): array => [
                'id' => $item->id,
                'received_at' => $item->received_at->toIso8601String(),
                'subject' => $item->subject,
                'status' => $item->status,
                'reason' => $item->reason,
                'amount_cents' => $item->proof['amount_cents'] ?? null,
                'proof_date' => $item->proof['date'] ?? null,
                'proof_reference' => $item->proof['reference'] ?? null,
                'bank_review' => $this->bankReview($banks->get($item->candidate_bank_statement_id)),
            ])->all();

        return [
            'available' => $available,
            'enabled' => (bool) config('payment_evidence.gmail_enabled'),
            'total' => $available ? PaymentEmailEvidence::query()->count() : null,
            'waiting_statement' => $available ? PaymentEmailEvidence::query()->where('status', 'waiting_statement')->count() : null,
            'auto_reconcile_enabled' => (bool) config('payment_evidence.auto_reconcile_enabled'),
            'auto_known_payer_enabled' => (bool) config('payment_evidence.auto_reconcile_enabled') && (bool) config('payment_evidence.auto_known_payer_enabled'),
            'reconciled' => $available ? PaymentEmailEvidence::query()->where('status', 'reconciled')->count() : null,
            'bank_candidates' => $available ? PaymentEmailEvidence::query()->where('status', 'bank_candidate')->count() : null,
            'items' => $items,
        ];
    }
    /** Confirmed aliases are displayed as context only; not authority to settle this evidence. */
    private function bankReview(?BankStatement $bank): ?array
    {
        if (! $bank) {
            return null;
        }
        $parser = app(BankDescriptionParser::class);
        $payer = $parser->extractAliasAfterDe((string) $bank->descricao);
        $normalized = app(BankAliasNormalizer::class)->normalize($payer);
        $normalizedAlias = $parser->normalizeAlias($payer);
        $targets = collect();
        if ($normalized !== '') {
            $targets = BankReconciliationAlias::query()->where('is_confirmed', true)
                ->whereIn('type', ['payer_name', 'description_text'])
                ->where(fn ($query) => $query->whereNull('source')->orWhere('source', 'not like', ReconciliationAliasService::DISABLED_SOURCE_PREFIX.'%'))
                ->where(fn ($query) => $query->where('normalized_value', $normalized)->orWhere('normalized_alias', $normalizedAlias))
                ->with(['user:id,name', 'family:id,nome,ativo'])
                ->get()
                ->filter(fn ($alias) => $alias->family_id ? $alias->family?->ativo : $alias->user !== null)
                ->unique(fn ($alias) => $alias->family_id ? 'family:'.$alias->family_id : 'user:'.$alias->user_id)
                ->values();
        }
        $target = $targets->count() === 1 ? $targets->first() : null;
        $proposals = $bank->availableForReceipt() > 0
            ? $bank->suggestions()->where('status', BankReconciliationSuggestion::STATUS_SUGGESTED)
                ->where('score', '>', 0)->with(['user:id,name', 'family:id,nome'])
                ->orderByDesc('score')->orderBy('id')->limit(3)->get()
                ->map(fn (BankReconciliationSuggestion $proposal): array => [
                    'id' => $proposal->id,
                    'target' => $proposal->family?->nome ?? $proposal->user?->name,
                    'allocated_cents' => (int) round((float) $proposal->total_allocated_amount * 100),
                    'unallocated_cents' => (int) round((float) $proposal->unallocated_amount * 100),
                    'explanation' => $proposal->explanation,
                ])->all()
            : [];

        return [
            'id' => $bank->id,
            'proposals' => $proposals,
            'date' => $bank->data_movimento->toDateString(),
            'description' => $bank->descricao,
            'amount_cents' => (int) round((float) $bank->valor * 100),
            'available_cents' => (int) round($bank->availableForReceipt() * 100),
            'confirmed_payer_target' => $target ? ($target->family_id ? $target->family?->nome : $target->user?->name) : null,
            'payer_ambiguous' => $targets->count() > 1,
        ];
    }
}
