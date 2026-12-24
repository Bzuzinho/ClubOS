<?php

declare(strict_types=1);

return [
    // Explicit opt-in; the ChatGPT Gmail connection is not a ClubOS credential.
    'auto_reconcile_enabled' => env('FINANCE_GMAIL_AUTO_RECONCILE', false),
    // Independently authorise exact invoice references posted on another date within -3/+7.
    'auto_exact_window_enabled' => env('FINANCE_GMAIL_AUTO_EXACT_WINDOW', false),
    // Independent opt-in for the learned-payer path; not enabled by exact references alone.
    'auto_known_payer_enabled' => env('FINANCE_GMAIL_AUTO_KNOWN_PAYER', false),
    'gmail_enabled' => env('FINANCE_GMAIL_ENABLED', false),
    'documents_enabled' => env('FINANCE_GMAIL_DOCUMENTS_ENABLED', false),
    // Independently authorise only extracted documents with an exact invoice and bank reference.
    'auto_document_reconcile_enabled' => env('FINANCE_GMAIL_AUTO_DOCUMENT_RECONCILE', false),
    // Independently authorise document-derived monthly purposes for a learned payer.
    'auto_document_known_payer_enabled' => env('FINANCE_GMAIL_AUTO_DOCUMENT_KNOWN_PAYER', false),
    // Independently authorise mixed document payments and documentary credits.
    'auto_document_mixed_enabled' => env('FINANCE_GMAIL_AUTO_DOCUMENT_MIXED', false),
    'auto_document_credit_enabled' => env('FINANCE_GMAIL_AUTO_DOCUMENT_CREDIT', false),
    // Individually scoped mixed monthly/material credit; documentary gates still apply.
    'auto_mixed_credit_enabled' => env('FINANCE_GMAIL_AUTO_MIXED_CREDIT', false),
    // Opt-in number of days since intake; null means no automatic purge.
    'raw_retention_days' => env('FINANCE_GMAIL_RAW_RETENTION_DAYS'),
    'mailbox' => env('FINANCE_GMAIL_MAILBOX'),
    'client_id' => env('FINANCE_GMAIL_CLIENT_ID'),
    'client_secret' => env('FINANCE_GMAIL_CLIENT_SECRET'),
    'refresh_token' => env('FINANCE_GMAIL_REFRESH_TOKEN'),
    'since' => env('FINANCE_GMAIL_SINCE', '2026-09-01'),
    'beneficiary_iban' => env('FINANCE_GMAIL_BENEFICIARY_IBAN'),
    // Exact account code as stored on BankStatement.conta, not an inferred account.
    'statement_account' => env('FINANCE_GMAIL_STATEMENT_ACCOUNT', env('FINANCE_BANK_PRIMARY_ACCOUNT')),
];
