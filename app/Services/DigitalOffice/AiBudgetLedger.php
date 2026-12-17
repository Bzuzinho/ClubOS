<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class AiBudgetLedger
{
    private const TABLE = 'digital_office_budget_reservations';
    private const GUARD = 'digital_office_budget_guard';

    // 1 EUR = 1,000,000 micro-EUR. Integer accounting, no floats or implicit currency conversion.
    // The configuration cap is bounded to prevent invalid or unbounded deployments.
    private const MAX_MONTHLY_MICROS = 1_000_000_000;

    /**
     * True ONLY for a newly committed reservation. A duplicate request ID never grants another send.
     * This is a budget gate, not permission to call a provider.
     */
    public function reserve(string $id, int $maximumMicros): bool
    {
        if (! Str::isUuid($id) || $maximumMicros < 1 || $maximumMicros > self::MAX_MONTHLY_MICROS) {
            throw new InvalidArgumentException('Reserva inválida.');
        }
        if (! $this->enabled()) {
            return false;
        }

        return DB::transaction(function () use ($id, $maximumMicros): bool {
            $this->lockGuard();
            $period = $this->period();
            $limit = $this->limit();
            if (! $this->enabled() || $maximumMicros > $limit
                || DB::table(self::TABLE)->where('id', $id)->exists()) {
                return false;
            }

            $totals = $this->totals($period);
            if ($totals['overrun'] || $totals['prior_pending_micros'] > 0
                || $maximumMicros > max(0, $limit - $totals['spent_micros'] - $totals['reserved_micros'])) {
                return false;
            }

            DB::table(self::TABLE)->insert([
                'id' => $id,
                'period' => $period,
                'reserved_micros' => $maximumMicros,
                'actual_micros' => null,
                'status' => 'reserved',
                'created_at' => now(),
                'closed_at' => null,
            ]);

            return true;
        }, 3);
    }

    // Record verified final cost even if higher than reserved. Never truncate the expense to the cap.
    public function settle(string $id, int $actualMicros): bool
    {
        if (! Str::isUuid($id) || $actualMicros < 0) {
            throw new InvalidArgumentException('Liquidação de reserva inválida.');
        }

        return $this->close($id, 'settled', $actualMicros);
    }

    // Only call after confirming the request was not billable. Uncertain failures remain reserved.
    public function releaseUnused(string $id): bool
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Reserva inválida.');
        }

        return $this->close($id, 'released', 0);
    }

    public function summary(): array
    {
        $period = $this->period();
        $available = Schema::hasTable(self::TABLE)
            && Schema::hasTable(self::GUARD)
            && DB::table(self::GUARD)->where('id', 1)->exists();
        $limit = $this->limit();
        $enabled = $this->enabled();
        $totals = $available ? $this->totals($period) : [
            'spent_micros' => null,
            'reserved_micros' => null,
            'prior_pending_micros' => null,
            'overrun' => null,
        ];

        return [
            'available' => $available,
            'period' => $period,
            'currency' => 'EUR',
            'reservations_enabled' => $enabled,
            'limit_micros' => $limit,
            ...$totals,
            'remaining_micros' => ! $available ? null : (
                ! $enabled || $totals['overrun'] || $totals['prior_pending_micros'] > 0 ? 0
                    : max(0, $limit - $totals['spent_micros'] - $totals['reserved_micros'])
            ),
        ];
    }

    private function close(string $id, string $status, int $actualMicros): bool
    {
        // Settlement and release remain available after disabling new reservations.
        return DB::transaction(function () use ($id, $status, $actualMicros): bool {
            $this->lockGuard();

            return DB::table(self::TABLE)->where('id', $id)->where('status', 'reserved')
                ->update([
                    'status' => $status,
                    'actual_micros' => $actualMicros,
                    'closed_at' => now(),
                ]) === 1;
        }, 3);
    }

    private function lockGuard(): void
    {
        // One database lock across periods. All reserve/settle/release paths use this order.
        if (DB::table(self::GUARD)->where('id', 1)->lockForUpdate()->first() === null) {
            throw new RuntimeException('Controlo orçamental indisponível.');
        }
    }

    private function totals(string $period): array
    {
        // One read snapshot for the projection; the same query runs under the guard for writes.
        $row = DB::table(self::TABLE)->selectRaw(
            "COALESCE(SUM(CASE WHEN period = ? AND status = 'settled' THEN actual_micros ELSE 0 END), 0) AS spent,
             COALESCE(SUM(CASE WHEN period = ? AND status = 'reserved' THEN reserved_micros ELSE 0 END), 0) AS reserved,
             COALESCE(SUM(CASE WHEN period < ? AND status = 'reserved' THEN reserved_micros ELSE 0 END), 0) AS prior_pending,
             COALESCE(MAX(CASE WHEN period = ? AND status = 'settled' AND actual_micros > reserved_micros THEN 1 ELSE 0 END), 0) AS overrun",
            [$period, $period, $period, $period],
        )->first();

        return [
            'spent_micros' => (int) $row->spent,
            'reserved_micros' => (int) $row->reserved,
            'prior_pending_micros' => (int) $row->prior_pending,
            'overrun' => (int) $row->overrun === 1,
        ];
    }

    private function period(): string
    {
        return now('Europe/Lisbon')->format('Y-m');
    }

    private function limit(): int
    {
        $limit = config('digital_office.monthly_limit_micros');

        return is_int($limit) && $limit >= 0 && $limit <= self::MAX_MONTHLY_MICROS ? $limit : 0;
    }

    private function enabled(): bool
    {
        return config('digital_office.budget_reservations_enabled') === true && $this->limit() > 0;
    }
}
