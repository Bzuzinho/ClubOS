<?php

namespace Tests\Feature\Financeiro;

use App\Models\{BankStatement, Product};
use App\Services\Financeiro\CapSale;
use App\Services\Inventario\StockLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class CapStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_unrelated_five_euros_are_never_a_cap_sale(): void
    {
        $statement = new BankStatement(['data_movimento'=>'2026-09-04','descricao'=>'Outra transferência',
            'valor'=>55,'valor_por_conciliar'=>5,'valor_conciliado'=>50]);
        $this->assertFalse(app(CapSale::class)->eligible($statement));
    }

    public function test_retired_shortcut_cannot_create_a_sale_even_when_called_directly(): void
    {
        $statement = new BankStatement([
            'data_movimento' => '2026-09-04',
            'valor' => 55,
            'valor_por_conciliar' => 5,
            'valor_conciliado' => 50,
        ]);

        $sale = app(CapSale::class);
        $this->assertFalse($sale->eligible($statement));

        try {
            $sale->apply($statement, 'operator');
            $this->fail('A residual bank balance must not create a material sale.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertDatabaseCount('movements', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_stock_exit_before_purchase_can_be_offset_by_later_entry(): void
    {
        $product = Product::create(['codigo'=>'TEST-CAP','nome'=>'Touca','stock'=>0,'preco'=>5]);
        $ledger = app(StockLedgerService::class);
        $ledger->registerExit($product, 1, ['allow_negative_stock'=>true,'allow_negative_available'=>true,
            'notes'=>'Venda antes da fatura','source_type'=>'manual_movement_stock_create',
            'source_id'=>(string) \Illuminate\Support\Str::uuid()]);
        $this->assertSame(-1, $product->refresh()->stock);
        $ledger->registerEntry($product, 4, ['notes'=>'Compra','source_type'=>'manual_movement_stock_create',
            'source_id'=>(string) \Illuminate\Support\Str::uuid()]);
        $this->assertSame(3, $product->refresh()->stock);
    }
}
