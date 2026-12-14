<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

/**
 * Preserve operational facts independently of the external fiscal classification.
 * A snapshot never authorizes fiscal issuance or changes inventory.
 */
final class FiscalOperationalSnapshot
{
    public static function capture(string $invoiceId, ?string $invoiceType, array $items, string $description): array
    {
        return [
            'invoice_id' => $invoiceId,
            'invoice_type' => $invoiceType,
            'description' => $description,
            'line_items' => $items,
        ];
    }
}
