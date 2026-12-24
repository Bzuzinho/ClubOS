<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use Illuminate\Support\Carbon;

/** Shared guard for the same locally validated document in either settlement path. */
final class DocumentPaymentEvidenceAuthorization
{
    public static function allows(array $proof, ?string $fingerprint): bool
    {
        $iban = strtoupper(preg_replace('/\s+/', '', (string) config('payment_evidence.beneficiary_iban')));
        $sha = $proof['document_beneficiary_sha256'] ?? null;
        $date = $proof['date'] ?? null;
        $reference = $proof['reference'] ?? null;
        $cents = $proof['amount_cents'] ?? null;
        if (! is_string($date) || ! is_string($reference) || ! is_int($cents) || ! $fingerprint) {
            return false;
        }
        $fields = ['date' => $date, 'amount_cents' => $cents, 'reference' => $reference];

        return config('payment_evidence.documents_enabled') && config('payment_evidence.auto_document_reconcile_enabled')
            && preg_match('/^PT50\d{21}$/D', $iban) === 1
            && is_string($sha) && hash_equals(hash('sha256', $iban), $sha)
            && hash_equals(hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), $fingerprint)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1
            && $date <= Carbon::today('Europe/Lisbon')->toDateString();
    }
}
