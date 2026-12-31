<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use App\Models\AccountCredit;
use App\Models\BankStatement;
use App\Models\Payment;
use App\Models\PaymentEmailEvidence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Rechecks evidence after late statement imports, without allocating anything. */
final class PaymentEvidenceBankMatcher
{
    public function recheck(): int
    {
        $account = trim((string) config('payment_evidence.statement_account'));
        if ($account === '') {
            return 0;
        }
        $count = 0;
        PaymentEmailEvidence::query()
            ->whereNotNull('proof_fingerprint')
            ->where(function ($query): void {
                $query->where(fn ($pending) => $pending->whereNull('settled_payment_id')
                    ->whereIn('status', ['waiting_statement', 'bank_candidate', 'review_bank', 'review_allocation']))
                    ->orWhere(fn ($linked) => $linked->where('status', 'reconciled')
                        ->where('reason', 'existing_payment_linked')->whereNotNull('settled_payment_id'));
            })
            ->chunkById(100, function ($records) use ($account, &$count): void {
                foreach ($records as $record) {
                    DB::transaction(function () use ($record, $account): void {
                        $item = PaymentEmailEvidence::query()->lockForUpdate()->findOrFail($record->id);
                        if ($item->status === 'reconciled' && $item->reason === 'existing_payment_linked') {
                            $bank = BankStatement::query()->lockForUpdate()->find($item->candidate_bank_statement_id);
                            $payment = $bank && $bank->conta === $account ? $this->fullyAllocatedPayment($bank) : null;
                            if (! $payment || $payment->id !== $item->settled_payment_id
                                || $this->normalize($bank->referencia) !== $this->normalize($item->proof['reference'] ?? null)
                                || (int) round((float) $bank->valor * 100) !== ($item->proof['amount_cents'] ?? null)) {
                                $item->fill(['status' => 'review_allocation', 'reason' => 'existing_payment_needs_review'])->save();
                            }

                            return;
                        }
                        if ($item->settled_payment_id || $item->reason === 'payment_reversed_manual_review'
                            || ! in_array($item->status, ['waiting_statement', 'bank_candidate', 'review_bank', 'review_allocation'], true)) {
                            return;
                        }
                        $proof = $item->proof;
                        if (! is_array($proof) || empty($proof['date']) || empty($proof['amount_cents']) || empty($proof['reference'])) {
                            $this->state($item, 'review_bank', 'invalid_evidence');

                            return;
                        }
                        if (PaymentEmailEvidence::query()->where('mailbox', $item->mailbox)
                            ->where('proof_fingerprint', $item->proof_fingerprint)->whereKeyNot($item->id)->exists()) {
                            $this->state($item, 'review_bank', 'duplicate_claim');

                            return;
                        }
                        $date = Carbon::parse($proof['date']);
                        $start = $date->copy()->subDays(3)->toDateString();
                        $end = $date->copy()->addDays(7)->toDateString();
                        $rows = BankStatement::query()->where('conta', $account)
                            ->whereDate('data_movimento', '>=', $start)
                            ->whereDate('data_movimento', '<=', $end)
                            ->where('valor', number_format($proof['amount_cents'] / 100, 2, '.', ''))
                            ->limit(101)->get();
                        $reference = $this->normalize($proof['reference']);
                        $matches = $rows->filter(fn (BankStatement $row): bool => $reference !== ''
                            && in_array($reference, [$this->normalize($row->referencia), $this->normalize($row->descricao)], true));
                        if ($rows->count() <= 100 && $matches->count() === 1) {
                            $bank = BankStatement::query()->lockForUpdate()->find($matches->first()->id);
                            if (! $bank || $bank->conta !== $account
                                || $bank->data_movimento->toDateString() < $start || $bank->data_movimento->toDateString() > $end
                                || (int) round((float) $bank->valor * 100) !== (int) $proof['amount_cents']
                                || ! in_array($reference, [$this->normalize($bank->referencia), $this->normalize($bank->descricao)], true)) {
                                return;
                            }
                            // A previously linked claim retains its reservation after reversal.
                            // A second email must not reopen an autonomous settlement path.
                            if (PaymentEmailEvidence::query()->whereKeyNot($item->id)
                                ->where('candidate_bank_statement_id', $bank->id)->whereNotNull('settled_payment_id')->exists()) {
                                $this->state($item, 'review_bank', 'duplicate_claim', $bank->id);

                                return;
                            }
                            if ($this->linkExistingPayment($item, $bank, $reference)) {
                                return;
                            }
                            if ($bank->availableForReceipt() !== (float) ($proof['amount_cents'] / 100)) {
                                $this->state($item, 'review_bank', 'already_or_partially_allocated', $bank->id);

                                return;
                            }
                            $sameDay = $bank->data_movimento->toDateString() === $proof['date'];
                            // A cross-date candidate requires an independently enabled exact
                            // reference, not a normalized name or a match on amount alone.
                            $exactWindow = ! $sameDay && config('payment_evidence.auto_exact_window_enabled')
                                && config('payment_evidence.gmail_enabled') && config('payment_evidence.auto_reconcile_enabled')
                                && $rows->count() === 1 && is_string($proof['reference'])
                                && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{7,79}$/D', $proof['reference']) === 1
                                && in_array($proof['reference'], [$bank->referencia, $bank->descricao], true)
                                && (($proof['source'] ?? null) !== 'attachment'
                                    || (config('payment_evidence.documents_enabled') && config('payment_evidence.auto_document_reconcile_enabled')));
                            $this->state($item, $sameDay || $exactWindow ? 'bank_candidate' : 'review_bank',
                                $sameDay ? 'exact_bank_candidate' : ($exactWindow ? 'exact_window_bank_candidate' : 'window_amount_review'), $bank->id);

                            return;
                        }
                        // A unique window/amount match is useful for manual review only.
                        // Never promote it to bank_candidate: that state is the autonomous gate.
                        if ($rows->count() === 1 && $matches->isEmpty()) {
                            $bank = $rows->first();
                            $this->state($item, 'review_bank',
                                $bank->availableForReceipt() === (float) ($proof['amount_cents'] / 100)
                                    ? ($bank->data_movimento->toDateString() === $proof['date'] ? 'same_date_amount_review' : 'window_amount_review')
                                    : 'already_or_partially_allocated',
                                $bank->id);

                            return;
                        }
                        if ($rows->isNotEmpty() || BankStatement::query()->where('conta', $account)
                            ->whereDate('data_movimento', '>=', $end)->exists()) {
                            $this->state($item, 'review_bank', $matches->count() > 1 ? 'ambiguous_bank_rows' : 'bank_not_matched');

                            return;
                        }
                        $this->state($item, 'waiting_statement', 'import_statement');
                    }, 3);
                    $count++;
                }
            });

        return $count;
    }

    /**
     * A bank flag alone (or a zero available balance) is not proof of settlement.
     * One confirmed canonical payment must account for the entire transfer:
     * confirmed allocations plus its original, valid overpayment credit.
     * Reversals, inconsistent balances and legacy/adjustment credits stay in review.
     */
    private function fullyAllocatedPayment(BankStatement $bank): ?Payment
    {
        $cents = (int) round((float) $bank->valor * 100);
        if ($cents <= 0 || ! $bank->conciliado || $bank->conciliacao_status !== 'reconciled'
            || (int) round((float) $bank->valor_conciliado * 100) !== $cents
            || $bank->valor_por_conciliar === null || (int) round((float) $bank->valor_por_conciliar * 100) !== 0) {
            return null;
        }
        $payments = $bank->payments()->confirmed()->lockForUpdate()->limit(2)->get();
        $payment = $payments->count() === 1 ? $payments->first() : null;
        if (! $payment || (int) round((float) $payment->amount * 100) !== $cents
            || (int) round((float) $payment->unallocated_amount * 100) !== 0
            || $payment->reversals()->exists()) {
            return null;
        }

        $allocated = (int) round((float) $payment->allocations()->confirmed()->sum('amount') * 100);
        if ($allocated <= 0 || $allocated !== (int) round((float) $payment->allocated_amount * 100)) {
            return null;
        }

        // A credit may already have been used on a future invoice. It is the
        // original receipt of money, not the current available balance, that
        // must agree with the bank statement. Never create or apply credit here.
        $credits = AccountCredit::withTrashed()->where('payment_id', $payment->id)
            ->orderBy('id')->lockForUpdate()->limit(2)->get();
        if ($credits->count() > 1) {
            return null;
        }
        $creditCents = 0;
        if ($credit = $credits->first()) {
            $creditCents = (int) round((float) $credit->amount * 100);
            $remaining = (int) round((float) $credit->remaining_amount * 100);
            if ($credit->trashed() || $credit->source !== AccountCredit::SOURCE_PAYMENT_OVERALLOCATION
                || ! in_array($credit->status, [AccountCredit::STATUS_AVAILABLE, AccountCredit::STATUS_PARTIALLY_USED, AccountCredit::STATUS_USED], true)
                || (! $payment->user_id && ! $payment->family_id)
                || $credit->user_id !== $payment->user_id || $credit->family_id !== $payment->family_id
                || $creditCents <= 0 || $remaining < 0 || $remaining > $creditCents
                || ($credit->status === AccountCredit::STATUS_AVAILABLE && $remaining !== $creditCents)
                || ($credit->status === AccountCredit::STATUS_PARTIALLY_USED && ($remaining === 0 || $remaining === $creditCents))
                || ($credit->status === AccountCredit::STATUS_USED && $remaining !== 0)) {
                return null;
            }
        }

        return $allocated + $creditCents === $cents ? $payment : null;
    }

    private function linkExistingPayment(PaymentEmailEvidence $item, BankStatement $bank, string $reference): bool
    {
        // Amount/date alone or a generic statement description cannot close a claim.
        if ($reference === '' || $reference !== $this->normalize($bank->referencia)) {
            return false;
        }
        $payment = $this->fullyAllocatedPayment($bank);
        if (! $payment || PaymentEmailEvidence::query()->whereKeyNot($item->id)
            ->where(fn ($query) => $query->where('settled_payment_id', $payment->id)
                ->orWhere('candidate_bank_statement_id', $bank->id))->exists()) {
            return false;
        }

        $item->fill([
            'settled_payment_id' => $payment->id,
            'candidate_bank_statement_id' => $bank->id,
            'status' => 'reconciled',
            'reason' => 'existing_payment_linked',
        ])->save();

        return true;
    }

    private function normalize(?string $value): string
    {
        return (string) Str::of($value ?? '')->ascii()->lower()->replaceMatches('/\s+/', ' ')->trim();
    }

    private function state(PaymentEmailEvidence $item, string $status, string $reason, ?string $bankId = null): void
    {
        // An earlier allocation decision may only be closed by a verified existing
        // payment; never turn it back into an autonomous settlement candidate.
        if ($item->status === 'review_allocation') {
            return;
        }
        $item->fill(['status' => $status, 'reason' => $reason, 'candidate_bank_statement_id' => $bankId])->save();
    }
}
