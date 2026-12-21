<?php

declare(strict_types=1);

namespace App\Services\Financeiro\FiscalProvider;

/**
 * Retrieval only: verify the existing document identity and obtain its original
 * PDF. Must never issue a document, alter its fiscal data or deliver email.
 */
interface FiscalReceiptArtifactProvider extends FiscalDocumentProviderAdapter
{
    public function fetchIssuedReceipt(string $externalId): FiscalReceiptArtifact;
}
