<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Financeiro\ReceiptAllocationPlan;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class ReceiptAllocationPlanTest extends TestCase
{
    public function test_monthly_fee_and_equipment_can_share_one_receipt(): void
    {
        $rows = [
            ['invoice_id' => 'monthly', 'amount' => '35.00'],
            ['invoice_id' => 'equipment', 'amount' => '55.00'],
        ];

        $result = ReceiptAllocationPlan::validate($rows, '90.00', '100.00');
        $this->assertCount(2, $result);
        $this->assertEquals(90, array_sum(array_column($result, 'amount')));
    }

    public function test_duplicate_target_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        ReceiptAllocationPlan::validate([
            ['invoice_id' => 'same', 'amount' => '35.00'],
            ['invoice_id' => 'same', 'amount' => '35.00'],
        ], '70.00', '70.00');
    }

    public function test_mismatched_total_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        ReceiptAllocationPlan::validate([
            ['invoice_id' => 'monthly', 'amount' => '35.00'],
        ], '90.00', '90.00');
    }

    public function test_insufficient_bank_balance_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        ReceiptAllocationPlan::validate([
            ['invoice_id' => 'monthly', 'amount' => '35.00'],
            ['invoice_id' => 'equipment', 'amount' => '55.00'],
        ], '90.00', '89.99');
    }

    public function test_negative_amount_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        ReceiptAllocationPlan::validate([
            ['invoice_id' => 'monthly', 'amount' => '-35.00'],
        ], '35.00', '35.00');
    }
}
