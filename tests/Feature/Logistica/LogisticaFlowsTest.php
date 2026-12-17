<?php

namespace Tests\Feature\Logistica;

use App\Models\EquipmentLoan;
use App\Models\Invoice;
use App\Models\LogisticsRequest;
use App\Models\Movement;
use Illuminate\Http\UploadedFile;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierPurchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LogisticaFlowsTest extends TestCase
{
    use RefreshDatabase;

    public function test_requisition_flow_reserves_invoices_and_delivers_stock(): void
    {
        $admin = User::factory()->create();
        $requester = User::factory()->athlete()->create();

        $product = Product::create([
            'codigo' => 'ART-REQ-01',
            'nome' => 'Prancha Treino',
            'categoria' => 'Material',
            'preco' => 10.50,
            'stock' => 20,
            'stock_reservado' => 0,
            'stock_minimo' => 3,
            'ativo' => true,
            'allow_request' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('logistica.requisicoes.store'), [
                'requester_user_id' => $requester->id,
                'requester_name_snapshot' => $requester->nome_completo,
                'requester_area' => 'Natação',
                'requester_type' => 'athlete',
                'status' => 'pending',
                'items' => [
                    [
                        'article_id' => $product->id,
                        'quantity' => 4,
                        'unit_price' => 10.50,
                    ],
                ],
            ])
            ->assertRedirect(route('logistica.index'));

        $request = LogisticsRequest::query()->latest()->firstOrFail();

        $this->actingAs($admin)
            ->post(route('logistica.requisicoes.approve', $request->id))
            ->assertRedirect(route('logistica.index'));

        $product->refresh();
        $request->refresh();

        $this->assertSame('approved', $request->status);
        $this->assertNull($request->financial_invoice_id);
        $this->assertDatabaseMissing('invoices', ['origem_tipo' => 'logistics_request', 'origem_id' => $request->id]);
        $this->assertSame(20, (int) $product->stock);
        $this->assertSame(4, (int) $product->stock_reservado);

        $this->actingAs($admin)
            ->post(route('logistica.requisicoes.invoice', $request->id), [
                'tipo' => 'material',
            ])
            ->assertRedirect(route('logistica.index'));

        $request->refresh();
        $this->assertSame('invoiced', $request->status);
        $this->assertNotNull($request->financial_invoice_id);
        $product->refresh();
        $this->assertSame(20, (int) $product->stock);
        $this->assertSame(4, (int) $product->stock_reservado);
        $this->assertDatabaseHas('invoice_items', [
            'fatura_id' => $request->financial_invoice_id,
            'produto_id' => $product->id,
            'quantidade' => 4,
        ]);

        $this->actingAs($admin)
            ->post(route('logistica.requisicoes.deliver', $request->id))
            ->assertRedirect(route('logistica.index'));

        $product->refresh();
        $request->refresh();

        $this->assertSame('delivered', $request->status);
        $this->assertSame(16, (int) $product->stock);
        $this->assertSame(0, (int) $product->stock_reservado);

        $invoice = Invoice::find($request->financial_invoice_id);
        $this->assertNotNull($invoice);
        $this->assertSame($requester->id, $invoice->user_id);
        $this->assertSame('logistics_request', $invoice->origem_tipo);
        $this->assertSame(42.0, (float) $invoice->valor_em_aberto);
        $this->assertSame(0.0, (float) $invoice->valor_pago);
        $this->assertFalse($invoice->oculta);
        $this->actingAs($admin)->post(route('logistica.requisicoes.invoice', $request->id))->assertRedirect(route('logistica.index'));
        $this->assertSame(1, Invoice::where('origem_tipo', 'logistics_request')->where('origem_id', $request->id)->count());
        $this->assertDatabaseMissing('movements', ['origem_tipo' => 'logistics_request', 'origem_id' => $request->id]);
        $this->assertSame(16, (int) $product->fresh()->stock);

        // A sale is represented once in Movimentos, with the original invoice and its articles.
        $financeAdmin = User::factory()->admin()->create();
        $this->actingAs($financeAdmin)
            ->get(route('financeiro.index', ['tab' => 'movimentos']))
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->component('Financeiro/Index')
                ->where('movimentosFinanceiros.0.invoice_id', $invoice->id)
                ->where('movimentosFinanceiros.0.material_sale.items.0.quantity', 4)
                ->where('movimentosFinanceiros.0.material_sale.items.0.total', fn ($value) => (float) $value === 42.0)
                ->where('movimentosFinanceiros.0.material_sale.origin_url', route('logistica.index', ['tab' => 'requisicoes', 'request_id' => $request->id]))
            );

        // Direct deletion must not orphan the requisition or return stock outside Logística.
        $this->actingAs($financeAdmin)->deleteJson(route('financeiro.destroy', $invoice->id))->assertUnprocessable();
        $this->assertSame(16, (int) $product->fresh()->stock);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id]);

        // Manual payment continues to use the canonical allocation, without receipt number.
        $this->actingAs($financeAdmin)->postJson(route('financeiro.payments.allocate'), [
            'amount' => 42,
            'method' => 'dinheiro',
            'payment_date' => now()->toDateString(),
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => 42]],
        ])->assertOk();
        $this->assertNull($invoice->fresh()->numero_recibo);
        $paymentCount = \App\Models\Payment::query()->count();
        $this->actingAs($financeAdmin)->postJson(route('financeiro.payments.allocate'), [
            'amount' => 42, 'method' => 'dinheiro',
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => 42]],
        ])->assertUnprocessable();
        $this->assertSame($paymentCount, \App\Models\Payment::query()->count());

        $fiscal = \App\Models\FiscalDocumentRequest::query()->where('invoice_id', $invoice->id)->sole();
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->actingAs($financeAdmin)->post(route('financeiro.fiscal-document-requests.mark-issued', $fiscal->id), [
            'external_document_number' => 'RC MAT/123',
            'issued_at' => now()->toDateString(),
            'receipt_pdf' => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk();
        $invoice->refresh();
        $this->assertSame('RC MAT/123', $invoice->numero_recibo);
        $this->assertSame(42.0, (float) $invoice->valor_pago);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($invoice->recibo_pdf_path);
        $this->actingAs($financeAdmin)->get(route('financeiro.show', ['financeiro' => $invoice->id, 'receipt' => 1]))->assertDownload('recibo.pdf');
        $this->actingAs($financeAdmin)->post(route('financeiro.fiscal-document-requests.mark-issued', $fiscal->id), [
            'external_document_number' => 'RC MAT/123',
            'receipt_pdf' => UploadedFile::fake()->create('outro.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame($invoice->recibo_pdf_path, $invoice->fresh()->recibo_pdf_path);
        $this->assertSame(1, \App\Models\PaymentAllocation::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(16, (int) $product->fresh()->stock);
    }

    public function test_supplier_purchase_flow_updates_stock_and_finance(): void
    {
        $admin = User::factory()->create();

        $supplier = Supplier::create([
            'nome' => 'Fornecedor Equipamentos SA',
            'nif' => '509999990',
            'email' => 'fornecedor@example.com',
            'telefone' => '912345678',
            'categoria' => 'Equipamentos',
            'ativo' => true,
        ]);

        $product = Product::create([
            'codigo' => 'ART-COMP-01',
            'nome' => 'Palas Técnicas',
            'categoria' => 'Equipamento',
            'preco' => 25.00,
            'stock' => 2,
            'stock_reservado' => 0,
            'stock_minimo' => 1,
            'supplier_id' => $supplier->id,
            'ativo' => true,
        ]);

        $attachment = UploadedFile::fake()->create('fornecedor.pdf', 20, 'application/pdf');

        $this->actingAs($admin)
            ->post(route('logistica.fornecedores.compras.store'), [
                'supplier_id' => $supplier->id,
                'invoice_reference' => 'FAC-2026-009',
                'invoice_date' => now()->toDateString(),
                'document_type' => 'invoice',
                'attachment' => $attachment,
                'items' => [
                    [
                        'article_id' => $product->id,
                        'quantity' => 5,
                        'unit_cost' => 12.40,
                    ],
                ],
            ])
            ->assertRedirect(route('logistica.index'));

        $purchase = SupplierPurchase::query()->latest()->firstOrFail();
        $product->refresh();

        $this->assertSame(7, (int) $product->stock);
        $this->assertSame(12.4, (float) $product->ultimo_custo);
        $this->assertNotNull($purchase->financial_movement_id);
        $this->assertNull($purchase->financial_entry_id);

        $movement = Movement::find($purchase->financial_movement_id);

        $this->assertNotNull($movement);
        $this->assertSame('despesa', $movement->classificacao);
        $this->assertSame(62.0, (float) $movement->valor_total);
        $this->assertSame('supplier_purchase', $movement->origem_tipo);
        $this->assertSame('por_pagar', $movement->estado_pagamento);
        $this->assertDatabaseHas('movement_documents', [
            'movement_id' => $movement->id,
            'document_type' => 'invoice',
            'source_type' => 'logistics',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'article_id' => $product->id,
            'movement_type' => 'entry',
            'reference_type' => 'supplier_purchase',
            'reference_id' => $purchase->id,
        ]);
        $this->assertDatabaseMissing('financial_entries', [
            'origem_tipo' => 'supplier_purchase',
            'origem_id' => $purchase->id,
        ]);
    }

    public function test_equipment_loan_flow_exits_and_returns_stock(): void
    {
        $admin = User::factory()->create();
        $borrower = User::factory()->create();

        $product = Product::create([
            'codigo' => 'ART-EMP-01',
            'nome' => 'Corda Elástica',
            'categoria' => 'Treino Seco',
            'preco' => 9.99,
            'stock' => 6,
            'stock_reservado' => 0,
            'stock_minimo' => 1,
            'ativo' => true,
            'allow_loan' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('logistica.emprestimos.store'), [
                'borrower_user_id' => $borrower->id,
                'borrower_name_snapshot' => $borrower->nome_completo,
                'article_id' => $product->id,
                'quantity' => 2,
                'loan_date' => now()->toDateString(),
                'due_date' => now()->addDays(7)->toDateString(),
            ])
            ->assertRedirect(route('logistica.index'));

        $loan = EquipmentLoan::query()->latest()->firstOrFail();
        $product->refresh();

        $this->assertSame('active', $loan->status);
        $this->assertSame(4, (int) $product->stock);

        $this->actingAs($admin)
            ->post(route('logistica.emprestimos.return', $loan->id))
            ->assertRedirect(route('logistica.index'));

        $loan->refresh();
        $product->refresh();

        $this->assertSame('returned', $loan->status);
        $this->assertNotNull($loan->return_date);
        $this->assertSame(6, (int) $product->stock);

        $this->assertDatabaseHas('stock_movements', [
            'article_id' => $product->id,
            'movement_type' => 'exit',
            'reference_type' => 'equipment_loan',
            'reference_id' => $loan->id,
        ]);

        $this->assertDatabaseHas('stock_movements', [
            'article_id' => $product->id,
            'movement_type' => 'return',
            'reference_type' => 'equipment_loan',
            'reference_id' => $loan->id,
        ]);
    }

    public function test_updating_equipment_loan_adjusts_stock_through_ledger(): void
    {
        $admin = User::factory()->create();
        $borrower = User::factory()->create();

        $product = Product::create([
            'codigo' => 'ART-EMP-UPD-01',
            'nome' => 'Cinto de treino',
            'categoria' => 'Treino Seco',
            'preco' => 9.99,
            'stock' => 6,
            'stock_reservado' => 0,
            'stock_minimo' => 1,
            'ativo' => true,
            'allow_loan' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('logistica.emprestimos.store'), [
                'borrower_user_id' => $borrower->id,
                'borrower_name_snapshot' => $borrower->nome_completo,
                'article_id' => $product->id,
                'quantity' => 2,
                'loan_date' => now()->toDateString(),
                'due_date' => now()->addDays(7)->toDateString(),
            ])
            ->assertRedirect(route('logistica.index'));

        $loan = EquipmentLoan::query()->latest()->firstOrFail();

        $this->actingAs($admin)
            ->put(route('logistica.emprestimos.update', $loan), [
                'borrower_user_id' => $borrower->id,
                'borrower_name_snapshot' => $borrower->nome_completo,
                'article_id' => $product->id,
                'quantity' => 3,
                'loan_date' => now()->toDateString(),
                'due_date' => now()->addDays(7)->toDateString(),
            ])
            ->assertRedirect(route('logistica.index'));

        $this->assertSame(3, (int) $product->fresh()->stock);
        $this->assertDatabaseHas('stock_movements', [
            'article_id' => $product->id,
            'movement_type' => 'exit',
            'quantity' => 1,
            'reference_type' => 'equipment_loan_update',
            'reference_id' => $loan->id,
        ]);
    }

    public function test_deleting_equipment_loan_returns_stock_through_ledger(): void
    {
        $admin = User::factory()->create();
        $borrower = User::factory()->create();

        $product = Product::create([
            'codigo' => 'ART-EMP-DEL-01',
            'nome' => 'Elástico',
            'categoria' => 'Treino Seco',
            'preco' => 9.99,
            'stock' => 6,
            'stock_reservado' => 0,
            'stock_minimo' => 1,
            'ativo' => true,
            'allow_loan' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('logistica.emprestimos.store'), [
                'borrower_user_id' => $borrower->id,
                'borrower_name_snapshot' => $borrower->nome_completo,
                'article_id' => $product->id,
                'quantity' => 2,
                'loan_date' => now()->toDateString(),
                'due_date' => now()->addDays(7)->toDateString(),
            ])
            ->assertRedirect(route('logistica.index'));

        $loan = EquipmentLoan::query()->latest()->firstOrFail();

        $this->actingAs($admin)
            ->delete(route('logistica.emprestimos.destroy', $loan))
            ->assertRedirect(route('logistica.index'));

        $this->assertDatabaseMissing('equipment_loans', ['id' => $loan->id]);
        $this->assertSame(6, (int) $product->fresh()->stock);
        $this->assertDatabaseHas('stock_movements', [
            'article_id' => $product->id,
            'movement_type' => 'return',
            'quantity' => 2,
            'reference_type' => 'equipment_loan_delete',
            'reference_id' => $loan->id,
        ]);
    }

    public function test_updating_invoiced_request_updates_invoice_and_stock_delta(): void
    {
        $admin = User::factory()->create();
        $requesterA = User::factory()->athlete()->create();
        $requesterB = User::factory()->athlete()->create();

        $product = Product::create([
            'codigo' => 'ART-EDIT-01',
            'nome' => 'Pala de Mão',
            'categoria' => 'Material',
            'preco' => 12.00,
            'stock' => 30,
            'stock_reservado' => 0,
            'stock_minimo' => 2,
            'ativo' => true,
            'allow_request' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('logistica.requisicoes.store'), [
                'requester_user_id' => $requesterA->id,
                'requester_name_snapshot' => $requesterA->nome_completo,
                'requester_area' => 'Natação',
                'requester_type' => 'Atleta',
                'status' => 'pending',
                'items' => [
                    [
                        'article_id' => $product->id,
                        'quantity' => 5,
                        'unit_price' => 12.00,
                    ],
                ],
            ])
            ->assertRedirect(route('logistica.index'));

        $request = LogisticsRequest::query()->latest()->firstOrFail();

        $this->actingAs($admin)->post(route('logistica.requisicoes.approve', $request->id))->assertRedirect(route('logistica.index'));
        $this->actingAs($admin)->post(route('logistica.requisicoes.invoice', $request->id))->assertRedirect(route('logistica.index'));

        $request->refresh();
        $this->assertSame('invoiced', $request->status);
        $this->assertNotNull($request->financial_invoice_id);

        $this->actingAs($admin)
            ->put(route('logistica.requisicoes.update', $request->id), [
                'requester_user_id' => $requesterB->id,
                'requester_name_snapshot' => $requesterB->nome_completo,
                'requester_area' => 'Competição',
                'requester_type' => 'Atleta',
                'items' => [
                    [
                        'article_id' => $product->id,
                        'quantity' => 3,
                        'unit_price' => 12.00,
                    ],
                ],
            ])
            ->assertRedirect(route('logistica.index'));

        $request->refresh();
        $product->refresh();
        $invoice = Invoice::findOrFail($request->financial_invoice_id);

        $this->assertSame(30, (int) $product->stock);
        $this->assertSame(3, (int) $product->stock_reservado);
        $this->assertSame($requesterB->id, $invoice->user_id);
        $this->assertEquals(36.00, (float) $invoice->valor_total);
        $this->assertSame('logistics_request', $invoice->origem_tipo);
        $this->assertEquals(0.00, (float) $invoice->valor_pago);
        $this->assertEquals(36.00, (float) $invoice->valor_em_aberto);
        $this->assertDatabaseHas('invoice_items', [
            'fatura_id' => $invoice->id,
            'produto_id' => $product->id,
            'quantidade' => 3,
        ]);
    }

    public function test_deleting_invoiced_request_deletes_invoice_and_restores_stock(): void
    {
        $admin = User::factory()->create();
        $requester = User::factory()->athlete()->create();

        $product = Product::create([
            'codigo' => 'ART-DEL-01',
            'nome' => 'Barbatanas',
            'categoria' => 'Material',
            'preco' => 18.00,
            'stock' => 14,
            'stock_reservado' => 0,
            'stock_minimo' => 2,
            'ativo' => true,
            'allow_request' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('logistica.requisicoes.store'), [
                'requester_user_id' => $requester->id,
                'requester_name_snapshot' => $requester->nome_completo,
                'requester_area' => 'Natação',
                'requester_type' => 'Atleta',
                'status' => 'pending',
                'items' => [
                    [
                        'article_id' => $product->id,
                        'quantity' => 4,
                        'unit_price' => 18.00,
                    ],
                ],
            ])
            ->assertRedirect(route('logistica.index'));

        $request = LogisticsRequest::query()->latest()->firstOrFail();

        $this->actingAs($admin)->post(route('logistica.requisicoes.approve', $request->id))->assertRedirect(route('logistica.index'));
        $this->actingAs($admin)->post(route('logistica.requisicoes.invoice', $request->id))->assertRedirect(route('logistica.index'));

        $request->refresh();
        $invoiceId = $request->financial_invoice_id;
        $this->assertNotNull($invoiceId);

        $this->actingAs($admin)
            ->delete(route('logistica.requisicoes.destroy', $request->id))
            ->assertRedirect(route('logistica.index'));

        $product->refresh();

        $this->assertDatabaseMissing('logistics_requests', ['id' => $request->id]);
        $this->assertDatabaseMissing('invoices', ['id' => $invoiceId]);
        $this->assertSame(14, (int) $product->stock);
        $this->assertSame(0, (int) $product->stock_reservado);
    }

    public function test_updating_delivered_request_updates_invoice_and_adjusts_physical_stock(): void
    {
        $admin = User::factory()->create();
        $requesterA = User::factory()->athlete()->create();
        $requesterB = User::factory()->athlete()->create();

        $product = Product::create([
            'codigo' => 'ART-ED-DEL-01',
            'nome' => 'Pullbuoy',
            'categoria' => 'Material',
            'preco' => 15.00,
            'stock' => 20,
            'stock_reservado' => 0,
            'stock_minimo' => 2,
            'ativo' => true,
            'allow_request' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('logistica.requisicoes.store'), [
                'requester_user_id' => $requesterA->id,
                'requester_name_snapshot' => $requesterA->nome_completo,
                'requester_area' => 'Natação',
                'requester_type' => 'Atleta',
                'status' => 'pending',
                'items' => [[
                    'article_id' => $product->id,
                    'quantity' => 4,
                    'unit_price' => 15.00,
                ]],
            ])
            ->assertRedirect(route('logistica.index'));

        $request = LogisticsRequest::query()->latest()->firstOrFail();

        $this->actingAs($admin)->post(route('logistica.requisicoes.approve', $request->id))->assertRedirect(route('logistica.index'));
        $this->actingAs($admin)->post(route('logistica.requisicoes.invoice', $request->id))->assertRedirect(route('logistica.index'));
        $this->actingAs($admin)->post(route('logistica.requisicoes.deliver', $request->id))->assertRedirect(route('logistica.index'));

        $this->actingAs($admin)
            ->put(route('logistica.requisicoes.update', $request->id), [
                'requester_user_id' => $requesterB->id,
                'requester_name_snapshot' => $requesterB->nome_completo,
                'requester_area' => 'Competição',
                'requester_type' => 'Atleta',
                'items' => [[
                    'article_id' => $product->id,
                    'quantity' => 3,
                    'unit_price' => 15.00,
                ]],
            ])
            ->assertRedirect(route('logistica.index'));

        $request->refresh();
        $product->refresh();
        $invoice = Invoice::findOrFail($request->financial_invoice_id);

        $this->assertSame('delivered', $request->status);
        $this->assertSame(17, (int) $product->stock);
        $this->assertSame(0, (int) $product->stock_reservado);
        $this->assertSame($requesterB->id, $invoice->user_id);
        $this->assertEquals(45.00, (float) $invoice->valor_total);
    }

    public function test_deleting_delivered_request_deletes_invoice_and_restores_physical_stock(): void
    {
        $admin = User::factory()->create();
        $requester = User::factory()->athlete()->create();

        $product = Product::create([
            'codigo' => 'ART-DEL-ENT-01',
            'nome' => 'Prancha',
            'categoria' => 'Material',
            'preco' => 10.00,
            'stock' => 12,
            'stock_reservado' => 0,
            'stock_minimo' => 2,
            'ativo' => true,
            'allow_request' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('logistica.requisicoes.store'), [
                'requester_user_id' => $requester->id,
                'requester_name_snapshot' => $requester->nome_completo,
                'requester_area' => 'Natação',
                'requester_type' => 'Atleta',
                'status' => 'pending',
                'items' => [[
                    'article_id' => $product->id,
                    'quantity' => 3,
                    'unit_price' => 10.00,
                ]],
            ])
            ->assertRedirect(route('logistica.index'));

        $request = LogisticsRequest::query()->latest()->firstOrFail();

        $this->actingAs($admin)->post(route('logistica.requisicoes.approve', $request->id))->assertRedirect(route('logistica.index'));
        $this->actingAs($admin)->post(route('logistica.requisicoes.invoice', $request->id))->assertRedirect(route('logistica.index'));
        $this->actingAs($admin)->post(route('logistica.requisicoes.deliver', $request->id))->assertRedirect(route('logistica.index'));

        $request->refresh();
        $invoiceId = $request->financial_invoice_id;

        $this->actingAs($admin)
            ->delete(route('logistica.requisicoes.destroy', $request->id))
            ->assertRedirect(route('logistica.index'));

        $product->refresh();

        $this->assertDatabaseMissing('logistics_requests', ['id' => $request->id]);
        $this->assertDatabaseMissing('invoices', ['id' => $invoiceId]);
        $this->assertSame(12, (int) $product->stock);
        $this->assertSame(0, (int) $product->stock_reservado);
    }
}
