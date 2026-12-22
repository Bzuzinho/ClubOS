<?php

declare(strict_types=1);

namespace App\Jobs\Financeiro;

use App\Services\Financeiro\FiscalGroupedReceiptContinuation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class ContinueGroupedFiscalReceipt implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(public readonly string $paymentId) {}

    public function uniqueId(): string
    {
        return $this->paymentId;
    }

    public function handle(FiscalGroupedReceiptContinuation $continuation): void
    {
        $continuation->continuePayment($this->paymentId);
    }
}
