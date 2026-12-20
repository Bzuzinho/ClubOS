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
    public const PAGE_SIZE = 20;

    public function read(int $page = 1): array
    {
        $available = Schema::hasTable('payment_email_evidence');
        $counts = $available ? PaymentEmailEvidence::query()->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')->pluck('aggregate', 'status')->map(fn ($count) => (int) $count) : collect();
        $waiting = (int) $counts->get('waiting_statement', 0);
        $reconciled = (int) $counts->get('reconciled', 0);
        $total = (int) $counts->sum();
        $open = $total - $waiting - $reconciled;
        $lastPage = max(1, (int) ceil($open / self::PAGE_SIZE));
        $page = min(max(1, $page), $lastPage);
        $fields = ['id', 'received_at', 'subject', 'status', 'reason', 'proof', 'candidate_bank_statement_id'];
        // Operational queue and recent activity are separate. A recent completed
        // message must never displace an old, still unresolved case.
        $recent = $available ? PaymentEmailEvidence::query()->orderByDesc('received_at')->orderByDesc('id')
            ->limit(self::PAGE_SIZE)->get($fields) : collect();
        $work = $available ? PaymentEmailEvidence::query()->whereNotIn('status', ['waiting_statement', 'reconciled'])
            ->orderBy('received_at')->orderBy('id')->forPage($page, self::PAGE_SIZE)->get($fields) : collect();
        $records = $recent->concat($work)->unique('id');
        $bankIds = $records->pluck('candidate_bank_statement_id')->filter()->unique()->values();
        $banks = $bankIds->isEmpty() ? collect() : BankStatement::query()->whereIn('id', $bankIds)
            ->where('conta', (string) config('payment_evidence.statement_account'))->get()->keyBy('id');
        $items = $records->mapWithKeys(fn (PaymentEmailEvidence $item): array => [$item->id => [
                'id' => $item->id,
                'received_at' => $item->received_at->toIso8601String(),
                'subject' => $item->subject,
                'status' => $item->status,
                'reason' => $item->reason,
                'amount_cents' => $item->proof['amount_cents'] ?? null,
                'proof_date' => $item->proof['date'] ?? null,
                'proof_reference' => $item->proof['reference'] ?? null,
                'bank_review' => $this->bankReview($banks->get($item->candidate_bank_statement_id)),
            ]]);

        return [
            'available' => $available,
            'enabled' => (bool) config('payment_evidence.gmail_enabled'),
            'total' => $available ? $total : null,
            'waiting_statement' => $available ? $waiting : null,
            'open_count' => $available ? $open : null,
            'work_page' => $page,
            'work_last_page' => $lastPage,
            'auto_reconcile_enabled' => (bool) config('payment_evidence.auto_reconcile_enabled'),
            'auto_known_payer_enabled' => (bool) config('payment_evidence.auto_reconcile_enabled') && (bool) config('payment_evidence.auto_known_payer_enabled'),
            'reconciled' => $available ? $reconciled : null,
            'bank_candidates' => $available ? (int) $counts->get('bank_candidate', 0) : null,
            'items' => $recent->map(fn (PaymentEmailEvidence $item): array => $items->get($item->id))->all(),
            'work_items' => $work->map(fn (PaymentEmailEvidence $item): array => $items->get($item->id))->all(),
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
