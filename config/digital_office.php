<?php

declare(strict_types=1);

return [
    // Explicit code-level defaults. No environment variable or UI can activate paid calls in this phase.
    'budget_reservations_enabled' => false,
    'monthly_limit_micros' => 0,
    // Emergency production stop. DB opt-in is still required even when false.
    'schedule_blocked' => env('DIGITAL_OFFICE_SCHEDULE_BLOCKED', false),
];
