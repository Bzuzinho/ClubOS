<?php

declare(strict_types=1);

namespace App\Jobs\Financeiro;

use App\Services\Financeiro\FiscalReceiptArchiveContinuation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class ArchiveIssuedFiscalReceipt implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $requestId) {}

    public function uniqueId(): string
    {
        return $this->requestId;
    }

    public function handle(FiscalReceiptArchiveContinuation $archive): void
    {
        $archive->archive($this->requestId);
    }
}
