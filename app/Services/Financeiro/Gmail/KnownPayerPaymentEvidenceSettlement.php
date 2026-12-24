<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use App\Models\BankReconciliationAlias;
use App\Models\BankReconciliationSuggestion;
use App\Models\BankStatement;
use App\Models\Familia;
use App\Models\FamiliaUser;
use App\Models\FinancialEntry;
use App\Models\FiscalDocumentRequest;
use App\Models\Invoice;
use App\Models\MapaConciliacao;
use App\Models\Movement;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentEmailEvidence;
use App\Models\User;
use App\Services\Financeiro\BankAliasNormalizer;
use App\Services\Financeiro\BankDescriptionParser;
use App\Services\Financeiro\BankReconciliationSuggestionService;
use App\Services\Financeiro\FinancialSettlementService;
use App\Services\Financeiro\MaterialSaleService;
use App\Services\Financeiro\ReconciliationAliasService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An intentionally limited second autonomous path. Each independent guard
 * must pass; a score alone, an email or a same-amount match never authorises settlement.
 */
final class KnownPayerPaymentEvidenceSettlement
{
    public function __construct(
        private readonly BankAliasNormalizer $normalizer,
        private readonly BankDescriptionParser $parser,
        private readonly BankReconciliationSuggestionService $suggestions,
        private readonly FinancialSettlementService $settlement,
    ) {}

    public function reconcile(): int
    {
        if (! config('payment_evidence.gmail_enabled')
            || ! config('payment_evidence.auto_reconcile_enabled')
            || ! config('payment_evidence.auto_known_payer_enabled')) {
            return 0;
        }

        $count = 0;
        PaymentEmailEvidence::query()->where('status', 'review_bank')->where('reason', 'same_date_amount_review')
            ->whereNull('settled_payment_id')->whereNotNull('candidate_bank_statement_id')
            ->chunkById(50, function ($records) use (&$count): void {
                foreach ($records as $record) {
                    try {
                        $count += (int) DB::transaction(fn (): bool => $this->settle($record->id));
                    } catch (ValidationException) {
                        // Canonical transaction failed and rolled back. Leave the proposal to the operator.
                    }
                }
            });

        return $count;
    }

    private function settle(string $id): bool
    {
        $item = PaymentEmailEvidence::query()->lockForUpdate()->findOrFail($id);
        $proof = $item->proof;
        $document = ($proof['source'] ?? null) === 'attachment';
        if ($item->status !== 'review_bank' || $item->reason !== 'same_date_amount_review'
            || $item->settled_payment_id || ! $item->proof_fingerprint || ! is_array($proof)
            || (isset($proof['source']) && ! $document) || ! is_int($proof['amount_cents'] ?? null)
            || $proof['amount_cents'] <= 0 || ! is_string($proof['date'] ?? null)
            || ! is_string($proof['reference'] ?? null)) {
            return false;
        }
        // Authorise this expansion independently of the already deployed exact-reference path.
        if ($document && (! config('payment_evidence.auto_document_known_payer_enabled')
            || ! DocumentPaymentEvidenceAuthorization::allows($proof, $item->proof_fingerprint))) {
            return false;
        }
        $account = trim((string) config('payment_evidence.statement_account'));
        $cents = $proof['amount_cents'];
        $bank = BankStatement::query()->lockForUpdate()->find($item->candidate_bank_statement_id);
        if (! $bank || $account === '' || $bank->conta !== $account
            || $bank->data_movimento->toDateString() !== $proof['date']
            || (int) round((float) $bank->valor * 100) !== $cents
            || (int) round($bank->availableForReceipt() * 100) !== $cents
            || BankStatement::query()->where('conta', $account)
                ->whereDate('data_movimento', '>=', $bank->data_movimento->copy()->subDays(3)->toDateString())
                ->whereDate('data_movimento', '<=', $bank->data_movimento->copy()->addDays(7)->toDateString())
                ->where('valor', number_format($cents / 100, 2, '.', ''))->whereKeyNot($bank->id)->exists()
            || PaymentEmailEvidence::query()->whereKeyNot($item->id)
                ->where(fn ($query) => $query->where('candidate_bank_statement_id', $bank->id)
                    ->orWhere('proof_fingerprint', $item->proof_fingerprint))->exists()
            || Payment::query()->where('bank_statement_id', $bank->id)->exists()
            || MapaConciliacao::query()->where('extrato_id', $bank->id)->exists()) {
            return false;
        }

        $payer = $this->parser->extractAliasAfterDe((string) $bank->descricao);
        $normalized = $this->normalizer->normalize($payer);
        $normalizedAlias = $this->parser->normalizeAlias($payer);
        if ($normalized === '' || count(explode(' ', $normalized)) < 2) {
            return false;
        }
        $aliases = BankReconciliationAlias::query()->where('is_confirmed', true)
            ->whereIn('type', ['payer_name', 'description_text'])
            ->where(fn ($query) => $query->whereNull('source')->orWhere('source', 'not like', ReconciliationAliasService::DISABLED_SOURCE_PREFIX.'%'))
            ->where(fn ($query) => $query->where('normalized_value', $normalized)->orWhere('normalized_alias', $normalizedAlias))
            ->lockForUpdate()->get();
        $userIds = $aliases->pluck('user_id')->filter()->unique()->values();
        if ($aliases->isEmpty()
            || ! $aliases->contains(fn ($alias) => $alias->source === 'learned_from_reconciliation' && filled($alias->created_by))) {
            return false;
        }

        $familyIds = $aliases->pluck('family_id')->filter()->unique()->values();
        $family = null;
        $reference = $this->normalizer->normalize($proof['reference']);
        if ($familyIds->isNotEmpty()) {
            // Every exact alias must point to the same explicitly stored family.
            // A user-only alias or an overlapping membership makes the scope uncertain.
            if ($familyIds->count() !== 1 || $aliases->contains(fn ($alias) => ! $alias->family_id)) {
                return false;
            }
            $family = Familia::query()->lockForUpdate()->find($familyIds->first());
            if (! $family || ! $family->ativo) {
                return false;
            }
            $memberIds = FamiliaUser::query()->where('familia_id', $family->id)
                ->orderBy('id')->lockForUpdate()->pluck('user_id')->unique()->values();
            if ($memberIds->isEmpty() || $userIds->diff($memberIds)->isNotEmpty()
                || FamiliaUser::query()->whereIn('user_id', $memberIds)->where('familia_id', '!=', $family->id)->exists()) {
                return false;
            }
            $name = $this->normalizer->normalize($family->nome);
            // No member-specific or singular purpose may authorise family-wide settlement.
            $single = false;
            $multiple = in_array($reference, ['MENSALIDADES', 'MENSALIDADES '.$name, $name.' MENSALIDADES'], true);
        } else {
            if ($userIds->count() !== 1 || $aliases->contains(fn ($alias) => ! $alias->user_id)) {
                return false;
            }
            $user = User::query()->find($userIds->first());
            if (! $user || $user->families()->exists()) {
                return false;
            }
            $memberIds = $userIds;
            $name = $this->normalizer->normalize($user->name);
            $single = in_array($reference, ['MENSALIDADE', 'MENSALIDADE '.$name, $name.' MENSALIDADE'], true);
            $multiple = in_array($reference, ['MENSALIDADES', 'MENSALIDADES '.$name, $name.' MENSALIDADES'], true);
        }
        if ($document && $bank->suggestions()->where('status', BankReconciliationSuggestion::STATUS_REJECTED)->exists()) {
            return false;
        }
        if (! $single && ! $multiple) {
            // The documentary expansion requires its own opt-in; the same
            // canonical mixed allocation requires an exact total unless an
            // independently authorised credit is safe.
            if ($document && ! config('payment_evidence.auto_document_mixed_enabled')) {
                return false;
            }

            $categories = $this->mixedCategories($reference, $family !== null);
            if ($categories === []) {
                return false;
            }

            // Keep mixed credits within the existing grouped fiscal approval
            // scope: one holder, fully paid invoices, no independent entries.
            $allowMixedCredit = ! $family && ! in_array('inscricao', $categories, true)
                && config('payment_evidence.auto_mixed_credit_enabled')
                && (! $document || config('payment_evidence.auto_document_credit_enabled'));
            $payment = $this->settleMixed(
                $bank, $memberIds->all(), $userIds->all(), $family, $categories, $cents,
                allowMixedCredit: $allowMixedCredit,
            );

            return $payment ? $this->closeEvidence($item, $payment) : false;
        }
        // A residual proposal is not enough on its own. Only complete monthly
        // debt, with no other eligible obligations, may become a credit.
        if ((! $document || config('payment_evidence.auto_document_credit_enabled'))
            && $bank->suggestions()->where('status', BankReconciliationSuggestion::STATUS_SUGGESTED)
                ->where('unallocated_amount', '>', 0)->exists()) {
            $payment = $this->settleMixed(
                $bank, $memberIds->all(), $userIds->all(), $family, ['mensalidade'], $cents,
                creditMinimumInvoices: $single ? 1 : 2,
            );
            if ($payment) {
                return $this->closeEvidence($item, $payment);
            }
        }

        $proposalRows = $bank->suggestions()->where('status', BankReconciliationSuggestion::STATUS_SUGGESTED)
            ->lockForUpdate()->limit(2)->get();
        $proposal = $proposalRows->count() === 1 ? $proposalRows->first() : null;
        $allocations = $proposal?->suggested_allocations ?? [];
        if (! $proposal || $proposal->family_id !== $family?->id
            || ($family
                ? ($proposal->user_id && ! $userIds->contains($proposal->user_id))
                : $proposal->user_id !== $memberIds->first())
            || (int) $proposal->score !== 100
            || ! array_intersect(['confirmed_alias', 'repository_match'], $proposal->matched_rules ?? [])
            || in_array('ambiguous_candidates', $proposal->matched_rules ?? [], true)
            || (int) round((float) $proposal->unallocated_amount * 100) !== 0
            || (int) round((float) $proposal->total_bank_amount * 100) !== $cents
            || ($single ? count($allocations) !== 1 : count($allocations) < 2)
            || data_get($proposal->metadata, 'target_type') === 'legacy_paid_invoice') {
            return false;
        }

        // Accept only a complete, one-to-one allocation of all monthly debt
        // through the bank month. Do not select a subset or guess the periods.
        $amounts = [];
        foreach ($allocations as $allocation) {
            if (empty($allocation['invoice_id']) || ! is_string($allocation['invoice_id'])
                || isset($amounts[$allocation['invoice_id']])
                || ! empty($allocation['movement_id']) || ! empty($allocation['financial_entry_id'])
                || ! is_numeric($allocation['amount'] ?? null)) {
                return false;
            }
            $amount = (int) round((float) $allocation['amount'] * 100);
            if ($amount <= 0) {
                return false;
            }
            $amounts[$allocation['invoice_id']] = $amount;
        }
        if (array_sum($amounts) !== $cents) {
            return false;
        }

        $month = $bank->data_movimento->format('Y-m');
        $invoices = Invoice::query()->whereIn('user_id', $memberIds)->where('tipo', 'mensalidade')
            ->where('oculta', false)->whereIn('estado_pagamento', ['pendente', 'vencido', 'parcial'])
            ->where(fn ($query) => $query->whereNull('mes')->orWhere('mes', '<=', $month))
            ->orderBy('id')->lockForUpdate()->limit(count($amounts) + 1)->get();
        if ($invoices->count() !== count($amounts)
            || $invoices->unique(fn (Invoice $invoice) => $invoice->user_id.'|'.$invoice->mes)->count() !== $invoices->count()) {
            return false;
        }
        foreach ($invoices as $invoice) {
            if (! isset($amounts[$invoice->id]) || ! $invoice->mes
                || ! $this->untouchedInvoice($invoice, $amounts[$invoice->id])
                || ($document && (! $invoice->data_emissao || ! $invoice->data_fatura
                    || $invoice->data_emissao->toDateString() > $proof['date']
                    || $invoice->data_fatura->toDateString() > $proof['date']))) {
                return false;
            }
        }

        $payment = $this->suggestions->confirmSuggestion($proposal, null, [
            'create_credit' => false,
            'learn_alias' => false,
        ]);

        return $this->closeEvidence($item, $payment);
    }

    private function closeEvidence(PaymentEmailEvidence $item, Payment $payment): bool
    {
        $hasCredit = $payment->credits()->exists();
        $payment->forceFill(['metadata' => array_merge((array) $payment->metadata, [
            'payment_email_evidence_id' => $item->id,
            'alias_learning_skipped' => true,
            'manual_credit_review' => $hasCredit,
        ])])->save();
        $item->fill([
            'settled_payment_id' => $payment->id,
            'status' => 'reconciled',
            'reason' => 'known_payer_payment_confirmed',
        ])->save();

        return true;
    }

    /** Recognise only an explicit list of supported obligation categories. */
    private function mixedCategories(string $reference, bool $family): array
    {
        $parts = array_values(array_filter(explode(' ', $reference), fn (string $word): bool => $word !== 'E'));
        $categories = [];
        foreach ($parts as $word) {
            $category = match ($word) {
                'MENSALIDADE' => $family ? null : 'mensalidade',
                'MENSALIDADES' => 'mensalidade',
                'INSCRICAO', 'INSCRICOES' => 'inscricao',
                'MATERIAL' => 'material',
                default => null,
            };
            if (! $category || in_array($category, $categories, true)) {
                return [];
            }
            $categories[] = $category;
        }

        return count($categories) >= 2 && in_array('mensalidade', $categories, true) ? $categories : [];
    }

    /**
     * A mixed payment may have several partial proposals for the same scope.
     * Use the canonical assisted eligibility list, not the proposal score or
     * an amount-based subset search, and require every explicitly named debt.
     */
    private function settleMixed(
        BankStatement $bank,
        array $memberIds,
        array $aliasUserIds,
        ?Familia $family,
        array $categories,
        int $cents,
        ?int $creditMinimumInvoices = null,
        bool $allowMixedCredit = false,
    ): ?Payment
    {
        if ($bank->suggestions()->where('status', BankReconciliationSuggestion::STATUS_REJECTED)->exists()) {
            return null;
        }
        $proposals = $bank->suggestions()->where('status', BankReconciliationSuggestion::STATUS_SUGGESTED)
            ->orderByDesc('score')->orderBy('id')->lockForUpdate()->limit(26)->get();
        if ($proposals->isEmpty() || $proposals->count() > 25) {
            return null;
        }
        foreach ($proposals as $proposal) {
            if ($proposal->family_id !== $family?->id
                || ($family
                    ? ($proposal->user_id && ! in_array($proposal->user_id, $aliasUserIds, true))
                    : $proposal->user_id !== $memberIds[0])
                || ! array_intersect(['confirmed_alias', 'repository_match'], $proposal->matched_rules ?? [])
                || array_intersect(['ambiguous_candidates', 'equal_receipt_movement_requires_review'], $proposal->matched_rules ?? [])
                || data_get($proposal->metadata, 'target_type') === 'legacy_paid_invoice') {
                return null;
            }
        }
        $proposal = $proposals->first();
        $month = $bank->data_movimento->format('Y-m');
        $invoices = Invoice::query()->whereIn('user_id', $memberIds)->whereIn('tipo', $categories)
            ->where('oculta', false)->whereIn('estado_pagamento', ['pendente', 'vencido', 'parcial'])
            ->where(fn ($query) => $query->where('tipo', '!=', 'mensalidade')
                ->orWhereNull('mes')->orWhere('mes', '<=', $month))
            ->orderBy('id')->lockForUpdate()->limit(101)->get();
        $movements = Movement::query()->whereIn('user_id', $memberIds)->whereIn('tipo', $categories)
            ->where('classificacao', 'receita')
            ->whereIn('estado_pagamento', ['pendente', 'por_pagar', 'vencido', 'parcial', 'pago_parcial'])
            ->orderBy('id')->lockForUpdate()->limit(101)->get();
        if ($invoices->count() > 100 || $movements->count() > 100) {
            return null;
        }

        $context = $this->suggestions->buildAssistedAllocationContext($proposal);
        if (! $context || $context['reference_month'] !== $month
            || (int) round($context['available_amount'] * 100) !== $cents) {
            return null;
        }
        $eligibleInvoices = collect($context['eligible_invoices'])->keyBy('id');
        $eligibleMovements = collect($context['eligible_movements'])->keyBy('id');
        $allocations = [];
        $seen = [];
        $covered = [];
        $total = 0;
        foreach ($invoices as $invoice) {
            $amount = (int) round((float) $invoice->valor_total * 100);
            $issued = $invoice->data_emissao ?? $invoice->data_fatura;
            // Only published canonical material sales, never a competing registration invoice.
            if (! in_array($invoice->tipo, ['mensalidade', 'material'], true)
                || ($invoice->tipo === 'mensalidade' && ! $invoice->mes)
                || ($invoice->tipo === 'material' && (! in_array($invoice->origem_tipo, MaterialSaleService::ORIGINS, true) || ! $invoice->origem_id))
                || ! $issued || $issued->gt($bank->data_movimento)
                || ! $eligibleInvoices->has($invoice->id)
                || (int) round($eligibleInvoices[$invoice->id]['valor_em_aberto'] * 100) !== $amount
                || ! $this->untouchedInvoice($invoice, $amount)) {
                return null;
            }
            $key = $invoice->tipo === 'mensalidade'
                ? 'monthly|'.$invoice->user_id.'|'.$invoice->mes
                : 'material|'.$invoice->origem_tipo.'|'.$invoice->origem_id;
            if (isset($seen[$key])) {
                return null;
            }
            $seen[$key] = true;
            $covered[$invoice->tipo] = true;
            $allocations[] = ['invoice_id' => $invoice->id, 'amount' => $amount / 100];
            $total += $amount;
        }

        $seasonYear = $bank->data_movimento->month >= 9 ? $bank->data_movimento->year : $bank->data_movimento->year - 1;
        foreach ($movements as $movement) {
            // Annual registration is a separate canonical movement; no guessed
            // material movements or competition fees, no repricing.
            $amount = (int) round((float) $movement->valor_total * 100);
            $key = 'registration|'.$movement->user_id;
            if ($movement->tipo !== 'inscricao' || $movement->origem_tipo !== 'season_registration'
                || ! $movement->origem_id || isset($seen[$key]) || $amount !== 2000
                || ! $movement->data_emissao || $movement->data_emissao->gt($bank->data_movimento)
                || $movement->data_emissao->toDateString() < $seasonYear.'-09-01'
                || $bank->data_movimento->month === 8
                || ! $movement->centro_custo_id || $movement->supplier_id
                || ! in_array($movement->estado_pagamento, ['pendente', 'por_pagar', 'vencido'], true)
                || filled($movement->numero_recibo) || filled($movement->documento_original)
                || $movement->estado_conciliacao === 'conciliado'
                || ! $eligibleMovements->has($movement->id)
                || (int) round($eligibleMovements[$movement->id]['valor_em_aberto'] * 100) !== $amount
                || ! Invoice::query()->whereKey($movement->origem_id)->where('user_id', $movement->user_id)->where('tipo', 'mensalidade')->exists()
                || MapaConciliacao::query()->where('movimento_id', $movement->id)->exists()) {
                return null;
            }
            $entries = $movement->financialEntries()->lockForUpdate()->limit(2)->get();
            if ($entries->count() > 1) {
                return null;
            }
            foreach ($entries as $entry) {
                if ($entry->tipo !== 'receita' || $entry->user_id !== $movement->user_id
                    || $entry->fatura_id || $entry->payment_id || $entry->bank_statement_id || $entry->fiscal_document_request_id
                    || (float) $entry->valor_pago > 0 || (int) round((float) $entry->valor_em_aberto * 100) !== $amount
                    || ! in_array($entry->estado, ['pendente', 'vencido'], true)
                    || filled($entry->documento_ref)
                    || PaymentAllocation::query()->where('financial_entry_id', $entry->id)->exists()
                    || MapaConciliacao::query()->where('lancamento_id', $entry->id)->exists()
                    || FiscalDocumentRequest::withTrashed()->where('financial_entry_id', $entry->id)->exists()) {
                    return null;
                }
            }
            $seen[$key] = true;
            $covered['inscricao'] = true;
            $allocations[] = ['movement_id' => $movement->id, 'amount' => $amount / 100];
            $total += $amount;
        }
        if (array_diff($categories, array_keys($covered)) !== []) {
            return null;
        }
        $createCredit = $creditMinimumInvoices !== null || ($allowMixedCredit && $total < $cents);
        if ($createCredit) {
            // The residual cannot be money intended for a different open debt.
            // No future fees are selected by the canonical assisted context.
            if ($total >= $cents || ($creditMinimumInvoices !== null && $invoices->count() < $creditMinimumInvoices)
                || ($creditMinimumInvoices === 1 && $invoices->count() !== 1)
                || $eligibleInvoices->count() !== $invoices->count() || $eligibleMovements->isNotEmpty()
                || FinancialEntry::query()->whereIn('user_id', $memberIds)->where('tipo', 'receita')
                    ->whereNull('fatura_id')->where('valor_em_aberto', '>', 0)
                    ->where(fn ($query) => $query->whereNull('origem_tipo')->orWhereNotIn('origem_tipo', ['account_credit', 'account_credit_usage']))
                    ->whereNotIn('estado', ['pago', 'cancelado'])->exists()) {
                return null;
            }
        } elseif ($total !== $cents) {
            return null;
        }

        $payment = $this->settlement->settleMixedAllocations($bank, $allocations, [
            'method' => 'transferencia',
            'source' => Payment::SOURCE_RECONCILIATION,
            // For a family credit the payment has family scope, not the
            // particular alias user. The canonical credit service inherits it.
            'user_id' => $createCredit && $family ? null : $proposal->user_id,
            'family_id' => $family?->id,
            'create_credit' => $createCredit,
            'map_rule' => 'suggestion_assisted_allocation',
            'map_metadata' => [
                'suggestion_id' => $proposal->id,
                'automatic_mixed_allocation' => true,
                'categories' => $categories,
                'automatic_credit_cents' => $createCredit ? $cents - $total : 0,
            ],
        ]);
        if ($createCredit) {
            $credits = $payment->credits()->limit(2)->get();
            $credit = $credits->count() === 1 ? $credits->first() : null;
            if (! $credit || (int) round((float) $credit->amount * 100) !== $cents - $total
                || $credit->family_id !== $family?->id
                || $credit->user_id !== ($family ? null : $memberIds[0])
                || (float) $payment->unallocated_amount !== 0.0) {
                throw ValidationException::withMessages(['credit' => 'O crédito não corresponde ao excedente e ao titular validados.']);
            }
        }
        $proposal->update(['metadata' => array_merge((array) $proposal->metadata, [
            'automatic_mixed_allocations' => $allocations,
            'automatic_credit_cents' => $createCredit ? $cents - $total : 0,
        ])]);
        $this->suggestions->finalizeConfirmedSuggestion($proposal, null, $payment->user_id, $payment->family_id, $bank, false);

        return $payment;
    }

    private function untouchedInvoice(Invoice $invoice, int $amount): bool
    {
        return $amount > 0
            && $invoice->estado_pagamento !== 'parcial' && (float) ($invoice->valor_pago ?? 0) <= 0
            && (int) round((float) $invoice->valor_total * 100) === $amount
            && blank($invoice->numero_recibo) && blank($invoice->recibo_emitido_em)
            && blank($invoice->receipt_import_item_id)
            && ! PaymentAllocation::query()->where('invoice_id', $invoice->id)->exists()
            && ! MapaConciliacao::query()->where('fatura_id', $invoice->id)->exists()
            && ! FiscalDocumentRequest::withTrashed()->where('invoice_id', $invoice->id)->exists();
    }
}
