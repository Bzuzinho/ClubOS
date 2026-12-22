<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Productive fiscal operation mode
    |--------------------------------------------------------------------------
    |
    | ClubOS currently records documents issued manually in Wintouch. Automated
    | provider calls are fail-closed unless a controlled release explicitly
    | selects provider_api and registers a FiscalDocumentProviderAdapter.
    |
    */
    'operation_mode' => env('FISCAL_OPERATION_MODE', 'manual_wintouch'),
    'provider' => env('FISCAL_PROVIDER', 'wintouch'),
    // Separate opt-in: provider mode alone does not authorise unattended issuance.
    // Legacy approvals do not authorise a partial receipt for a larger transfer.
    'auto_approved_credit_enabled' => env('FISCAL_AUTO_APPROVED_CREDIT_ENABLED', false),
    'auto_exact_bank_receipt_enabled' => env('FISCAL_AUTO_EXACT_BANK_RECEIPT_ENABLED', false),
    'auto_grouped_receipt_enabled' => env('FISCAL_AUTO_GROUPED_RECEIPT_ENABLED', false),
    'auto_archive_enabled' => env('FISCAL_AUTO_ARCHIVE_ENABLED', false),
    'auto_receipt_delivery_enabled' => env('FISCAL_AUTO_RECEIPT_DELIVERY_ENABLED', false),
];
