<?php

declare(strict_types=1);

namespace App\Services\Financeiro\FiscalProvider;

/**
 * Implement only when the remote system guarantees deduplication by key,
 * including a lost response. The same key with changed payload must fail
 * without creating a document. Return the verified original, not a local PDF.
 */
interface GroupedFiscalReceiptProvider
{
    public function issueGroupedReceiptIdempotently(array $payload, string $key): FiscalReceiptArtifact;
}
