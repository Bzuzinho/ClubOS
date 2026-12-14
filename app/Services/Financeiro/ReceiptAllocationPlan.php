<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use Illuminate\Validation\ValidationException;

final class ReceiptAllocationPlan
{
    public static function validate(array $allocations, mixed $receiptAmount, mixed $availableAmount): array
    {
        $receipt = self::cents($receiptAmount);
        $available = self::cents($availableAmount);
        $seen = [];
        $sum = 0;
        $result = [];

        foreach ($allocations as $row) {
            $id = $row['invoice_id'] ?? null;
            $amount = self::cents($row['amount'] ?? null);
            if (!is_string($id) || $id === '' || isset($seen[$id]) || $amount <= 0) {
                throw ValidationException::withMessages([
                    'allocations' => 'Cada operação deve ser distinta e ter um valor positivo.',
                ]);
            }
            $seen[$id] = true;
            $sum += $amount;
            $result[] = ['invoice_id' => $id, 'amount' => $amount / 100];
        }

        if ($sum > $available) {
            throw ValidationException::withMessages([
                'bank_statement_id' => 'A alocacao excede o valor disponivel do movimento bancario.',
            ]);
        }

        if ($receipt <= 0 || $sum !== $receipt) {
            throw ValidationException::withMessages([
                'allocations' => 'A distribuição deve corresponder ao valor do recibo e não exceder o saldo bancário.',
            ]);
        }

        return $result;
    }

    private static function cents(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || !preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $value)
            || (float) $value > 1000000000) {
            throw ValidationException::withMessages(['allocations' => 'Montante inválido.']);
        }

        return (int) round((float) $value * 100);
    }
}
