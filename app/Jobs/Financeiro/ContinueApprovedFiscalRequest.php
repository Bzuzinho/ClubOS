<?php

declare(strict_types=1);

namespace App\Jobs\Financeiro;

use App\Services\Financeiro\FiscalDocumentRequestProcessingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class ContinueApprovedFiscalRequest implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $requestId) {}

    public function uniqueId(): string
    {
        return $this->requestId;
    }

    public function handle(FiscalDocumentRequestProcessingService $processor): void
    {
        $processor->continueApprovedRequest($this->requestId);
    }
}
