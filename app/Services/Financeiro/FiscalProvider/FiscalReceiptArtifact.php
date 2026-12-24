<?php

declare(strict_types=1);

namespace App\Services\Financeiro\FiscalProvider;

/** Confirmed original returned by the provider for an already issued receipt. */
final class FiscalReceiptArtifact
{
    public function __construct(
        public readonly string $externalId,
        public readonly string $number,
        public readonly string $issuedDate,
        public readonly int $amountCents,
        public readonly string $taxNumber,
        #[\SensitiveParameter] public readonly string $pdf,
    ) {}

    /** Exact remote identity and original bytes; do not persist personal data here. */
    public function fingerprint(): string
    {
        return hash('sha256', serialize([$this->externalId, $this->number, $this->issuedDate, $this->amountCents, $this->taxNumber, hash('sha256', $this->pdf)]));
    }
}
