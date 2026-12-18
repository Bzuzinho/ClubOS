<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use App\Models\BankStatement;
use App\Models\PaymentEmailEvidence;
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
            ->whereIn('status', ['waiting_statement', 'bank_candidate', 'review_bank'])
            ->chunkById(100, function ($records) use ($account, &$count): void {
                foreach ($records as $record) {
                    DB::transaction(function () use ($record, $account): void {
                        $item = PaymentEmailEvidence::query()->lockForUpdate()->findOrFail($record->id);
                        if (! in_array($item->status, ['waiting_statement', 'bank_candidate', 'review_bank'], true)) {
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
                        $rows = BankStatement::query()->where('conta', $account)
                            ->whereDate('data_movimento', $proof['date'])
                            ->where('valor', number_format($proof['amount_cents'] / 100, 2, '.', ''))
                            ->limit(101)->get();
                        $reference = $this->normalize($proof['reference']);
                        $matches = $rows->filter(fn (BankStatement $row): bool => $reference !== ''
                            && in_array($reference, [$this->normalize($row->referencia), $this->normalize($row->descricao)], true));
                        if ($rows->count() <= 100 && $matches->count() === 1) {
                            $bank = $matches->first();
                            if ($bank->availableForReceipt() !== (float) ($proof['amount_cents'] / 100)) {
                                $this->state($item, 'review_bank', 'already_or_partially_allocated', $bank->id);

                                return;
                            }
                            $this->state($item, 'bank_candidate', 'exact_bank_candidate', $bank->id);

                            return;
                        }
                        // A unique date/amount match is useful for manual review only.
                        // Never promote it to bank_candidate: that state is the autonomous gate.
                        if ($rows->count() === 1 && $matches->isEmpty()) {
                            $bank = $rows->first();
                            $this->state($item, 'review_bank',
                                $bank->availableForReceipt() === (float) ($proof['amount_cents'] / 100)
                                    ? 'same_date_amount_review'
                                    : 'already_or_partially_allocated',
                                $bank->id);

                            return;
                        }
                        if ($rows->isNotEmpty() || BankStatement::query()->where('conta', $account)
                            ->whereDate('data_movimento', '>=', $proof['date'])->exists()) {
                            $this->state($item, 'review_bank', $matches->count() > 1 ? 'ambiguous_bank_rows' : 'bank_not_matched');

                            return;
                        }
                        $this->state($item, 'waiting_statement', 'import_statement');
                    });
                    $count++;
                }
            });

        return $count;
    }

    private function normalize(?string $value): string
    {
        return (string) Str::of($value ?? '')->ascii()->lower()->replaceMatches('/\s+/', ' ')->trim();
    }

    private function state(PaymentEmailEvidence $item, string $status, string $reason, ?string $bankId = null): void
    {
        $item->fill(['status' => $status, 'reason' => $reason, 'candidate_bank_statement_id' => $bankId])->save();
    }
}
