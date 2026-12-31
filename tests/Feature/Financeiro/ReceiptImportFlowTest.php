<?php

namespace Tests\Feature\Financeiro;

use App\Models\BankReconciliationAlias;
use App\Models\BankStatement;
use App\Models\BankTransactionAllocation;
use App\Models\CostCenter;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ReceiptImportItem;
use App\Models\User;
use App\Services\AccessControl\UserTypeAccessControlService;
use App\Services\Financeiro\ReceiptCommitService;
use App\Services\Financeiro\ReceiptImportService;
use App\Services\Financeiro\ReceiptMatchingService;
use App\Services\Financeiro\ReceiptPdfTextExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class ReceiptImportFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_imports_a_pdf_and_matches_user_by_nif_without_changing_financial_state_before_commit(): void
    {
        $admin = User::factory()->admin()->create();
        [$invoice] = $this->createInvoicesForUser([50.00], '123456789');

        $this->bindExtractor([
            'nif-match.pdf' => "Recibo N RC-001\nData 05/05/2026\nNome Socio Pagamentos\nNIF 123456789\nValor 50,00 EUR\nPeriodo 2026-05",
        ]);

        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'nif-match.pdf', 'contents' => 'PDF-RAW-1'],
        ], $admin);

        $item = $batch->items()->first();
        $invoice->refresh();

        $this->assertNotNull($item);
        $this->assertSame(ReceiptImportItem::STATUS_MATCHED, $item->status);
        $this->assertSame($invoice->user_id, $item->user_id);
        $this->assertSame($invoice->id, $item->invoice_id);
        $this->assertSame('pendente', $invoice->estado_pagamento);
        $this->assertNull($invoice->numero_recibo);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('bank_transaction_allocations', 0);
    }

    public function test_receipt_history_filters_batches_by_issue_day_inclusive(): void
    {
        $this->actingAs($admin = User::factory()->admin()->create());
        $this->bindExtractor(['period.pdf' => "Recibo N RC-555\nData 01/09/2026\nValor 50,00 EUR"]);
        app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'period.pdf', 'contents' => 'PERIOD'],
        ], $admin);
        $url = route('financeiro.receipt-imports.index');
        $this->getJson($url.'?from=2026-09-01&to=2026-09-01')->assertOk()->assertJsonPath('total_batches', 1);
        $this->getJson($url.'?from=2026-08-01&to=2026-08-31')->assertOk()->assertJsonPath('total_batches', 0);
        $this->getJson($url.'?page=2')->assertOk()->assertJsonCount(0, 'batches');
    }

    public function test_it_marks_duplicate_items_by_file_hash_and_receipt_number(): void
    {
        $admin = User::factory()->admin()->create();
        $this->createInvoicesForUser([50.00], '123456789');

        $this->bindExtractor([
            'first.pdf' => "Recibo N RC-100\nNIF 123456789\nValor 50,00 EUR\nData 05/05/2026",
            'same-hash.pdf' => "Recibo N RC-999\nNIF 123456789\nValor 50,00 EUR\nData 06/05/2026",
            'same-number.pdf' => "Recibo N RC-100\nNIF 123456789\nValor 50,00 EUR\nData 07/05/2026",
        ]);

        $firstBatch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'first.pdf', 'contents' => 'DUPLICATE-HASH-CONTENT'],
        ], $admin);

        $hashBatch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'same-hash.pdf', 'contents' => 'DUPLICATE-HASH-CONTENT'],
        ], $admin);
        $numberBatch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'same-number.pdf', 'contents' => 'DIFFERENT-CONTENT'],
        ], $admin);

        $this->assertSame(ReceiptImportItem::STATUS_MATCHED, $firstBatch->items()->first()->status);
        $this->assertSame(ReceiptImportItem::STATUS_DUPLICATE, $hashBatch->items()->first()->status);
        $this->assertSame(ReceiptImportItem::STATUS_DUPLICATE, $numberBatch->items()->first()->status);
    }

    public function test_it_commits_an_imported_receipt_and_marks_the_invoice_paid_with_pdf_path_and_receipt_number(): void
    {
        $admin = User::factory()->admin()->create();
        [$invoice] = $this->createInvoicesForUser([50.00], '123456789');
        $statement = $this->createBankStatement(50.00, 'TRF SEPA RECEBIDA DE ANTONIO MANUEL SILVA REF 12345');

        $this->bindExtractor([
            'commit.pdf' => "Recibo N RC-200\nData 05/05/2026\nNome Socio Pagamentos\nNIF 123456789\nValor 50,00 EUR\nPeriodo 2026-05",
        ]);

        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'commit.pdf', 'contents' => 'COMMIT-CONTENT'],
        ], $admin);
        $item = $batch->items()->first();

        app(ReceiptMatchingService::class)->rematchItem($item, [
            'bank_statement_id' => $statement->id,
        ]);

        app(ReceiptCommitService::class)->commitItems($batch->fresh(), [$item->id], $admin);

        $invoice->refresh();
        $statement->refresh();

        $this->assertSame('pago', $invoice->estado_pagamento);
        $this->assertSame('RC-200', $invoice->numero_recibo);
        $this->assertNotNull($invoice->recibo_pdf_path);
        $this->assertSame('0.00', $invoice->valor_em_aberto);
        $this->assertSame('reconciled', $statement->conciliacao_status);
        $this->assertDatabaseHas('bank_transaction_allocations', [
            'bank_statement_id' => $statement->id,
            'invoice_id' => $invoice->id,
            'valor_alocado' => 50.00,
            'origem' => 'importacao_recibos',
        ]);
        $this->assertDatabaseHas('bank_reconciliation_aliases', [
            'user_id' => $invoice->user_id,
            'raw_description' => 'TRF SEPA RECEBIDA DE ANTONIO MANUEL SILVA REF 12345',
            'extracted_after_de' => 'ANTONIO MANUEL SILVA',
            'normalized_alias' => 'antonio manuel silva',
            'source' => 'receipt_import',
        ]);
    }

    public function test_it_keeps_a_bank_statement_partially_reconciled_when_only_part_of_the_amount_is_allocated(): void
    {
        $admin = User::factory()->admin()->create();
        [$invoice] = $this->createInvoicesForUser([30.00], '123456789');
        $statement = $this->createBankStatement(70.00, 'TRF SEPA RECEBIDA DE MARIA SILVA REF 100');

        $this->bindExtractor([
            'partial.pdf' => "Recibo N RC-300\nData 05/05/2026\nNIF 123456789\nValor 30,00 EUR\nPeriodo 2026-05",
        ]);

        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'partial.pdf', 'contents' => 'PARTIAL-CONTENT'],
        ], $admin);
        $item = $batch->items()->first();

        app(ReceiptMatchingService::class)->rematchItem($item, ['bank_statement_id' => $statement->id]);
        app(ReceiptCommitService::class)->commitItems($batch->fresh(), [$item->id], $admin);

        $statement->refresh();

        $this->assertSame('partial', $statement->conciliacao_status);
        $this->assertSame('30.00', $statement->valor_conciliado);
        $this->assertSame('40.00', $statement->valor_por_conciliar);
    }

    public function test_it_reconciles_a_bank_statement_when_allocations_exhaust_the_available_amount(): void
    {
        $admin = User::factory()->admin()->create();
        [$invoiceA, $invoiceB] = $this->createInvoicesForUser([30.00, 40.00], '123456789');
        $statement = $this->createBankStatement(70.00, 'TRF SEPA RECEBIDA DE PEDRO COSTA REF 200');

        $this->bindExtractor([
            'first-full.pdf' => "Recibo N RC-400\nData 05/05/2026\nNIF 123456789\nValor 30,00 EUR\nPeriodo 2026-05",
            'second-full.pdf' => "Recibo N RC-401\nData 06/05/2026\nNIF 123456789\nValor 40,00 EUR\nPeriodo 2026-06",
        ]);

        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'first-full.pdf', 'contents' => 'FULL-ONE'],
            ['name' => 'second-full.pdf', 'contents' => 'FULL-TWO'],
        ], $admin);

        foreach ($batch->items as $item) {
            app(ReceiptMatchingService::class)->rematchItem($item, ['bank_statement_id' => $statement->id]);
        }

        app(ReceiptCommitService::class)->commitItems($batch->fresh(), $batch->items->pluck('id')->all(), $admin);

        $statement->refresh();

        $this->assertSame('reconciled', $statement->conciliacao_status);
        $this->assertSame('70.00', $statement->valor_conciliado);
        $this->assertSame('0.00', $statement->valor_por_conciliar);
        $this->assertDatabaseHas('bank_transaction_allocations', ['invoice_id' => $invoiceA->id, 'valor_alocado' => 30.00]);
        $this->assertDatabaseHas('bank_transaction_allocations', ['invoice_id' => $invoiceB->id, 'valor_alocado' => 40.00]);
    }

    public function test_it_blocks_commit_when_the_allocation_exceeds_the_bank_statement_available_amount(): void
    {
        $admin = User::factory()->admin()->create();
        [$invoice] = $this->createInvoicesForUser([60.00], '123456789');
        $statement = $this->createBankStatement(40.00, 'TRF SEPA RECEBIDA DE JOAO COSTA REF 300');

        $this->bindExtractor([
            'overflow.pdf' => "Recibo N RC-500\nData 05/05/2026\nNIF 123456789\nValor 60,00 EUR\nPeriodo 2026-05",
        ]);

        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'overflow.pdf', 'contents' => 'OVERFLOW-CONTENT'],
        ], $admin);
        $item = $batch->items()->first();

        app(ReceiptMatchingService::class)->rematchItem($item, ['bank_statement_id' => $statement->id]);

        try {
            app(ReceiptCommitService::class)->commitItems($batch->fresh(), [$item->id], $admin);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'A alocacao excede o valor disponivel do movimento bancario.',
                $exception->errors()['bank_statement_id'][0] ?? null,
            );
        } finally {
            $invoice->refresh();
            $statement->refresh();
            $this->assertSame('pendente', $invoice->estado_pagamento);
            $this->assertSame('unreconciled', $statement->conciliacao_status ?? 'unreconciled');
        }
    }

    public function test_pdf_split_is_atomic_idempotent_and_does_not_queue_new_documents(): void
    {
        $admin = User::factory()->admin()->create();
        [$a, $b] = $this->createInvoicesForUser([30, 40], '123456789');
        $statement = $this->createBankStatement(90, 'TRF SEPA RECEBIDA DE JOAO COSTA REF 300');
        $this->bindExtractor(['mixed.pdf' => "Recibo N RC-888\nData 05/05/2026\nNIF 123456789\nValor 70.00 EUR"]);
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('mixed.pdf', "%PDF-1.4\nsynthetic\n%%EOF");
        $payload = $this->actingAs($admin)->postJson(route('financeiro.receipt-imports.store'), [
            'pdf_file' => $file,
        ])->assertCreated()->json('batch');
        $item = $payload['items'][0];
        $this->assertNull($item['invoice_id']);
        $edit = route('financeiro.receipt-imports.items.update', $item['id']);
        $this->patchJson($edit, ['user_id' => $a->user_id, 'invoice_ids' => [$a->id, $b->id]])->assertOk();
        $this->patchJson($edit, ['bank_statement_id' => $statement->id])->assertOk()->assertJsonCount(2, 'item.invoice_ids');
        $commit = route('financeiro.receipt-imports.commit', $payload['id']);
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($commit, ['item_ids' => [$item['id']]])->assertOk();
        }
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('bank_transaction_allocations', 2);
        $this->assertDatabaseCount('fiscal_document_requests', 0);
        $this->assertSame('20.00', $statement->refresh()->valor_por_conciliar);
        foreach ([$a, $b] as $invoice) {
            $this->assertSame('pago', $invoice->refresh()->estado_pagamento);
            $this->assertSame($item['id'], $invoice->receipt_import_item_id);
            $this->assertSame('RC-888', $invoice->numero_recibo);
        }
        $this->patchJson($edit, ['numero_recibo' => 'RC-999'])->assertUnprocessable();
    }

    public function test_failure_on_second_receipt_rolls_back_first_and_keeps_originals(): void
    {
        $admin = User::factory()->admin()->create();
        [$a, $b] = $this->createInvoicesForUser([30, 40], '123456789');
        $statement = $this->createBankStatement(60, 'TRF SEPA RECEBIDA DE JOAO COSTA REF 300');
        $this->bindExtractor([
            'first.pdf' => "Recibo N RC-111\nNIF 123456789\nValor 30,00 EUR",
            'second.pdf' => "Recibo N RC-222\nNIF 123456789\nValor 40,00 EUR",
        ]);
        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'first.pdf', 'contents' => 'ONE'],
            ['name' => 'second.pdf', 'contents' => 'TWO'],
        ], $admin);
        foreach ($batch->items as $item) {
            app(ReceiptMatchingService::class)->rematchItem($item, [
                'user_id' => $a->user_id, 'invoice_id' => $item->file_name === 'first.pdf' ? $a->id : $b->id,
                'bank_statement_id' => $statement->id,
            ]);
        }
        $this->actingAs($admin)->postJson(route('financeiro.receipt-imports.commit', $batch), [
            'item_ids' => $batch->items->modelKeys(),
        ])->assertJsonValidationErrors('bank_statement_id');
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('bank_transaction_allocations', 0);
        $this->assertDatabaseCount('fiscal_document_requests', 0);
        $this->assertNull($a->refresh()->numero_recibo);
        $this->assertNull($b->refresh()->numero_recibo);
        $this->assertSame('60.00', $statement->refresh()->valor_por_conciliar);
    }

    public function test_ambiguous_totals_require_review_and_changed_pdf_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        [$a] = $this->createInvoicesForUser([40], '123456789');
        $statement = $this->createBankStatement(40, 'TRF SEPA RECEBIDA DE JOAO COSTA REF 300');
        $this->bindExtractor(['review.pdf' => "Recibo N RC-321\nNIF 123456789\n50,00 EUR\n40,00 EUR"]);
        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'review.pdf', 'contents' => 'ORIGINAL'],
        ], $admin);
        $item = $batch->items->first();
        $this->assertNull($item->valor);
        $this->actingAs($admin)->patchJson(route('financeiro.receipt-imports.items.update', $item), [
            'user_id' => $a->user_id, 'invoice_ids' => [$a->id], 'reviewed_amount' => '40.00',
            'bank_statement_id' => $statement->id,
        ])->assertOk();
        $this->assertSame($admin->id, $item->refresh()->metadata['amount_review']['actor_id']);
        $this->assertNull($item->extraction_payload['valor']);
        \Illuminate\Support\Facades\Storage::disk('local')->put($item->storage_path, 'CHANGED');
        $this->postJson(route('financeiro.receipt-imports.commit', $batch), [
            'item_ids' => [$item->id],
        ])->assertJsonValidationErrors('items');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_observation_compares_prior_suggestions_without_changing_settlement(): void
    {
        $admin = User::factory()->admin()->create();
        [$a] = $this->createInvoicesForUser([30], '123456789');
        $statement = $this->createBankStatement(30, 'TRF SEPA RECEBIDA DE JOAO COSTA REF 300');
        $this->travel(-5)->minutes();
        $statement->suggestions()->create([
            'score' => 80, 'status' => 'suggested', 'confidence_label' => 'high',
            'total_bank_amount' => 30, 'total_allocated_amount' => 30,
            'suggested_allocations' => [['invoice_id' => $a->id, 'amount' => 30]],
        ]);
        $this->travelBack();
        app(\App\Services\Financeiro\FinancialSettlementService::class)->settleInvoices([
            ['invoice_id' => $a->id, 'amount' => 30],
        ], ['bank_statement_id' => $statement->id, 'created_by' => $admin->id]);
        $statement->suggestions()->create([
            'score' => 99, 'status' => 'suggested', 'confidence_label' => 'high',
            'total_bank_amount' => 30, 'total_allocated_amount' => 30,
            'suggested_allocations' => [['invoice_id' => 'late', 'amount' => 30]],
        ]);
        $this->artisan('financeiro:observar-conciliacao')->expectsOutputToContain('"exact":1')->assertSuccessful();
        $this->artisan('financeiro:observar-conciliacao --limit=0')->assertExitCode(2);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertDatabaseCount('bank_reconciliation_suggestions', 2);
    }

    public function test_observation_detects_ties_wrong_targets_and_wrong_amounts(): void
    {
        $observer = app(\App\Services\Financeiro\ReconciliationObservation::class);
        $a = ['score' => 88, 'rows' => [['invoice_id' => 'a', 'amount' => 10]]];
        $b = ['score' => 88, 'rows' => [['invoice_id' => 'b', 'amount' => 10]]];
        $this->assertSame('ambiguous', $observer->classify($a['rows'], [$a, $b], '10'));
        $this->assertSame('wrong_target', $observer->classify($a['rows'], [$b], '10'));
        $this->assertSame('no_prediction', $observer->classify($a['rows'], [], '10'));
        $this->assertSame('unsupported', $observer->classify([], [$a], '10'));
        $this->assertSame('wrong_amount', $observer->classify([['invoice_id' => 'a', 'amount' => 9]], [$a], '9'));
    }

    public static function paidReceiptStates(): array
    {
        return [['pending'], ['issued'], ['none']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('paidReceiptStates')]
    public function test_paid_document_reuses_payment_and_request_without_new_financial_records(string $state): void
    {
        $admin = User::factory()->admin()->create();
        [$invoice] = $this->createInvoicesForUser([50], '123456789');
        $statement = $this->createBankStatement(50, 'TRF SEPA RECEBIDA DE TESTE REF 100');
        $payment = app(\App\Services\Financeiro\FinancialSettlementService::class)->settleInvoices([
            ['invoice_id' => $invoice->id, 'amount' => 50],
        ], ['bank_statement_id' => $statement->id, 'created_by' => $admin->id]);
        $request = $invoice->fiscalDocumentRequests()->sole();
        $request->forceFill(['status' => 'pending'])->save();
        if ($state === 'issued') {
            app(\App\Services\Financeiro\FiscalDocumentRequestService::class)->markIssued($request, [
                'external_document_number' => 'RC-710', 'issued_at' => '2026-05-05',
            ], $admin->id);
        } elseif ($state === 'none') {
            $request->forceDelete();
        }
        $before = $statement->refresh()->getAttributes();
        $counts = fn () => collect(['payments', 'payment_allocations', 'bank_transaction_allocations', 'fiscal_document_requests', 'financial_entries', 'mapa_conciliacao', 'stock_movements'])
            ->mapWithKeys(fn ($table) => [$table => \Illuminate\Support\Facades\DB::table($table)->count()])->all();
        $original = $counts();
        $this->bindExtractor(['old.pdf' => "Recibo N RC-710\nData 05/05/2026\nNIF 123456789\nValor 50,00 EUR"]);
        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'old.pdf', 'contents' => 'OLD-RECEIPT'],
        ], $admin);
        $item = $batch->items->sole();
        $this->actingAs($admin)->getJson(route('financeiro.receipt-imports.index', ['paid_user_id' => $invoice->user_id]))
            ->assertOk()->assertJsonPath('invoices.0.id', $invoice->id)->assertJsonPath('invoices.0.valor_total', 50);
        $edit = route('financeiro.receipt-imports.items.update', $item);
        $this->patchJson($edit, [
            'user_id' => $invoice->user_id, 'invoice_ids' => [$invoice->id], 'link_paid' => true, 'notes' => 'Original conferido',
        ])->assertOk()->assertJsonPath('item.is_ready', true)->assertJsonPath('item.notes', 'Original conferido')->assertJsonPath('item.bank_statement_id', null);
        $commit = route('financeiro.receipt-imports.commit', $batch);
        $this->postJson($commit, ['item_ids' => [$item->id]])->assertUnprocessable();
        $payload = ['item_ids' => [$item->id], 'link_ids' => [$item->id]];
        $item->refresh()->forceFill(['valor' => 49.99])->save();
        $this->postJson($commit, $payload)->assertUnprocessable();
        if ($state !== 'none') {
            $this->assertSame($state, $request->refresh()->status);
        }
        if ($state === 'issued') {
            $item->forceFill(['valor' => 50, 'numero_recibo' => 'RC-CONFLICT'])->save();
            $this->postJson($commit, $payload)->assertUnprocessable();
            $this->assertSame('RC-710', $invoice->refresh()->numero_recibo);
            $item->numero_recibo = 'RC-710';
        }
        $item->forceFill(['valor' => 50])->save();
        $this->postJson($commit, $payload)->assertOk();
        $this->postJson($commit, $payload)->assertOk();
        if ($state !== 'none') {
            $this->assertSame('issued', $request->refresh()->status);
            $this->assertSame($admin->id, $request->issued_by);
        }
        $this->assertSame('RC-710', $invoice->refresh()->numero_recibo);
        $this->assertSame($item->storage_path, $invoice->recibo_pdf_path);
        $this->assertSame([$payment->id], $item->refresh()->metadata['payment_ids']);
        $this->assertSame($before, $statement->refresh()->getAttributes());
        $this->assertSame($original, $counts());
    }

    public function test_grouped_receipt_approval_binds_the_full_bank_amount_and_never_issues(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Bus::fake();
        $actor = User::factory()->admin()->create();
        [$a, $b, $c] = $this->createInvoicesForUser([30, 20, 10], '123456789');
        $b->update(['tipo' => 'inscricao']);
        $c->update(['tipo' => 'material']);
        $bank = $this->createBankStatement(65, 'Mensalidade, inscrição, material e crédito');
        $payment = app(\App\Services\Financeiro\FinancialSettlementService::class)->settleInvoices([
            ['invoice_id' => $a->id, 'amount' => 30],
            ['invoice_id' => $b->id, 'amount' => 20],
            ['invoice_id' => $c->id, 'amount' => 10],
        ], ['bank_statement_id' => $bank->id, 'created_by' => $actor->id, 'create_credit' => true]);
        $requests = \App\Models\FiscalDocumentRequest::query()->whereIn('invoice_id', [$a->id, $b->id, $c->id])->orderBy('id')->get();
        $this->assertCount(3, $requests);
        foreach ($requests as $row) {
            $row->update(['status' => 'pending', 'customer_tax_number' => '123456789', 'customer_name' => 'Socio Pagamentos']);
        }
        $url = fn ($row) => route('financeiro.fiscal-document-requests.mark-in-progress', $row);
        $preview = ['payment_receipt_preview' => true];
        $this->actingAs(User::factory()->create())->postJson($url($requests->first()), $preview)->assertForbidden();
        $this->actingAs($actor);
        $plan = $this->postJson($url($requests->first()), $preview)->assertOk()
            ->assertJsonPath('data.total_received_cents', 6500)->assertJsonPath('data.lines_total_cents', 6500)
            ->assertJsonPath('data.approval_eligible', true)->assertJsonPath('data.approval_current', false)
            ->assertJsonPath('data.safe_to_issue', false)->json('data');
        $this->assertSame(1500, collect($plan['lines'])->where('requested_article', 'Donativo')->sum('amount_cents'));
        $this->assertSame(3000, collect($plan['lines'])->where('requested_article', 'Mensalidade')->sum('amount_cents'));
        $this->assertSame(2000, collect($plan['lines'])->where('requested_article', 'Inscrição')->sum('amount_cents'));
        $this->assertNull(data_get($payment->fresh()->metadata, 'grouped_fiscal_approval'));
        $token = $plan['approval_token'];
        $this->postJson($url($requests->last()), $preview)->assertOk()->assertJsonPath('data.approval_token', $token);
        $approve = $preview + ['approve_group' => true, 'token' => $token];

        $changed = $requests->last();
        $changed->update(['customer_tax_number' => '987654321']);
        $this->postJson($url($requests->first()), $approve)->assertUnprocessable();
        $changed->update(['customer_tax_number' => '123456789']);
        $this->postJson($url($requests->first()), $approve)->assertOk()->assertJsonPath('data.approval_current', true);
        $stored = data_get($payment->fresh()->metadata, 'grouped_fiscal_approval');
        $this->assertSame($actor->id, $stored['approved_by']);
        $this->postJson($url($requests->last()), $approve)->assertOk()->assertJsonPath('data.approval_current', true);
        $this->assertSame($stored, data_get($payment->fresh()->metadata, 'grouped_fiscal_approval'));
        $changed->update(['description' => 'Descrição revista']);
        $this->postJson($url($requests->last()), $preview)->assertOk()->assertJsonPath('data.approval_current', false);
        $this->postJson($url($requests->first()), $approve)->assertUnprocessable();
        foreach ($requests as $row) {
            $this->assertSame('pending', $row->fresh()->status);
            $this->assertNull($row->fresh()->external_document_number);
        }
        $this->assertSame(5.0, (float) $payment->credits()->sole()->amount);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 3);
        $this->assertDatabaseCount('receipt_import_items', 0);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_grouped_provider_continuation_reuses_the_reserved_key_after_lost_reply(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Bus::fake();
        $actor = User::factory()->admin()->create();
        [$a, $b, $c] = $this->createInvoicesForUser([30, 20, 10], '123456789');
        $b->update(['tipo' => 'inscricao']);
        $c->update(['tipo' => 'material']);
        $bank = $this->createBankStatement(65, 'Pagamento agrupado');
        $payment = app(\App\Services\Financeiro\FinancialSettlementService::class)->settleInvoices([
            ['invoice_id' => $a->id, 'amount' => 30],
            ['invoice_id' => $b->id, 'amount' => 20],
            ['invoice_id' => $c->id, 'amount' => 10],
        ], ['bank_statement_id' => $bank->id, 'created_by' => $actor->id, 'create_credit' => true]);
        $requests = \App\Models\FiscalDocumentRequest::query()->whereIn('invoice_id', [$a->id, $b->id, $c->id])->orderBy('id')->get();
        $this->assertCount(3, $requests);
        foreach ($requests as $row) {
            $row->update(['status' => 'pending', 'customer_tax_number' => '123456789', 'customer_name' => 'Socio Pagamentos']);
        }
        $approval = app(\App\Services\Financeiro\FiscalGroupedReceiptApprovalService::class);
        $token = $approval->preview($requests->first())['approval_token'];
        $this->assertNotNull($token);
        $approval->approve($requests->first(), $actor->id, $token);
        $pdf = app(\App\Services\Financeiro\Wintouch\ReceiptTrial::class)->sample(65);
        $provider = new class($pdf) implements \App\Services\Financeiro\FiscalProvider\GroupedFiscalReceiptProvider {
            public array $calls = [];
            public array $documents = [];

            public function __construct(private string $pdf) {}

            public function issueGroupedReceiptIdempotently(array $payload, string $key): \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact
            {
                $this->calls[] = [$key, $payload];
                if (! isset($this->documents[$key])) {
                    $this->documents[$key] = new \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact(
                        'fake-grouped-65', 'RC-GROUP-65', '2026-07-05', 6500, '123456789', $this->pdf
                    );
                    throw new \RuntimeException('Simulated lost reply after issuance');
                }

                return $this->documents[$key];
            }
        };
        $continuation = app(\App\Services\Financeiro\FiscalGroupedReceiptContinuation::class);
        config(['fiscal.operation_mode' => 'provider_api', 'fiscal.auto_grouped_receipt_enabled' => true]);
        $this->assertSame(0, $continuation->dispatch());
        $this->app->instance(\App\Services\Financeiro\FiscalProvider\GroupedFiscalReceiptProvider::class, $provider);
        config(['fiscal.auto_grouped_receipt_enabled' => false]);
        $continuation->continuePayment($payment->id);
        $this->assertCount(0, $provider->calls);
        config(['fiscal.auto_grouped_receipt_enabled' => true]);
        $this->assertSame(1, $continuation->dispatch());
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\Financeiro\ContinueGroupedFiscalReceipt::class);

        // A stale approval before the first reservation is not an uncertain emission.
        $requests->last()->update(['description' => 'Descrição revista antes da emissão']);
        $continuation->continuePayment($payment->id);
        $review = data_get($payment->fresh()->metadata, 'grouped_fiscal_issue');
        $this->assertSame('needs_review', $review['state']);
        $this->assertSame('approval_changed_before_submission', $review['reason']);
        $this->assertSame(0, $review['attempts']);
        $this->assertCount(0, $provider->calls);
        $this->assertSame(0, $continuation->dispatch());
        $continuation->continuePayment($payment->id);
        $this->assertSame($review, data_get($payment->fresh()->metadata, 'grouped_fiscal_issue'));

        // Use the existing authorized resolution endpoint, then the scheduler resumes.
        $url = route('financeiro.fiscal-document-requests.mark-in-progress', $requests->first());
        $this->actingAs($actor);
        $plan = $this->postJson($url, ['payment_receipt_preview' => true])->assertOk()
            ->assertJsonPath('data.issue_reapproval_required', true)->assertJsonPath('data.approval_current', false)->json('data');
        $this->postJson($url, ['payment_receipt_preview' => true, 'approve_group' => true, 'token' => $token])->assertUnprocessable();
        $newToken = $plan['approval_token'];
        $this->assertNotSame($token, $newToken);
        $this->postJson($url, ['payment_receipt_preview' => true, 'approve_group' => true, 'token' => $newToken])
            ->assertOk()->assertJsonPath('data.approval_current', true)->assertJsonPath('data.issue_reapproval_required', false);
        $this->assertNull(data_get($payment->fresh()->metadata, 'grouped_fiscal_issue'));
        $this->assertSame($token, data_get($payment->fresh()->metadata, 'grouped_fiscal_approval.reapproved_after.previous_token'));
        $token = $newToken;
        $this->assertSame(1, $continuation->dispatch());
        $continuation->continuePayment($payment->id);
        $state = data_get($payment->fresh()->metadata, 'grouped_fiscal_issue');
        $this->assertSame('retrying', $state['state']);
        $this->assertSame(1, $state['attempts']);
        $this->assertSame($token, $state['token']);
        $this->assertSame('clubos-grouped-fiscal-'.$payment->id, $state['key']);
        $this->assertDatabaseCount('receipt_import_items', 0);
        $this->actingAs($actor)->postJson(route('financeiro.fiscal-document-requests.mark-issued', $requests->first()), [
            'external_document_number' => 'NO-SECOND-DOCUMENT',
        ])->assertUnprocessable();
        $continuation->continuePayment($payment->id);
        $this->assertCount(1, $provider->calls);
        $this->travel(6)->minutes();
        $continuation->continuePayment($payment->id);
        $continuation->continuePayment($payment->id);
        $this->travelBack();
        $this->assertCount(2, $provider->calls);
        $this->assertSame($provider->calls[0], $provider->calls[1]);
        $this->assertCount(1, $provider->documents);
        $payload = $provider->calls[0][1];
        $this->assertSame(6500, $payload['amount_cents']);
        $this->assertSame(1500, collect($payload['lines'])->where('article', 'Donativo')->sum('amount_cents'));
        $this->assertSame('completed', data_get($payment->fresh()->metadata, 'grouped_fiscal_issue.state'));
        $this->assertDatabaseCount('receipt_import_items', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 3);
        $this->assertSame(5.0, (float) $payment->credits()->sole()->amount);
        foreach ($requests as $row) {
            $this->assertSame('issued', $row->fresh()->status);
            $this->assertSame('fake-grouped-65', $row->fresh()->external_document_id);
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_grouped_issue_after_provider_attempt_cannot_be_reset_by_new_approval(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Bus::fake();
        $actor = User::factory()->admin()->create();
        [$a, $b] = $this->createInvoicesForUser([30, 20], '123456789');
        $b->update(['tipo' => 'inscricao']);
        $bank = $this->createBankStatement(55, 'Pagamento agrupado');
        $payment = app(\App\Services\Financeiro\FinancialSettlementService::class)->settleInvoices([
            ['invoice_id' => $a->id, 'amount' => 30],
            ['invoice_id' => $b->id, 'amount' => 20],
        ], ['bank_statement_id' => $bank->id, 'created_by' => $actor->id, 'create_credit' => true]);
        $requests = \App\Models\FiscalDocumentRequest::query()->whereIn('invoice_id', [$a->id, $b->id])->orderBy('id')->get();
        foreach ($requests as $row) {
            $row->update(['status' => 'pending', 'customer_tax_number' => '123456789', 'customer_name' => 'Socio Pagamentos']);
        }
        $approval = app(\App\Services\Financeiro\FiscalGroupedReceiptApprovalService::class);
        $token = $approval->preview($requests->first())['approval_token'];
        $approval->approve($requests->first(), $actor->id, $token);
        $this->mock(\App\Services\Financeiro\FiscalProvider\GroupedFiscalReceiptProvider::class, function ($mock) {
            $mock->shouldReceive('issueGroupedReceiptIdempotently')->once()->andThrow(new \RuntimeException('Simulated uncertain result'));
        });
        config(['fiscal.operation_mode' => 'provider_api', 'fiscal.auto_grouped_receipt_enabled' => true]);
        $continuation = app(\App\Services\Financeiro\FiscalGroupedReceiptContinuation::class);
        $continuation->continuePayment($payment->id);
        $this->assertSame(1, data_get($payment->fresh()->metadata, 'grouped_fiscal_issue.attempts'));
        $requests->last()->update(['description' => 'Descrição alterada após tentativa']);
        $this->travel(6)->minutes();
        $continuation->continuePayment($payment->id);
        $this->travelBack();
        $state = data_get($payment->fresh()->metadata, 'grouped_fiscal_issue');
        $this->assertSame('needs_review', $state['state']);
        $this->assertSame('approval_changed', $state['reason']);
        $this->assertSame($token, $state['token']);
        $this->assertSame(1, $state['attempts']);
        $url = route('financeiro.fiscal-document-requests.mark-in-progress', $requests->first());
        $plan = $this->actingAs($actor)->postJson($url, ['payment_receipt_preview' => true])->assertOk()
            ->assertJsonPath('data.issue_reapproval_required', false)->json('data');
        $this->assertNotNull($plan['approval_token']);
        $this->postJson($url, ['payment_receipt_preview' => true, 'approve_group' => true, 'token' => $plan['approval_token']])->assertUnprocessable();
        $this->assertSame(0, $continuation->dispatch());
        $continuation->continuePayment($payment->id);
        $this->assertSame($state, data_get($payment->fresh()->metadata, 'grouped_fiscal_issue'));
        $this->assertDatabaseCount('receipt_import_items', 0);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_grouped_archive_failure_recovers_original_without_issuing_again(): void
    {
        $this->assertGroupedArchiveRecovery(false);
    }

    public function test_grouped_archive_recovery_rejects_a_different_original_without_issuing_again(): void
    {
        $this->assertGroupedArchiveRecovery(true);
    }

    public function test_grouped_archive_recovery_retries_transient_read_failure(): void
    {
        $this->assertGroupedArchiveRecovery(false, true);
    }

    private function assertGroupedArchiveRecovery(bool $differentOriginal, bool $transient = false): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Bus::fake();
        $actor = User::factory()->admin()->create();
        [$a, $b] = $this->createInvoicesForUser([30, 20], '123456789');
        $b->update(['tipo' => 'inscricao']);
        $bank = $this->createBankStatement(55, 'Pagamento agrupado');
        $payment = app(\App\Services\Financeiro\FinancialSettlementService::class)->settleInvoices([
            ['invoice_id' => $a->id, 'amount' => 30],
            ['invoice_id' => $b->id, 'amount' => 20],
        ], ['bank_statement_id' => $bank->id, 'created_by' => $actor->id, 'create_credit' => true]);
        $requests = \App\Models\FiscalDocumentRequest::query()->whereIn('invoice_id', [$a->id, $b->id])->orderBy('id')->get();
        foreach ($requests as $row) {
            $row->update(['status' => 'pending', 'customer_tax_number' => '123456789', 'customer_name' => 'Socio Pagamentos']);
        }
        $approval = app(\App\Services\Financeiro\FiscalGroupedReceiptApprovalService::class);
        $token = $approval->preview($requests->first())['approval_token'];
        $approval->approve($requests->first(), $actor->id, $token);
        $pdf = app(\App\Services\Financeiro\Wintouch\ReceiptTrial::class)->sample(55);
        $artifact = new \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact('known-original-55', 'RC-55', '2026-07-05', 5500, '123456789', $pdf);
        $retrieved = $differentOriginal
            ? new \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact('known-original-55', 'RC-OTHER', '2026-07-05', 5500, '123456789', $pdf)
            : $artifact;
        $this->mock(\App\Services\Financeiro\FiscalProvider\GroupedFiscalReceiptProvider::class, function ($mock) use ($artifact) {
            $mock->shouldReceive('issueGroupedReceiptIdempotently')->once()->andReturn($artifact);
        });
        $read = Mockery::mock(\App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifactProvider::class);
        $read->shouldReceive('provider')->andReturn('wintouch');
        $read->shouldNotReceive('issueReceipt');
        if ($transient) {
            $read->shouldReceive('fetchIssuedReceipt')->once()->with($artifact->externalId)->andThrow(new \RuntimeException('Simulated read timeout'));
        }
        $read->shouldReceive('fetchIssuedReceipt')->once()->with($artifact->externalId)->andReturn($retrieved);
        $this->app->instance(\App\Services\Financeiro\FiscalProvider\FiscalDocumentProviderAdapter::class, $read);
        $realArchive = app(ReceiptImportService::class);
        $this->mock(ReceiptImportService::class, function ($mock) use ($payment, $token, $artifact) {
            $mock->shouldReceive('archiveApprovedGroupedReceipt')->once()->with($payment->id, $token, $artifact)
                ->andThrow(new \RuntimeException('Simulated disk failure'));
        });
        config(['fiscal.operation_mode' => 'provider_api', 'fiscal.auto_grouped_receipt_enabled' => true, 'fiscal.auto_archive_enabled' => false]);
        $continuation = app(\App\Services\Financeiro\FiscalGroupedReceiptContinuation::class);
        $continuation->continuePayment($payment->id);
        $state = data_get($payment->fresh()->metadata, 'grouped_fiscal_issue');
        $this->assertSame('archive_pending', $state['state']);
        $this->assertSame($artifact->externalId, $state['external_id']);
        $this->assertSame($artifact->fingerprint(), $state['artifact_fingerprint']);
        $this->assertSame(1, $state['attempts']);
        $this->assertSame(1, $state['archive_attempts']);
        $this->assertDatabaseCount('receipt_import_items', 0);
        $this->assertGroupedBankReversalBlocked($bank, $payment);
        $this->assertSame(0, $continuation->dispatch());
        $this->travel(6)->minutes();
        $continuation->continuePayment($payment->id);
        $continuation->recoverArchive($payment->id);
        $this->assertSame(0, $continuation->dispatchArchive());

        // Recovery uses the separate archive opt-in and does not need issuance enabled.
        config(['fiscal.auto_archive_enabled' => true, 'fiscal.auto_grouped_receipt_enabled' => false]);
        $this->app->instance(ReceiptImportService::class, $realArchive);
        $continuation = app(\App\Services\Financeiro\FiscalGroupedReceiptContinuation::class);
        $this->assertSame(1, $continuation->dispatchArchive());
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\Financeiro\RecoverGroupedFiscalReceipt::class);
        $continuation->recoverArchive($payment->id);
        $continuation->recoverArchive($payment->id);
        if ($transient) {
            $this->assertSame('archive_pending', data_get($payment->fresh()->metadata, 'grouped_fiscal_issue.state'));
            $this->assertSame(0, $continuation->dispatchArchive());
            $this->travel(11)->minutes();
            $this->assertSame(1, $continuation->dispatchArchive());
            $continuation->recoverArchive($payment->id);
        }
        $this->travelBack();
        $state = data_get($payment->fresh()->metadata, 'grouped_fiscal_issue');
        $this->assertSame(1, $state['attempts']);
        $this->assertSame($transient ? 3 : 2, $state['archive_attempts']);
        $this->assertSame($differentOriginal ? 'needs_review' : 'completed', $state['state']);
        $this->assertSame(0, $continuation->dispatchArchive());
        $this->assertDatabaseCount('receipt_import_items', $differentOriginal ? 0 : 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 2);
        $this->assertSame(5.0, (float) $payment->credits()->sole()->amount);
        foreach ($requests as $request) {
            $this->assertSame($differentOriginal ? 'pending' : 'issued', $request->fresh()->status);
            $this->assertSame($differentOriginal ? null : $artifact->externalId, $request->fresh()->external_document_id);
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_provider_grouped_original_closes_all_requests_once_without_new_money(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Bus::fake();
        $actor = User::factory()->admin()->create();
        [$a, $b] = $this->createInvoicesForUser([30, 20], '123456789');
        $bank = $this->createBankStatement(55, 'Pagamento agrupado');
        $payment = app(\App\Services\Financeiro\FinancialSettlementService::class)->settleInvoices([
            ['invoice_id' => $a->id, 'amount' => 30],
            ['invoice_id' => $b->id, 'amount' => 20],
        ], ['bank_statement_id' => $bank->id, 'created_by' => $actor->id, 'create_credit' => true]);
        $requests = \App\Models\FiscalDocumentRequest::query()->whereIn('invoice_id', [$a->id, $b->id])->orderBy('id')->get();
        $this->assertCount(2, $requests);
        foreach ($requests as $row) {
            $row->update(['status' => 'pending', 'customer_tax_number' => '123456789', 'customer_name' => 'Socio Pagamentos']);
        }
        $approval = app(\App\Services\Financeiro\FiscalGroupedReceiptApprovalService::class);
        $token = $approval->preview($requests->first())['approval_token'];
        $this->assertNotNull($token);
        $pdf = app(\App\Services\Financeiro\Wintouch\ReceiptTrial::class)->sample(55);
        $artifact = fn ($amount = 5500, $nif = '123456789', $number = 'RC-GROUP-01', $id = 'fake-group-1', $date = '2026-06-05') =>
            new \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact($id, $number, $date, $amount, $nif, $pdf);
        $archive = app(ReceiptImportService::class);
        $reject = function ($original, $key) use ($archive, $payment): void {
            try {
                $archive->archiveApprovedGroupedReceipt($payment->id, $key, $original);
                $this->fail('A conflicting original must not be archived.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('receipt_import_items', 0);
            }
        };
        $reject($artifact(), $token);
        $approval->approve($requests->first(), $actor->id, $token);
        $reject($artifact(3000), $token);
        $reject($artifact(nif: '987654321'), $token);
        $reject($artifact(date: '2026-05-01'), $token);
        $reject($artifact(), str_repeat('0', 64));
        $changed = $requests->last();
        $changed->update(['customer_tax_number' => '987654321']);
        $reject($artifact(), $token);
        $changed->update(['customer_tax_number' => '123456789']);

        $counts = fn () => collect(['payments', 'payment_allocations', 'account_credits', 'bank_transaction_allocations', 'fiscal_document_requests', 'financial_entries', 'mapa_conciliacao'])
            ->mapWithKeys(fn ($table) => [$table => \Illuminate\Support\Facades\DB::table($table)->count()])->all();
        $before = $counts();
        $creditBefore = $payment->credits()->sole()->getAttributes();
        $bankBefore = $bank->fresh()->getAttributes();
        $item = $archive->archiveApprovedGroupedReceipt($payment->id, $token, $artifact());
        $this->assertSame($item->id, $archive->archiveApprovedGroupedReceipt($payment->id, $token, $artifact())->id);
        $this->assertDatabaseCount('receipt_import_items', 1);
        $this->assertDatabaseCount('receipt_import_batches', 1);
        $this->assertSame('imported', $item->status);
        $this->assertSame(55.0, (float) $item->valor);
        $this->assertSame($pdf, \Illuminate\Support\Facades\Storage::disk('local')->get($item->storage_path));
        foreach ($requests as $row) {
            $row = $row->fresh();
            $this->assertSame('issued', $row->status);
            $this->assertSame('fake-group-1', $row->external_document_id);
            $this->assertSame('RC-GROUP-01', $row->external_document_number);
            $this->assertSame($item->id, $row->invoice->receipt_import_item_id);
            $this->assertSame('completed', data_get($row->metadata, 'receipt_archive.state'));
            $this->assertFalse(data_get($row->metadata, 'grouped_receipt.delivery_requested'));
        }
        $this->assertSame($before, $counts());
        $this->assertSame($creditBefore, $payment->credits()->sole()->getAttributes());
        $this->assertSame($bankBefore, $bank->fresh()->getAttributes());

        $allocation = $payment->allocations()->where('invoice_id', $a->id)->sole();
        $projection = BankTransactionAllocation::query()->create([
            'bank_statement_id' => $bank->id, 'invoice_id' => $a->id, 'user_id' => $a->user_id,
            'payment_id' => $payment->id, 'payment_allocation_id' => $allocation->id,
            'receipt_import_item_id' => $item->id,
            'mapa_conciliacao_id' => $bank->reconciliationMaps()->where('payment_allocation_id', $allocation->id)->value('id'),
            'valor_alocado' => $allocation->amount,
            'status' => BankTransactionAllocation::STATUS_CONFIRMED, 'origem' => 'importacao_recibos',
            'created_by' => $actor->id, 'committed_by' => $actor->id, 'committed_at' => now(),
        ]);
        $this->assertGroupedBankReversalBlocked($bank, $payment);
        $this->assertSame(BankTransactionAllocation::STATUS_CONFIRMED, $projection->fresh()->status);
        $this->assertSame('imported', $item->fresh()->status);

        try {
            $archive->archiveApprovedGroupedReceipt($payment->id, $token, $artifact(id: 'fake-group-2'));
            $this->fail('A second provider identity cannot replace the original.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('receipt_import_items', 1);
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    private function assertGroupedBankReversalBlocked(BankStatement $bank, \App\Models\Payment $payment): void
    {
        $snapshot = fn () => collect([
            'payments', 'payment_allocations', 'account_credits', 'bank_transaction_allocations',
            'bank_statements', 'fiscal_document_requests', 'receipt_import_items', 'mapa_conciliacao',
        ])->mapWithKeys(fn ($table) => [$table => \Illuminate\Support\Facades\DB::table($table)->orderBy('id')->get()->toArray()])->all();
        $before = $snapshot();

        try {
            app(\App\Services\Financeiro\BankReconciliationService::class)->unreconcile($bank);
            $this->fail('A reserved or issued fiscal original must block bank reversal.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('extrato', $exception->errors());
            $this->assertStringContainsString('fiscal', $exception->errors()['extrato'][0]);
        }

        $this->assertEquals($before, $snapshot());
        $this->assertSame(\App\Models\Payment::STATUS_CONFIRMED, $payment->fresh()->status);
    }

    public function test_exact_bank_suggestion_prepares_one_full_fiscal_receipt_without_gmail(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Mail::fake();
        config(['payment_evidence.gmail_enabled' => false, 'payment_evidence.auto_reconcile_enabled' => false]);
        $actor = User::factory()->admin()->create();
        [$a, $b] = $this->createInvoicesForUser([30, 20], '123456789');
        $bank = $this->createBankStatement(50, 'Mensalidades');
        $bank->update(['data_movimento' => '2026-06-05']);
        $suggestion = \App\Models\BankReconciliationSuggestion::query()->create([
            'bank_statement_id' => $bank->id, 'user_id' => $a->user_id,
            'status' => 'suggested', 'score' => 100, 'confidence_label' => 'very_high',
            'total_bank_amount' => 50, 'total_allocated_amount' => 50, 'unallocated_amount' => 0,
            'suggested_allocations' => [
                ['invoice_id' => $a->id, 'amount' => 30],
                ['invoice_id' => $b->id, 'amount' => 20],
            ],
            'matched_rules' => ['confirmed_alias'], 'explanation' => 'Sugestão exata do extrato',
        ]);
        $route = route('financeiro.bank-reconciliation-suggestions.confirm', $suggestion);
        $this->actingAs($actor)->postJson($route, [])->assertOk();
        $this->postJson($route, [])->assertUnprocessable();
        $payment = \App\Models\Payment::query()->where('bank_statement_id', $bank->id)->sole();
        $this->assertDatabaseCount('payment_email_evidence', 0);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 2);
        $requests = \App\Models\FiscalDocumentRequest::query()->whereIn('invoice_id', [$a->id, $b->id])->get();
        $this->assertCount(2, $requests);
        foreach ($requests as $row) {
            $row->update(['status' => 'pending', 'customer_tax_number' => '123456789', 'customer_name' => 'Socio Pagamentos']);
        }
        $plan = app(\App\Services\Financeiro\FiscalGroupedReceiptApprovalService::class)->preview($requests->first());
        $this->assertSame($payment->id, $plan['payment_id']);
        $this->assertSame(5000, $plan['total_received_cents']);
        $this->assertSame(5000, $plan['lines_total_cents']);
        $this->assertTrue($plan['approval_eligible']);
        $this->assertFalse($plan['approval_current']);
        $this->assertDatabaseMissing('fiscal_document_requests', ['status' => 'issued']);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_approved_grouped_registration_is_issued_and_archived_once_by_simulated_provider(): void
    {
        $this->assertApprovedGroupedRegistrationReceipt(false);
    }

    public function test_approved_mixed_registration_material_and_credit_use_one_full_receipt(): void
    {
        $this->assertApprovedGroupedRegistrationReceipt(true);
    }

    public function test_approved_grouped_provider_original_continues_to_single_delivery_when_enabled(): void
    {
        $this->assertApprovedGroupedRegistrationReceipt(true, deliver: true);
    }

    private function assertApprovedGroupedRegistrationReceipt(bool $withCredit, bool $deliver = false): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['fiscal.auto_receipt_delivery_enabled' => $deliver,
            'mail.mailers.smtp' => ['transport' => 'array']]);
        \Illuminate\Support\Facades\Mail::purge('smtp');
        \Illuminate\Support\Facades\Bus::fake();
        $actor = User::factory()->admin()->create();
        config(['payment_evidence.gmail_enabled' => false, 'payment_evidence.auto_reconcile_enabled' => false]);
        $invoices = $this->createInvoicesForUser($withCredit ? [30, 10] : [30], '123456789');
        $invoice = $invoices[0];
        $invoice->user->forceFill(['email' => 'atleta@bscn.pt', 'email_utilizador' => null])->save();
        $material = $invoices[1] ?? null;
        $material?->update(['tipo' => 'material']);
        $total = $withCredit ? 65 : 50;
        $totalCents = $total * 100;
        $expectedArticles = ['Mensalidade' => 3000, 'Inscrição' => 2000] + ($withCredit ? ['Donativo' => 1500] : []);
        $movement = \App\Models\Movement::query()->create([
            'user_id' => $invoice->user_id, 'classificacao' => 'receita', 'tipo' => 'inscricao',
            'origem_tipo' => 'season_registration', 'origem_id' => $invoice->id,
            'data_emissao' => '2026-05-01', 'data_vencimento' => '2026-05-10',
            'centro_custo_id' => $invoice->centro_custo_id, 'estado_pagamento' => 'pendente', 'valor_total' => 20,
            'observacoes' => 'Inscrição anual',
        ]);
        $bank = $this->createBankStatement($total, 'Mensalidade e inscrição');
        $invoiceAllocations = [['invoice_id' => $invoice->id, 'amount' => 30]];
        if ($material) {
            $invoiceAllocations[] = ['invoice_id' => $material->id, 'amount' => 10];
        }
        $payload = [
            'credit_user_id' => $invoice->user_id, 'create_credit' => $withCredit,
            'invoices' => $invoiceAllocations,
            'movements' => [['movement_id' => $movement->id, 'amount' => 20]],
        ];
        if ($withCredit) {
            // Manual bank-statement allocation with no Gmail evidence.
            $this->actingAs($actor)->postJson(route('financeiro.bank-statements.allocate', $bank), $payload)->assertOk();
        } else {
            // The bank's assisted suggestion uses the same canonical allocation.
            $suggestion = \App\Models\BankReconciliationSuggestion::query()->create([
                'bank_statement_id' => $bank->id, 'user_id' => $invoice->user_id,
                'status' => 'suggested', 'score' => 80, 'confidence_label' => 'high',
                'total_bank_amount' => 50, 'total_allocated_amount' => 30, 'unallocated_amount' => 20,
                'suggested_allocations' => $invoiceAllocations, 'matched_rules' => ['confirmed_alias'],
                'explanation' => 'Sugestão de mensalidade no extrato',
            ]);
            $this->actingAs($actor)->postJson(route('financeiro.bank-reconciliation-suggestions.confirm', $suggestion), $payload)->assertOk();
            $this->assertSame('confirmed', $suggestion->fresh()->status);
        }
        $payment = \App\Models\Payment::query()->where('bank_statement_id', $bank->id)->sole();
        $this->assertDatabaseCount('payment_email_evidence', 0);
        $this->assertNull(data_get($payment->metadata, 'payment_email_evidence_id'));
        $creditBefore = $payment->credits()->get()->map->getAttributes()->all();
        $this->assertCount($withCredit ? 1 : 0, $creditBefore);
        if ($withCredit) {
            $this->assertSame(5.0, (float) $payment->credits()->sole()->amount);
            $this->assertSame(5.0, (float) $payment->credits()->sole()->remaining_amount);
        }
        $entry = $movement->financialEntries()->sole();
        $requests = \App\Models\FiscalDocumentRequest::query()
            ->where(fn ($query) => $query->whereIn('invoice_id', collect($invoices)->pluck('id'))->orWhere('financial_entry_id', $entry->id))->get();
        $this->assertCount($withCredit ? 3 : 2, $requests);
        foreach ($requests as $row) {
            $row->update(['status' => 'pending', 'customer_tax_number' => '123456789', 'customer_name' => 'Socio Pagamentos']);
        }
        $anchor = $requests->firstWhere('invoice_id', $invoice->id);
        $registration = $requests->firstWhere('financial_entry_id', $entry->id);
        $approval = app(\App\Services\Financeiro\FiscalGroupedReceiptApprovalService::class);
        $preview = $approval->preview($anchor);
        $this->assertTrue($preview['approval_eligible']);
        $this->assertSame($totalCents, $preview['total_received_cents']);
        $this->assertSame($totalCents, $preview['lines_total_cents']);
        if ($withCredit) {
            $creditLine = collect($preview['lines'])->firstWhere('kind', 'credit');
            $materialLine = collect($preview['lines'])->firstWhere('invoice_id', $material->id);
            $this->assertSame('Donativo', $creditLine['requested_article']);
            $this->assertSame(500, $creditLine['amount_cents']);
            $this->assertTrue($creditLine['classification_needs_confirmation']);
            $this->assertSame('Donativo', $materialLine['requested_article']);
            $this->assertSame(1000, $materialLine['amount_cents']);
            $this->assertTrue($materialLine['classification_needs_confirmation']);
            $this->assertFalse($preview['approval_current']);
        }
        $token = $preview['approval_token'];
        $this->assertSame($token, $approval->preview($registration)['approval_token']);
        $this->assertSame('Inscrição', collect($preview['lines'])->firstWhere('financial_entry_id', $entry->id)['requested_article']);

        $movement->update(['valor_total' => 25]);
        $this->assertFalse($approval->preview($anchor->fresh())['approval_eligible']);
        $movement->update(['valor_total' => 20]);

        $pdf = app(\App\Services\Financeiro\Wintouch\ReceiptTrial::class)->sample($total);
        $artifact = new \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact(
            'simulated-registration-'.$total, 'RC-REGISTRATION-'.$total, '2026-07-05', $totalCents, '123456789', $pdf
        );
        $this->mock(\App\Services\Financeiro\FiscalProvider\GroupedFiscalReceiptProvider::class, function ($mock) use ($payment, $artifact, $totalCents, $expectedArticles) {
            $mock->shouldReceive('issueGroupedReceiptIdempotently')->once()
                ->withArgs(function (array $payload, string $key) use ($payment, $totalCents, $expectedArticles): bool {
                    return $key === 'clubos-grouped-fiscal-'.$payment->id
                        && $payload['amount_cents'] === $totalCents
                        && collect($payload['lines'])->groupBy('article')
                            ->map(fn ($lines) => $lines->sum('amount_cents'))->all() == $expectedArticles;
                })->andReturn($artifact);
        });
        $bankBefore = $bank->fresh()->getAttributes();
        config(['fiscal.operation_mode' => 'provider_api', 'fiscal.auto_grouped_receipt_enabled' => true]);
        $continuation = app(\App\Services\Financeiro\FiscalGroupedReceiptContinuation::class);
        // Even with a provider available, no receipt can be issued before the explicit approval.
        $continuation->continuePayment($payment->id);
        $this->assertDatabaseCount('receipt_import_items', 0);
        $this->assertNull(data_get($payment->fresh()->metadata, 'grouped_fiscal_issue'));
        $this->actingAs($actor)->postJson(route('financeiro.fiscal-document-requests.mark-in-progress', $anchor), [
            'payment_receipt_preview' => true, 'approve_group' => true, 'token' => $token,
        ])->assertOk()->assertJsonPath('data.approval_current', true);
        $continuation->continuePayment($payment->id);
        $continuation->continuePayment($payment->id);
        $this->assertSame('completed', data_get($payment->fresh()->metadata, 'grouped_fiscal_issue.state'));
        $item = ReceiptImportItem::query()->sole();
        $this->assertSame($item->id, app(ReceiptImportService::class)->archiveApprovedGroupedReceipt($payment->id, $token, $artifact)->id);
        $this->assertSame($item->id, $invoice->fresh()->receipt_import_item_id);
        if ($material) {
            $this->assertSame($item->id, $material->fresh()->receipt_import_item_id);
        }
        $this->assertSame((float) $total, (float) $item->valor);
        $this->assertSame($withCredit ? 500 : 0, data_get($item->metadata, 'paid_group.credit_cents'));
        $this->assertSame($creditBefore, $payment->credits()->get()->map->getAttributes()->all());
        $this->assertSame($withCredit ? 1 : 0, count(data_get($payment->fresh()->metadata, 'grouped_fiscal_receipt.credit_ids')));
        $this->assertSame($artifact->number, $movement->fresh()->numero_recibo);
        $document = $movement->documents()->sole();
        $this->assertSame('grouped_receipt', $document->source_type);
        $this->assertSame($item->id, $document->source_id);
        $this->assertNull($document->amount);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', $withCredit ? 3 : 2);
        $this->assertDatabaseCount('account_credits', $withCredit ? 1 : 0);
        $this->assertSame($bankBefore, $bank->fresh()->getAttributes());
        $deliveryRequest = $requests->whereNotNull('invoice_id')->sortBy('id')->first();
        foreach ($requests as $row) {
            $this->assertSame('issued', $row->fresh()->status);
            $this->assertSame($artifact->externalId, $row->fresh()->external_document_id);
            $this->assertSame($deliver && $row->id === $deliveryRequest->id,
                data_get($row->fresh()->metadata, 'grouped_receipt.delivery_requested'));
        }
        // A proof received later only documents the existing payment, even
        // when there is an overpayment credit and a fiscal original already exists.
        config(['payment_evidence.statement_account' => $bank->conta]);
        $proof = ['date' => $bank->data_movimento->toDateString(),
            'reference' => $bank->referencia, 'amount_cents' => $totalCents];
        $evidence = \App\Models\PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'late-bank-proof',
            'received_at' => now(), 'proof' => $proof,
            'proof_fingerprint' => hash('sha256', json_encode($proof)),
            'status' => 'waiting_statement',
        ]);
        $matcher = app(\App\Services\Financeiro\Gmail\PaymentEvidenceBankMatcher::class);
        $financialSnapshot = fn () => collect([
            'payments', 'payment_allocations', 'account_credits', 'bank_transaction_allocations',
            'bank_statements', 'fiscal_document_requests', 'receipt_import_items', 'mapa_conciliacao',
        ])->mapWithKeys(fn ($table) => [$table => \Illuminate\Support\Facades\DB::table($table)->orderBy('id')->get()->toArray()])->all();
        if ($withCredit) {
            // A credit of the wrong titular must not close the evidence.
            $credit = $payment->credits()->sole();
            $credit->update(['user_id' => $actor->id]);
            $matcher->recheck();
            $this->assertNull($evidence->fresh()->settled_payment_id);
            $credit->update(['user_id' => $invoice->user_id]);
        }
        $beforeEvidence = $financialSnapshot();
        $matcher->recheck();
        $matcher->recheck();
        $this->assertSame('reconciled', $evidence->fresh()->status);
        $this->assertSame('existing_payment_linked', $evidence->fresh()->reason);
        $this->assertSame($payment->id, $evidence->fresh()->settled_payment_id);
        $this->assertEquals($beforeEvidence, $financialSnapshot());
        $this->assertGroupedBankReversalBlocked($bank, $payment);
        $delivery = app(\App\Services\Financeiro\FiscalReceiptDeliveryService::class);
        $transport = \Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport();
        $this->assertCount(0, $transport->messages());
        config(['fiscal.auto_receipt_delivery_enabled' => false]);
        $this->assertSame(0, $delivery->dispatch());
        config(['fiscal.auto_receipt_delivery_enabled' => true]);
        $this->assertSame($deliver ? 1 : 0, $delivery->dispatch());
        $this->assertSame(0, $delivery->dispatch());
        if ($deliver) {
            $campaign = \App\Models\CommunicationCampaign::query()->where('source_type', 'fiscal_receipt')->sole();
            $this->assertSame($deliveryRequest->id, $campaign->source_id);
            $this->assertSame('provider_policy', data_get($deliveryRequest->fresh()->metadata, 'grouped_receipt.delivery_authorization_source'));
            $registration->update(['external_document_id' => 'different-original']);
            $this->assertCount(0, $delivery->recipients($campaign, 'email'));
            $registration->update(['external_document_id' => $artifact->externalId]);
            $this->assertCount(1, $delivery->recipients($campaign, 'email'));
            $job = new \App\Jobs\ProcessCommunicationCampaignJob($campaign->id);
            $deliveries = app(\App\Services\Communication\CommunicationDeliveryService::class);
            $campaigns = app(\App\Services\Communication\CommunicationCampaignService::class);
            $job->handle($deliveries, $campaigns);
            $job->handle($deliveries, $campaigns);
            $this->assertCount(1, $transport->messages());
            $message = $transport->messages()->first()->getOriginalMessage();
            $this->assertSame('atleta@bscn.pt', $message->getTo()[0]->getAddress());
            $this->assertSame($pdf, $message->getAttachments()[0]->getBody());
            $this->assertDatabaseCount('communication_delivery_recipients', 1);
            $this->assertSame('enviada', $campaign->fresh()->status);
        } else {
            // Later activation does not retrospectively authorise archived originals.
            $this->assertSame($item->id, app(ReceiptImportService::class)->archiveApprovedGroupedReceipt($payment->id, $token, $artifact)->id);
            $this->assertSame(0, $delivery->dispatch());
            $this->assertCount(0, $transport->messages());
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_grouped_paid_original_links_annual_registration_and_invoice_once_without_delivery(): void
    {
        $this->assertGroupedRegistrationOriginalFlow(false);
    }

    public function test_authorised_grouped_registration_original_delivers_exactly_one_pdf(): void
    {
        $this->assertGroupedRegistrationOriginalFlow(true);
    }

    private function assertGroupedRegistrationOriginalFlow(bool $authorizeDelivery): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['fiscal.operation_mode' => 'provider_api', 'fiscal.auto_receipt_delivery_enabled' => false,
            'mail.mailers.smtp' => ['transport' => 'array']]);
        \Illuminate\Support\Facades\Mail::purge('smtp');
        \Illuminate\Support\Facades\Bus::fake();
        $actor = User::factory()->admin()->create();
        [$invoice] = $this->createInvoicesForUser([30], '123456789');
        $invoice->user->forceFill(['email' => 'atleta@bscn.pt', 'email_utilizador' => null])->save();
        $movement = \App\Models\Movement::query()->create([
            'user_id' => $invoice->user_id, 'classificacao' => 'receita', 'tipo' => 'inscricao',
            'origem_tipo' => 'season_registration', 'origem_id' => $invoice->id,
            'data_emissao' => '2026-05-01', 'data_vencimento' => '2026-05-10',
            'centro_custo_id' => $invoice->centro_custo_id, 'estado_pagamento' => 'pendente', 'valor_total' => 20,
            'observacoes' => 'Inscrição anual',
        ]);
        $bank = $this->createBankStatement(50, 'Mensalidade e inscrição');
        $payment = app(\App\Services\Financeiro\FinancialSettlementService::class)->settleMixedAllocations($bank, [
            ['invoice_id' => $invoice->id, 'amount' => 30],
            ['movement_id' => $movement->id, 'amount' => 20],
        ], ['user_id' => $invoice->user_id, 'created_by' => $actor->id]);
        $entry = $movement->financialEntries()->sole();
        $requests = \App\Models\FiscalDocumentRequest::query()
            ->where(fn ($query) => $query->where('invoice_id', $invoice->id)->orWhere('financial_entry_id', $entry->id))->get();
        $this->assertCount(2, $requests);
        foreach ($requests as $row) {
            $row->update(['status' => 'pending', 'customer_tax_number' => '123456789', 'customer_name' => 'Socio Pagamentos']);
        }
        // A reservation may exist before the original reaches the archive.
        $entryRequest = $requests->firstWhere('financial_entry_id', $entry->id);
        $metadataBefore = $entryRequest->metadata;
        $entryRequest->update(['metadata' => array_merge((array) $metadataBefore, [
            'grouped_issue' => ['payment_id' => $payment->id, 'token' => str_repeat('a', 64)],
        ])]);
        $this->assertGroupedBankReversalBlocked($bank, $payment);
        try {
            app(\App\Services\Financeiro\FinancialSettlementService::class)->reopenMovement($movement, 'pendente');
            $this->fail('A reserved fiscal request must protect the registration.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('estado_pagamento', $exception->errors());
        }
        $this->assertSame('pago', $movement->fresh()->estado_pagamento);
        $this->assertSame(2, $payment->allocations()->confirmed()->count());
        $this->assertSame(str_repeat('a', 64), data_get($entryRequest->fresh()->metadata, 'grouped_issue.token'));
        $entryRequest->update(['metadata' => $metadataBefore]);

        $this->bindExtractor(['registration.pdf' => "Recibo N RC-875\nData 05/06/2026\nNIF 123456789\nValor 50,00 EUR"]);
        $pdf = app(\App\Services\Financeiro\Wintouch\ReceiptTrial::class)->sample(50);
        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'registration.pdf', 'contents' => $pdf],
        ], $actor);
        $item = $batch->items->sole();
        $this->actingAs($actor)->patchJson(route('financeiro.receipt-imports.items.update', $item), [
            'user_id' => $invoice->user_id, 'invoice_ids' => [$invoice->id], 'link_paid' => true,
        ])->assertOk()->assertJsonPath('item.paid_group.total_cents', 5000)
            ->assertJsonPath('item.paid_group.registration.movement_id', $movement->id)
            ->assertJsonPath('item.paid_group.delivery_eligible', true);
        $payload = ['item_ids' => [$item->id], 'link_ids' => [$item->id], 'reviews' => [$item->id => $item->fresh()->reviewHash()]];
        $commit = route('financeiro.receipt-imports.commit', $batch);
        $counts = fn () => collect(['payments', 'payment_allocations', 'account_credits', 'bank_transaction_allocations', 'fiscal_document_requests', 'financial_entries', 'mapa_conciliacao'])
            ->mapWithKeys(fn ($table) => [$table => \Illuminate\Support\Facades\DB::table($table)->count()])->all();
        $before = $counts();
        $bankBefore = $bank->fresh()->getAttributes();
        $entryBefore = $entry->fresh()->getAttributes();
        if ($authorizeDelivery) {
            $payload['send_group_ids'] = [$item->id];
        }
        $movement->update(['valor_total' => 25]);
        $this->postJson($commit, $payload)->assertUnprocessable();
        $movement->update(['valor_total' => 20]);
        $this->assertNull($invoice->fresh()->numero_recibo);
        $this->assertNull($movement->fresh()->numero_recibo);
        $this->postJson($commit, $payload)->assertOk();
        $this->postJson($commit, $payload)->assertOk();
        $this->assertSame($item->id, $invoice->fresh()->receipt_import_item_id);
        $this->assertSame($item->fresh()->numero_recibo, $movement->fresh()->numero_recibo);
        $document = $movement->documents()->sole();
        $this->assertSame('grouped_receipt', $document->source_type);
        $this->assertSame($item->id, $document->source_id);
        $this->assertNull($document->stored_path);
        $this->assertNull($document->amount);
        $this->assertSame($item->id, data_get($payment->fresh()->metadata, 'grouped_fiscal_receipt.receipt_item_id'));
        foreach ($requests as $request) {
            $this->assertSame('issued', $request->fresh()->status);
            $this->assertSame($item->id, data_get($request->fresh()->metadata, 'receipt_archive.receipt_item_id'));
            $this->assertSame($authorizeDelivery && $request->invoice_id === $invoice->id,
                data_get($request->fresh()->metadata, 'grouped_receipt.delivery_requested'));
        }
        $this->assertSame($before, $counts());
        $this->assertSame($bankBefore, $bank->fresh()->getAttributes());
        $this->assertSame($entryBefore, $entry->fresh()->getAttributes());
        $this->patchJson(route('financeiro.movimentos.documents.reject', [$movement, $document]), [])->assertUnprocessable();
        $this->postJson(route('financeiro.movimentos.reabrir', $movement), ['estado_pagamento' => 'pendente'])->assertUnprocessable();
        $this->postJson(route('financeiro.fiscal-document-requests.mark-cancelled', $requests->last()), ['reason' => 'Cancelamento isolado'])->assertUnprocessable();
        $delivery = app(\App\Services\Financeiro\FiscalReceiptDeliveryService::class);
        $transport = \Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport();
        $this->assertSame(0, $delivery->dispatch());
        config(['fiscal.auto_receipt_delivery_enabled' => true]);
        $this->assertSame($authorizeDelivery ? 1 : 0, $delivery->dispatch());
        $this->assertSame(0, $delivery->dispatch());
        if ($authorizeDelivery) {
            $campaign = \App\Models\CommunicationCampaign::query()->where('source_type', 'fiscal_receipt')->sole();
            $this->assertSame($requests->firstWhere('invoice_id', $invoice->id)->id, $campaign->source_id);
            $hash = $document->sha256_hash;
            $document->update(['sha256_hash' => str_repeat('b', 64)]);
            $this->assertCount(0, $delivery->recipients($campaign, 'email'));
            $document->update(['sha256_hash' => $hash]);
            $this->assertCount(1, $delivery->recipients($campaign, 'email'));
            $job = new \App\Jobs\ProcessCommunicationCampaignJob($campaign->id);
            $deliveries = app(\App\Services\Communication\CommunicationDeliveryService::class);
            $campaigns = app(\App\Services\Communication\CommunicationCampaignService::class);
            $job->handle($deliveries, $campaigns);
            $job->handle($deliveries, $campaigns);
            $this->assertCount(1, $transport->messages());
            $message = $transport->messages()->first()->getOriginalMessage();
            $this->assertSame('atleta@bscn.pt', $message->getTo()[0]->getAddress());
            $this->assertSame($pdf, $message->getAttachments()[0]->getBody());
            $this->assertDatabaseCount('communication_delivery_recipients', 1);
            $this->assertSame('enviada', $campaign->fresh()->status);
        } else {
            $this->postJson($commit, $payload + ['send_group_ids' => [$item->id]])->assertOk();
            $this->assertSame(0, $delivery->dispatch());
            $this->assertCount(0, $transport->messages());
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_grouped_paid_original_links_every_obligation_and_credit_without_new_settlement(): void
    {
        $this->assertGroupedOriginalFlow(false);
    }

    public function test_authorised_grouped_original_queues_and_delivers_one_pdf(): void
    {
        $this->assertGroupedOriginalFlow(true);
    }

    private function assertGroupedOriginalFlow(bool $authorizeDelivery): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Bus::fake();
        config(['fiscal.operation_mode' => 'provider_api', 'fiscal.auto_receipt_delivery_enabled' => false,
            'mail.mailers.smtp' => ['transport' => 'array']]);
        \Illuminate\Support\Facades\Mail::purge('smtp');
        $pdf = app(\App\Services\Financeiro\Wintouch\ReceiptTrial::class)->sample(55);
        $actor = User::factory()->admin()->create();
        [$a, $b] = $this->createInvoicesForUser([30, 20], '123456789');
        $a->user->forceFill(['email' => 'atleta@bscn.pt', 'email_utilizador' => null])->save();
        $bank = $this->createBankStatement(55, 'Pagamento agrupado');
        $payment = app(\App\Services\Financeiro\FinancialSettlementService::class)->settleInvoices([
            ['invoice_id' => $a->id, 'amount' => 30],
            ['invoice_id' => $b->id, 'amount' => 20],
        ], ['bank_statement_id' => $bank->id, 'created_by' => $actor->id, 'create_credit' => true]);
        $credit = $payment->credits()->sole();
        $this->assertSame(5.0, (float) $credit->amount);
        $requests = \App\Models\FiscalDocumentRequest::query()->whereIn('invoice_id', [$a->id, $b->id])->get();
        $this->assertCount(2, $requests);
        foreach ($requests as $row) {
            $row->update(['status' => 'pending', 'customer_tax_number' => '123456789', 'customer_name' => 'Socio Pagamentos']);
        }
        $this->bindExtractor(['group.pdf' => "Recibo N RC-725\nData 05/06/2026\nNIF 123456789\nValor 55,00 EUR"]);
        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'group.pdf', 'contents' => $pdf],
        ], $actor);
        $item = $batch->items->sole();
        $edit = route('financeiro.receipt-imports.items.update', $item);
        $commit = route('financeiro.receipt-imports.commit', $batch);
        $this->actingAs($actor)->patchJson($edit, [
            'user_id' => $a->user_id, 'invoice_ids' => [$a->id], 'link_paid' => true, 'notes' => 'Original agrupado conferido',
        ])->assertOk()->assertJsonPath('item.paid_group.total_cents', 5500)
            ->assertJsonPath('item.paid_group.credit_cents', 500)->assertJsonCount(2, 'item.invoice_ids');

        $this->assertNull($a->fresh()->numero_recibo);
        $counts = fn () => collect(['payments', 'payment_allocations', 'account_credits', 'bank_transaction_allocations', 'fiscal_document_requests', 'financial_entries', 'mapa_conciliacao'])
            ->mapWithKeys(fn ($table) => [$table => \Illuminate\Support\Facades\DB::table($table)->count()])->all();
        $before = $counts();
        $bankBefore = $bank->fresh()->getAttributes();
        $creditBefore = $credit->fresh()->getAttributes();
        $paymentBefore = \Illuminate\Support\Arr::except($payment->fresh()->getAttributes(), ['metadata', 'updated_at']);

        $payload = ['item_ids' => [$item->id], 'link_ids' => [$item->id]];
        $this->postJson($commit, $payload)->assertUnprocessable();
        $payload['reviews'] = [$item->id => $item->fresh()->reviewHash()];
        $this->postJson($commit, $payload + ['send_group_ids' => [$a->id]])->assertUnprocessable();
        if ($authorizeDelivery) {
            $payload['send_group_ids'] = [$item->id];
        }
        $changed = $requests->last();
        $changed->update(['customer_tax_number' => '987654321']);
        $this->postJson($commit, $payload)->assertUnprocessable();
        $this->assertNull($a->fresh()->numero_recibo);
        $this->assertNull($b->fresh()->numero_recibo);
        $changed->update(['customer_tax_number' => '123456789']);

        $this->postJson($commit, $payload)->assertOk();
        $this->postJson($commit, $payload)->assertOk();
        foreach ([$a, $b] as $invoice) {
            $this->assertSame('RC-725', $invoice->fresh()->numero_recibo);
            $this->assertSame($item->id, $invoice->fresh()->receipt_import_item_id);
            $this->assertSame($item->storage_path, $invoice->fresh()->recibo_pdf_path);
        }
        foreach ($requests as $request) {
            $this->assertSame('issued', $request->fresh()->status);
            $this->assertSame($item->id, data_get($request->fresh()->metadata, 'grouped_receipt.receipt_item_id'));
            $this->assertSame(5500, data_get($request->fresh()->metadata, 'grouped_receipt.total_cents'));
        }
        $this->assertSame([$credit->id], data_get($payment->fresh()->metadata, 'grouped_fiscal_receipt.credit_ids'));
        $this->assertSame($before, $counts());
        $this->assertSame($bankBefore, $bank->fresh()->getAttributes());
        $this->assertSame($creditBefore, $credit->fresh()->getAttributes());
        $this->assertSame($paymentBefore, \Illuminate\Support\Arr::except($payment->fresh()->getAttributes(), ['metadata', 'updated_at']));
        $this->postJson(route('financeiro.fiscal-document-requests.mark-cancelled', $requests->first()), ['reason' => 'Cancelamento isolado'])->assertUnprocessable();
        $delivery = app(\App\Services\Financeiro\FiscalReceiptDeliveryService::class);
        $transport = \Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport();
        $this->assertSame(0, $delivery->dispatch());
        config(['fiscal.auto_receipt_delivery_enabled' => true]);
        $this->assertSame($authorizeDelivery ? 1 : 0, $delivery->dispatch());
        $this->assertSame(0, $delivery->dispatch());
        if ($authorizeDelivery) {
            $campaign = \App\Models\CommunicationCampaign::query()->where('source_type', 'fiscal_receipt')->sole();
            $this->assertSame($requests->sortBy('id')->first()->id, $campaign->source_id);
            $other = $requests->first(fn ($row) => $row->id !== $campaign->source_id);
            $other->update(['customer_tax_number' => '987654321']);
            $this->assertCount(0, $delivery->recipients($campaign, 'email'));
            $other->update(['customer_tax_number' => '123456789']);
            $this->assertCount(1, $delivery->recipients($campaign, 'email'));
            $job = new \App\Jobs\ProcessCommunicationCampaignJob($campaign->id);
            $deliveries = app(\App\Services\Communication\CommunicationDeliveryService::class);
            $campaigns = app(\App\Services\Communication\CommunicationCampaignService::class);
            $job->handle($deliveries, $campaigns);
            $job->handle($deliveries, $campaigns);
            $this->assertCount(1, $transport->messages());
            $message = $transport->messages()->first()->getOriginalMessage();
            $this->assertSame('atleta@bscn.pt', $message->getTo()[0]->getAddress());
            $this->assertSame($pdf, $message->getAttachments()[0]->getBody());
            $this->assertDatabaseCount('communication_delivery_recipients', 1);
            $this->assertSame('enviada', $campaign->fresh()->status);
        } else {
            // An already archived historical original cannot be retroactively authorised by repeating commit.
            $this->postJson($commit, $payload + ['send_group_ids' => [$item->id]])->assertOk();
            $this->assertSame(0, $delivery->dispatch());
            $this->assertCount(0, $transport->messages());
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_paid_lookup_requires_financial_edit_even_for_import_operators(): void
    {
        $user = User::factory()->create();
        $access = Mockery::mock(UserTypeAccessControlService::class);
        $access->shouldReceive('canAccessModule')->andReturn(true);
        $access->shouldReceive('canAccessPermission')->andReturnUsing(
            fn ($actor, $key) => $key === 'financeiro.importacao_recibos'
        );
        $access->shouldReceive('canBypassOwnMemberProfileView')->andReturn(false);
        $access->shouldReceive('getCurrentUserAccess')->andReturn(['visibleMenuModules' => ['financeiro'], 'permissions' => []]);
        $this->instance(UserTypeAccessControlService::class, $access);
        $this->actingAs($user)->getJson(route('financeiro.receipt-imports.index', ['paid_user_id' => $user->id]))
            ->assertForbidden();
    }

    public function test_already_settled_family_original_closes_both_requests_without_new_money_or_delivery(): void
    {
        $this->assertSettledFamilyOriginalFlow(false);
    }

    public function test_authorised_family_original_delivers_only_to_the_verified_responsible(): void
    {
        $this->assertSettledFamilyOriginalFlow(true);
    }

    private function assertSettledFamilyOriginalFlow(bool $deliver): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['fiscal.operation_mode' => 'provider_api', 'fiscal.auto_receipt_delivery_enabled' => false,
            'mail.mailers.smtp' => ['transport' => 'array']]);
        \Illuminate\Support\Facades\Mail::purge('smtp');
        \Illuminate\Support\Facades\Bus::fake();
        $actor = User::factory()->admin()->create();
        [$a, $b] = $this->createInvoicesForUser([30, 20], '123456789');
        $a->user->forceFill(['email' => 'atleta-a@bscn.pt', 'email_utilizador' => null])->save();
        $sibling = User::factory()->create(['email' => 'atleta-b@bscn.pt', 'email_utilizador' => null]);
        $b->update(['user_id' => $sibling->id, 'tipo' => 'material']);
        $responsible = User::factory()->create([
            'nome_completo' => 'Responsavel Fiscal', 'nif' => '987654321',
            'email' => 'responsavel@example.com', 'email_utilizador' => null,
        ]);
        $family = \App\Models\Familia::create([
            'nome' => 'Agregado Fiscal', 'ativo' => true, 'responsavel_user_id' => $responsible->id,
        ]);
        $family->members()->attach([$a->user_id, $b->user_id, $responsible->id]);
        $bank = $this->createBankStatement(50, 'Mensalidade e material da família');
        $payment = app(\App\Services\Financeiro\FinancialSettlementService::class)->settleInvoices([
            ['invoice_id' => $a->id, 'amount' => 30],
            ['invoice_id' => $b->id, 'amount' => 20],
        ], ['bank_statement_id' => $bank->id, 'family_id' => $family->id, 'created_by' => $actor->id]);
        $requests = \App\Models\FiscalDocumentRequest::query()->whereIn('invoice_id', [$a->id, $b->id])->get();
        $this->assertCount(2, $requests);
        foreach ($requests as $row) {
            $row->update(['status' => 'pending', 'customer_tax_number' => '987654321', 'customer_name' => 'Responsavel Fiscal']);
        }
        $this->bindExtractor(['family-original.pdf' => "Recibo N RC-950\nData 05/06/2026\nNIF 987654321\nValor 50,00 EUR"]);
        $pdf = app(\App\Services\Financeiro\Wintouch\ReceiptTrial::class)->sample(50);
        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'family-original.pdf', 'contents' => $pdf],
        ], $actor);
        $item = $batch->items->sole();
        $edit = route('financeiro.receipt-imports.items.update', $item);
        $commit = route('financeiro.receipt-imports.commit', $batch);
        $data = ['user_id' => $a->user_id, 'invoice_ids' => [$a->id], 'link_paid' => true];
        $this->actingAs($actor)->patchJson($edit, $data)->assertOk()
            ->assertJsonPath('item.paid_group.total_cents', 5000)
            ->assertJsonPath('item.paid_group.family_scope.responsible_id', $responsible->id)
            ->assertJsonPath('item.paid_group.delivery_eligible', true)
            ->assertJsonCount(2, 'item.invoice_ids');
        $payload = ['item_ids' => [$item->id], 'link_ids' => [$item->id], 'reviews' => [$item->id => $item->fresh()->reviewHash()]];
        if ($deliver) {
            $payload['send_group_ids'] = [$item->id];
        }
        $beforeBank = $bank->fresh()->getAttributes();
        $beforeAllocations = $payment->allocations()->orderBy('id')->get()->map->getAttributes()->all();
        $family->members()->detach($sibling->id);
        $this->postJson($commit, $payload)->assertUnprocessable();
        $family->members()->attach($sibling->id);
        $requests->last()->update(['customer_tax_number' => '123456789']);
        $this->postJson($commit, $payload)->assertUnprocessable();
        $requests->last()->update(['customer_tax_number' => '987654321']);
        $this->assertNull($a->fresh()->numero_recibo);
        $this->assertNull($b->fresh()->numero_recibo);

        $this->postJson($commit, $payload)->assertOk();
        $this->postJson($commit, $payload)->assertOk();
        foreach ([$a, $b] as $invoice) {
            $this->assertSame($item->id, $invoice->fresh()->receipt_import_item_id);
            $this->assertSame('RC-950', $invoice->fresh()->numero_recibo);
            $this->assertNull($invoice->fresh()->recibo_pdf_path);
        }
        $canonical = $requests->sortBy('id')->first();
        foreach ($requests as $request) {
            $this->assertSame('issued', $request->fresh()->status);
            $this->assertSame($deliver && $request->id === $canonical->id, data_get($request->fresh()->metadata, 'grouped_receipt.delivery_requested'));
        }
        $this->assertSame($beforeBank, $bank->fresh()->getAttributes());
        $this->assertSame($beforeAllocations, $payment->allocations()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 2);
        $this->assertDatabaseCount('account_credits', 0);
        $this->assertDatabaseCount('receipt_import_items', 1);
        $this->assertSame($responsible->id, data_get($payment->fresh()->metadata, 'grouped_fiscal_receipt.family_scope.responsible_id'));
        $delivery = app(\App\Services\Financeiro\FiscalReceiptDeliveryService::class);
        $transport = \Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport();
        $this->assertSame(0, $delivery->dispatch());
        config(['fiscal.auto_receipt_delivery_enabled' => true]);
        // A valid athlete address is not a fallback for a family original.
        $this->assertSame(0, $delivery->dispatch());
        $this->assertSame(0, \App\Models\CommunicationCampaign::query()->where('source_type', 'fiscal_receipt')->count());
        if ($deliver) {
            $this->assertSame('needs_contact', data_get($canonical->fresh()->metadata, 'receipt_delivery.state'));
        }
        $responsible->forceFill(['email' => 'responsavel@bscn.pt', 'email_utilizador' => null])->save();
        $this->assertSame($deliver ? 1 : 0, $delivery->dispatch());
        $this->assertSame(0, $delivery->dispatch());
        if ($deliver) {
            $campaign = \App\Models\CommunicationCampaign::query()->where('source_type', 'fiscal_receipt')->sole();
            $this->assertSame($canonical->id, $campaign->source_id);
            $family->members()->detach($sibling->id);
            $this->assertCount(0, $delivery->recipients($campaign, 'email'));
            $family->members()->attach($sibling->id);
            $responsible->forceFill(['email' => 'changed@bscn.pt'])->save();
            $this->assertCount(0, $delivery->recipients($campaign, 'email'));
            $responsible->forceFill(['email' => 'responsavel@bscn.pt'])->save();
            $this->assertSame($responsible->id, $delivery->recipients($campaign, 'email')->sole()['user_id']);
            $job = new \App\Jobs\ProcessCommunicationCampaignJob($campaign->id);
            $deliveries = app(\App\Services\Communication\CommunicationDeliveryService::class);
            $campaigns = app(\App\Services\Communication\CommunicationCampaignService::class);
            $job->handle($deliveries, $campaigns);
            $job->handle($deliveries, $campaigns);
            $this->assertCount(1, $transport->messages());
            $message = $transport->messages()->first()->getOriginalMessage();
            $this->assertSame('responsavel@bscn.pt', $message->getTo()[0]->getAddress());
            $this->assertSame($pdf, $message->getAttachments()[0]->getBody());
            $this->assertDatabaseCount('communication_delivery_recipients', 1);
            $this->assertSame('enviada', $campaign->fresh()->status);
        } else {
            $this->postJson($commit, $payload + ['send_group_ids' => [$item->id]])->assertOk();
            $this->assertSame(0, $delivery->dispatch());
            $this->assertCount(0, $transport->messages());
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_family_receipts_recheck_members_and_preserve_both_instalments(): void
    {
        $actor = User::factory()->admin()->create();
        [$a, $b] = $this->createInvoicesForUser([30, 50], '123456789');
        $sibling = User::factory()->create();
        $b->update(['user_id' => $sibling->id, 'tipo' => 'equipamento']);
        $family = \App\Models\Familia::create(['nome' => 'Exemplo', 'ativo' => true]);
        $family->members()->attach([$a->user_id, $b->user_id]);
        $this->actingAs($actor)->getJson(route('financeiro.receipt-imports.index', ['include_options' => 1]))
            ->assertOk()->assertJsonCount(2, 'families.0.members');
        $this->bindExtractor([
            'part1.pdf' => "Recibo N RC-601\nData 05/05/2026\nValor 45,00 EUR",
            'part2.pdf' => "Recibo N RC-602\nData 06/05/2026\nValor 35,00 EUR",
        ]);
        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'part1.pdf', 'contents' => 'RECEIPT-A'],
            ['name' => 'part2.pdf', 'contents' => 'RECEIPT-B'],
        ], $actor);
        $one = $batch->items->firstWhere('file_name', 'part1.pdf');
        $two = $batch->items->firstWhere('file_name', 'part2.pdf');
        $bank = $this->createBankStatement(80, 'TRF DE FAMILIA EXEMPLO');
        $edit = fn ($item, $data) => $this->patchJson(route('financeiro.receipt-imports.items.update', $item), $data);
        $commit = fn ($item) => $this->postJson(route('financeiro.receipt-imports.commit', $batch), [
            'item_ids' => [$item->id], 'reviews' => [$item->id => $item->refresh()->reviewHash()],
        ]);
        $search = route('financeiro.bank-statements.unreconciled', ['minimum_available' => 45]);
        $this->getJson($search)->assertOk()->assertJsonPath('data.0.id', $bank->id);
        $data = ['user_id' => $a->user_id, 'bank_statement_id' => $bank->id, 'invoice_ids' => [$a->id, $b->id],
            'amounts' => [$a->id => '30.00', $b->id => '15.00']];
        $edit($one, $data)->assertUnprocessable();
        $data['family_id'] = $family->id;
        $edit($one, $data)->assertOk();
        $stale = $one->refresh()->reviewHash();
        $family->members()->detach($sibling->id);
        $commit($one)->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
        $family->members()->attach($sibling->id);
        $edit($one, array_replace($data, ['amounts' => [$a->id => 31, $b->id => 14]]))->assertOk();
        $commit($one)->assertUnprocessable();
        $edit($one, $data)->assertOk();
        $edit($one, ['notes' => 'Revisão posterior'])->assertOk();
        $this->postJson(route('financeiro.receipt-imports.commit', $batch), [
            'item_ids' => [$one->id], 'reviews' => [$one->id => $stale],
        ])->assertUnprocessable();
        $commit($one)->assertOk();
        $this->getJson($search)->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame('pago', $a->refresh()->estado_pagamento);
        $this->assertSame('parcial', $b->refresh()->estado_pagamento);
        $this->assertSame('35.00', $b->valor_em_aberto);
        $this->assertSame('35.00', $bank->refresh()->valor_por_conciliar);
        $edit($two, array_replace($data, ['invoice_ids' => [$b->id], 'amounts' => [$b->id => 35]]))->assertOk();
        $commit($two)->assertOk();
        $commit($two)->assertOk();
        $this->assertSame('pago', $b->refresh()->estado_pagamento);
        $this->assertNull($b->recibo_pdf_path);
        $this->assertSame('0.00', $bank->refresh()->valor_por_conciliar);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', ['family_id' => $family->id]);
        $this->assertDatabaseCount('bank_transaction_allocations', 3);
        foreach ([$one, $two] as $item) {
            $this->assertDatabaseHas('bank_transaction_allocations', [
                'user_id' => $b->user_id, 'invoice_id' => $b->id, 'receipt_import_item_id' => $item->id,
            ]);
        }
        $this->assertDatabaseCount('fiscal_document_requests', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_receipt_import_routes_require_the_receipt_import_permission(): void
    {
        $user = User::factory()->create();
        $access = Mockery::mock(UserTypeAccessControlService::class);
        $access->shouldReceive('canAccessModule')->andReturn(true);
        $access->shouldReceive('canAccessPermission')->andReturn(false);
        $access->shouldReceive('canBypassOwnMemberProfileView')->andReturn(false);
        $access->shouldReceive('getCurrentUserAccess')->andReturn([
            'visibleMenuModules' => ['financeiro'],
            'permissions' => [],
        ]);
        $this->instance(UserTypeAccessControlService::class, $access);

        $this->actingAs($user)
            ->getJson(route('financeiro.receipt-imports.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson(route('financeiro.receipt-imports.store'), [
                'use_pending_directory' => true,
                'pending_directory' => 'private/imports/receipts/pending',
            ])
            ->assertForbidden();
    }

    /**
     * @return array<int, Invoice>
     */
    private function createInvoicesForUser(array $amounts, string $nif): array
    {
        $user = User::factory()->create([
            'nome_completo' => 'Socio Pagamentos',
            'numero_socio' => '1234',
            'nif' => $nif,
            'email' => 'pagamentos@example.com',
        ]);

        $costCenter = CostCenter::query()->firstOrCreate(
            ['codigo' => 'CC-RECEIPTS'],
            [
                'nome' => 'Centro Recibos',
                'tipo' => 'departamento',
                'ativo' => true,
            ],
        );

        return collect($amounts)->values()->map(function (float $amount, int $index) use ($user, $costCenter) {
            $month = sprintf('2026-%02d', $index + 5);
            $invoice = Invoice::query()->create([
                'user_id' => $user->id,
                'data_fatura' => $month.'-01',
                'mes' => $month,
                'data_emissao' => $month.'-01',
                'data_vencimento' => $month.'-10',
                'valor_total' => $amount,
                'valor_pago' => 0,
                'valor_em_aberto' => $amount,
                'estado_pagamento' => 'pendente',
                'centro_custo_id' => $costCenter->id,
                'tipo' => 'mensalidade',
            ]);

            InvoiceItem::query()->create([
                'fatura_id' => $invoice->id,
                'descricao' => 'Mensalidade',
                'quantidade' => 1,
                'valor_unitario' => $amount,
                'imposto_percentual' => 0,
                'total_linha' => $amount,
                'centro_custo_id' => $costCenter->id,
            ]);

            return $invoice;
        })->all();
    }

    public function test_receipt_search_ranks_available_balance_then_date_and_paginates(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $near = $this->createBankStatement(60, 'Partial');
        $near->update(['valor_conciliado' => 30, 'valor_por_conciliar' => 30, 'conciliacao_status' => 'partial']);
        $far = $this->createBankStatement(30, 'Exact');
        $far->update(['data_movimento' => '2026-07-07']);
        $this->createBankStatement(45, 'Larger');
        $this->createBankStatement(31, 'Closed')->update(['conciliado' => true]);
        $this->createBankStatement(32, 'Closed status')->update(['conciliacao_status' => 'reconciled']);
        $stale = $this->createBankStatement(50, 'Inconsistent');
        $stale->update(['valor_conciliado' => 45, 'valor_por_conciliar' => 50]);
        $this->assertSame(5.0, $stale->availableForReceipt());
        $this->createBankStatement(-50, 'Debit');
        $params = ['minimum_available' => 30, 'receipt_date' => '2026-05-06', 'per_page' => 1];
        $url = fn (array $extra) => route('financeiro.bank-statements.unreconciled', $extra + $params);
        $this->getJson($url([]))->assertOk()->assertJsonPath('total', 3)->assertJsonPath('data.0.id', $near->id);
        $this->getJson($url(['page' => 2, 'exact_available' => 1]))->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.id', $far->id);
        $this->getJson(route('financeiro.bank-statements.period', ['date_from' => '2026-07-01', 'date_to' => '2026-07-07']))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $far->id)->assertJsonPath('0.conta', 'PT50-0001');
        $this->getJson(route('financeiro.bank-statements.period', ['date_from' => '2026-07-07', 'date_to' => '2026-07-01']))->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_portuguese_period_overrides_issue_month_and_invalid_dates_are_not_rolled_forward(): void
    {
        $actor = User::factory()->admin()->create();
        $this->bindExtractor([
            'sept.pdf' => "Recibo N.º RC-1001\nData 2026-10-04\nMensalidade setembro de 2026\n30,00 EUR",
            'multi.pdf' => "Recibo N RC-1002\nData 31/02/2026\nMarço 2026 e abril de 2026\n60,00 EUR",
        ]);
        $batch = app(ReceiptImportService::class)->createBatchFromPayloads([
            ['name' => 'sept.pdf', 'contents' => 'FIRST'],
            ['name' => 'multi.pdf', 'contents' => 'SECOND'],
        ], $actor);
        $first = $batch->items->firstWhere('file_name', 'sept.pdf');
        $this->assertSame('RC-1001', $first->numero_recibo);
        $this->assertSame('2026-10-04', $first->recibo_emitido_em->toDateString());
        $this->assertSame('2026-09-01', $first->extracted_period_start->toDateString());
        $second = $batch->items->firstWhere('file_name', 'multi.pdf');
        $this->assertNull($second->recibo_emitido_em);
        $this->assertNull($second->extracted_period_start);
        $this->assertSame('Vários períodos', $second->extracted_period_label);
    }

    private function createBankStatement(float $amount, string $description): BankStatement
    {
        return BankStatement::query()->create([
            'conta' => 'PT50-0001',
            'data_movimento' => '2026-05-05',
            'descricao' => $description,
            'valor' => $amount,
            'saldo' => 1000.00,
            'referencia' => 'TRX-IMPORT',
            'conciliado' => false,
            'valor_conciliado' => 0,
            'valor_por_conciliar' => $amount,
            'conciliacao_status' => 'unreconciled',
        ]);
    }

    /**
     * @param  array<string, string>  $map
     */
    private function bindExtractor(array $map): void
    {
        $this->app->instance(ReceiptPdfTextExtractor::class, new class($map) extends ReceiptPdfTextExtractor {
            public function __construct(private readonly array $map)
            {
            }

            public function extract(string $absolutePath): string
            {
                $baseName = pathinfo(basename($absolutePath), PATHINFO_FILENAME);

                foreach ($this->map as $fileName => $text) {
                    $expectedPrefix = pathinfo($fileName, PATHINFO_FILENAME).'-';
                    if (str_starts_with($baseName, $expectedPrefix)) {
                        return $text;
                    }
                }

                throw new \RuntimeException('Missing fake PDF text.');
            }
        });
    }
}