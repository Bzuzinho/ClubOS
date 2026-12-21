<?php

declare(strict_types=1);

namespace App\Services\Financeiro\FiscalProvider;

/**
 * An adapter may implement this contract only if the remote provider can
 * atomically deduplicate by the supplied durable key (including lost replies)
 * or prove that an existing document is the result of that exact request.
 * Reusing a key with a different payload must fail without issuing a document.
 */
interface IdempotentFiscalDocumentProviderAdapter extends FiscalDocumentProviderAdapter
{
    public function issueReceiptIdempotently(array $payload, string $key): FiscalDocumentProviderResult;
}
