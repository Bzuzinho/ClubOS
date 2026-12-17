<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Services\DigitalOffice\AiBudgetLedger;
use App\Services\DigitalOffice\OfficeOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AiBudgetLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'digital_office_budget_reservations';

    public function test_default_budget_is_zero_and_projection_does_not_write(): void
    {
        $ledger = app(AiBudgetLedger::class);
        $this->assertFalse($ledger->reserve($this->id(), 1));
        $budget = app(OfficeOverview::class)->read()['budget'];
        $this->assertTrue($budget['available']);
        $this->assertFalse($budget['reservations_enabled']);
        $this->assertSame(0, $budget['remaining_micros']);
        $this->assertSame(0, $budget['spent_micros']);
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_reservation_is_unique_and_capacity_is_released_only_by_finalization(): void
    {
        $this->activate();
        $ledger = app(AiBudgetLedger::class);
        $a = $this->id();
        $b = $this->id();
        $this->assertTrue($ledger->reserve($a, 6_000_000));
        $this->assertFalse($ledger->reserve($a, 6_000_000));
        $this->assertFalse($ledger->reserve($b, 5_000_000));
        $this->assertSame(4_000_000, $ledger->summary()['remaining_micros']);

        $this->assertTrue($ledger->settle($a, 2_000_000));
        $this->assertFalse($ledger->settle($a, 0));
        $this->assertFalse($ledger->releaseUnused($a));
        $this->assertSame(2_000_000, $ledger->summary()['spent_micros']);
        $this->assertSame(8_000_000, $ledger->summary()['remaining_micros']);

        $this->assertTrue($ledger->reserve($b, 8_000_000));
        config(['digital_office.budget_reservations_enabled' => false]);
        $this->assertTrue($ledger->releaseUnused($b));
        $this->assertFalse($ledger->releaseUnused($b));
        $this->assertFalse($ledger->reserve($this->id(), 1));
        $this->assertSame(0, $ledger->summary()['reserved_micros']);
        $this->assertSame(0, $ledger->summary()['remaining_micros']);
    }

    public function test_actual_cost_above_reservation_is_recorded_and_blocks_new_reservations(): void
    {
        $this->activate();
        $ledger = app(AiBudgetLedger::class);
        $a = $this->id();
        $this->assertTrue($ledger->reserve($a, 1_000_000));
        $this->assertTrue($ledger->settle($a, 2_000_000));
        $summary = $ledger->summary();
        $this->assertSame(2_000_000, $summary['spent_micros']);
        $this->assertTrue($summary['overrun']);
        $this->assertSame(0, $summary['remaining_micros']);
        $this->assertFalse($ledger->reserve($this->id(), 1));
    }

    public function test_new_month_fails_closed_until_previous_reservations_are_finalized(): void
    {
        $this->activate();
        $ledger = app(AiBudgetLedger::class);
        $a = $this->id();
        $this->travelTo(Carbon::parse('2026-12-31 23:59:00', 'Europe/Lisbon'));
        $this->assertTrue($ledger->reserve($a, 5_000_000));
        $this->assertSame('2026-12', $ledger->summary()['period']);
        $this->travelTo(Carbon::parse('2027-01-01 00:01:00', 'Europe/Lisbon'));
        $this->assertSame('2027-01', $ledger->summary()['period']);
        $this->assertSame(5_000_000, $ledger->summary()['prior_pending_micros']);
        $this->assertFalse($ledger->reserve($this->id(), 1));
        $this->assertTrue($ledger->settle($a, 4_000_000));
        $this->assertSame(0, $ledger->summary()['spent_micros']);
        $this->assertSame(10_000_000, $ledger->summary()['remaining_micros']);
        $this->assertFalse($ledger->reserve($a, 1));
        $this->travelBack();
    }

    private function activate(): void
    {
        // Test-only simulated budget, no provider or HTTP call.
        config([
            'digital_office.budget_reservations_enabled' => true,
            'digital_office.monthly_limit_micros' => 10_000_000,
        ]);
    }

    private function id(): string
    {
        return (string) Str::uuid();
    }
}
