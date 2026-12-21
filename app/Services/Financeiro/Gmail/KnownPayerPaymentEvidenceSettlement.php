<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use App\Models\BankReconciliationAlias;
use App\Models\BankReconciliationSuggestion;
use App\Models\BankStatement;
use App\Models\Familia;
use App\Models\FamiliaUser;
use App\Models\FiscalDocumentRequest;
use App\Models\Invoice;
use App\Models\MapaConciliacao;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentEmailEvidence;
use App\Models\User;
use App\Services\Financeiro\BankAliasNormalizer;
use App\Services\Financeiro\BankDescriptionParser;
use App\Services\Financeiro\BankReconciliationSuggestionService;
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
        if ($item->status !== 'review_bank' || $item->reason !== 'same_date_amount_review'
            || $item->settled_payment_id || ! $item->proof_fingerprint || ! is_array($proof)
            || isset($proof['source']) || ! is_int($proof['amount_cents'] ?? null)
            || $proof['amount_cents'] <= 0 || ! is_string($proof['date'] ?? null)
            || ! is_string($proof['reference'] ?? null)) {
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
        if (! $single && ! $multiple) {
            return false;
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
                || $invoice->estado_pagamento === 'parcial' || (float) ($invoice->valor_pago ?? 0) > 0
                || (int) round((float) $invoice->valor_total * 100) !== $amounts[$invoice->id]
                || filled($invoice->numero_recibo) || filled($invoice->recibo_emitido_em)
                || filled($invoice->receipt_import_item_id)
                || PaymentAllocation::query()->where('invoice_id', $invoice->id)->exists()
                || MapaConciliacao::query()->where('fatura_id', $invoice->id)->exists()
                || FiscalDocumentRequest::withTrashed()->where('invoice_id', $invoice->id)->exists()) {
                return false;
            }
        }

        $payment = $this->suggestions->confirmSuggestion($proposal, null, [
            'create_credit' => false,
            'learn_alias' => false,
        ]);
        $payment->forceFill(['metadata' => array_merge((array) $payment->metadata, [
            'payment_email_evidence_id' => $item->id,
            'alias_learning_skipped' => true,
        ])])->save();
        $item->fill([
            'settled_payment_id' => $payment->id,
            'status' => 'reconciled',
            'reason' => 'known_payer_payment_confirmed',
        ])->save();

        return true;
    }
}
