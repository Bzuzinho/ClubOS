<?php

namespace App\Services\Financeiro;

use App\Models\BankStatement;

/**
 * Compatibility guard for the retired bank-residual cap sale shortcut.
 * Material obligations must originate from a recorded material transaction,
 * never from a difference between the bank amount and other allocations.
 */
final class CapSale
{
    public function eligible(BankStatement $s): bool
    {
        return false;
    }

    public function apply(BankStatement $s, string $actor): array
    {
        abort(409, 'Registe a entrega e faturação do material antes de conciliar o pagamento.');
    }
}
