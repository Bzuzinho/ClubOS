<?php

declare(strict_types=1);

namespace Tests\Feature\Configuracoes;

use App\Models\User;
use App\Services\Financeiro\Wintouch\WintouchReadClient;
use App\Services\Financeiro\Wintouch\WintouchSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WintouchSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $this->url = route('configuracoes.wintouch.sync');
        DB::table('wintouch_settings')->insert([
            'id' => 1, 'enterprise_id' => Str::uuid(), 'enterprise_code' => '003',
            'encrypted_key' => Crypt::encryptString('test-key'), 'version' => 'v1',
            'updated_by' => $user->getKey(), 'updated_at' => now(),
        ]);
    }

    public function test_observation_is_read_only_scoped_and_flags_ambiguous_documents(): void
    {
        $url = route('financeiro.receipt-imports.index').'?observe=1&from=2026-09-01&to=2026-12-31';
        $this->getJson($url)->assertStatus(409);
        $user = auth()->user();
        $invoice = \App\Models\Invoice::create([
            'user_id' => $user->id, 'tipo' => 'mensalidade', 'mes' => '2026-09',
            'data_fatura' => '2026-09-01', 'data_emissao' => '2026-09-01',
            'data_vencimento' => '2026-09-08', 'valor_total' => 30, 'valor_em_aberto' => 30,
            'estado_pagamento' => 'pendente', 'numero_recibo' => '123', 'recibo_emitido_em' => '2026-09-01',
        ]);
        $row = fn ($number, $date) => ['ID' => (string) Str::uuid(), 'Date' => $date, 'DocumentNumber' => $number];
        Http::fake(fn ($request) => Http::response(str_contains($request->url(), '/product_documents') ? [
            $row('123', '2026-09-01'), $row('old', '2026-08-31'), $row('missing', '2026-02-31'),
            $row('100', '2026-12-31'), $row('100', '2026-12-31'),
        ] : []));
        foreach (WintouchReadClient::RESOURCES as $resource) {
            $this->postJson($this->url, compact('resource') + ['offset' => 0])->assertOk();
        }
        $report = $this->getJson($url)->assertOk()->assertJsonCount(4, 'documents')->assertDontSee('test-key');
        $rows = collect($report->json('documents'));
        self::assertSame(2, $rows->where('status', 'ambiguous')->count());
        self::assertSame('2026-09', $rows->firstWhere('status', 'candidate')['candidates'][0]['month']);
        self::assertSame('missing', $rows->firstWhere('status', 'undated')['number']);
        self::assertSame('pendente', $invoice->refresh()->estado_pagamento);
        $this->assertDatabaseCount('payments', 0);
        Http::assertSentCount(6);
        DB::table('wintouch_settings')->update(['enterprise_id' => Str::uuid()]);
        $this->getJson($url)->assertStatus(409);
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
    }

    public function test_recovery_keeps_bank_remainder_separate_from_fees_and_issued_documents(): void
    {
        $statement = \App\Models\BankStatement::create([
            'conta' => 'TEST', 'data_movimento' => '2026-09-10', 'descricao' => 'TRF',
            'valor' => 90, 'saldo' => 90, 'conciliado' => false, 'valor_conciliado' => 30,
            'valor_por_conciliar' => 60, 'conciliacao_status' => 'partial',
        ]);
        $fee = \App\Models\Invoice::create([
            'user_id' => auth()->id(), 'tipo' => 'mensalidade', 'mes' => '2026-07',
            'data_fatura' => '2026-07-01', 'data_emissao' => '2026-07-01', 'oculta' => false,
            'data_vencimento' => '2026-07-08', 'valor_total' => 30, 'valor_pago' => 30,
            'valor_em_aberto' => 0, 'estado_pagamento' => 'pago', 'data_pagamento' => '2026-09-10',
        ]);
        $url = route('financeiro.receipt-imports.index').'?recovery=1&from=2026-09-01&to=2026-09-30';
        $fee->fiscalDocumentRequests()->update(['status' => 'error_data']);
        $this->getJson($url)->assertJsonPath('items.1.kind', 'review');
        $fee->fiscalDocumentRequests()->update(['status' => 'pending']);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.cents', 6000)->assertJsonPath('items.1.cents', 3000)
            ->assertJsonPath('items.1.kind', 'queued');
        self::assertFalse($statement->refresh()->conciliado);
        $fee->update(['numero_recibo' => 'RC-1']);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'items');
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_lines_can_signal_a_prior_month_without_creating_a_debt(): void
    {
        $entity = (string) Str::uuid();
        \App\Models\DadosPessoais::updateOrCreate(['user_id' => auth()->id()], ['nome_completo' => 'Titular', 'nif' => '123456789']);
        Http::fake(fn ($request) => Http::response(match (true) {
            str_contains($request->url(), '/entities') => [['ID' => $entity, 'IsClient' => true, 'VATNumber' => 'PT123456789']],
            str_contains($request->url(), '/product_documents') => [[
                'ID' => (string) Str::uuid(), 'EntityID' => $entity, 'DocumentNumber' => '12', 'Date' => '2026-09-10',
                'ProductDocumentDetails' => [['Name' => 'Mensalidade julho de 2026'], ['Name' => 'Mensalidade 2026-09'], ['Name' => 'Material 06/2026']],
                'Payments' => [['Amount' => '30.40'], ['Amount' => 30, 'Description' => 'secret']],
            ]],
            default => [],
        }));
        foreach (WintouchReadClient::RESOURCES as $resource) {
            $this->postJson($this->url, compact('resource') + ['offset' => 0])->assertOk();
        }
        $this->getJson(route('financeiro.receipt-imports.index').'?observe=1')->assertOk()
            ->assertJsonPath('documents.0.references', ['2026-07' => 'missing'])
            ->assertJsonPath('documents.0.paymentCents', 6040)->assertDontSee('123456789')->assertDontSee('secret');
        self::assertSame(0, \App\Models\Invoice::count());
        $family = \App\Models\Familia::create(['nome' => 'Exemplo', 'ativo' => true]);
        $athlete = User::factory()->create();
        $family->members()->attach([auth()->id(), $athlete->id]);
        \App\Models\Invoice::create([
            'user_id' => $athlete->id, 'tipo' => 'mensalidade', 'mes' => '2026-07',
            'data_fatura' => '2026-07-01', 'data_emissao' => '2026-07-01',
            'data_vencimento' => '2026-07-08', 'valor_total' => 30, 'valor_em_aberto' => 30,
            'estado_pagamento' => 'pendente',
        ]);
        $this->getJson(route('financeiro.receipt-imports.index').'?observe=1')->assertOk()
            ->assertJsonPath('documents.0.references', ['2026-07' => 'family']);
        self::assertSame(1, \App\Models\Invoice::count());
    }

    public function test_existing_payment_is_linked_without_paying_twice(): void
    {
        $this->checkReceipt(true);
    }

    public function test_receipt_cross_check_reuses_the_bank_engine_and_only_confirms_unique_matches(): void
    {
        $this->checkReceipt(false);
    }

    public function test_september_receipt_covers_fee_and_signup_once(): void
    {
        $this->checkReceipt(true, true);
    }

    public function test_historical_fee_is_recovered_only_once_with_an_exact_payment(): void
    {
        $this->checkReceipt(false, false, true);
    }

    public function test_excel_groups_payments_and_excludes_already_documented_history(): void
    {
        $this->checkReceipt(false, false, false, true);
    }

    private function checkReceipt(bool $paid, bool $signup = false, bool $historical = false, bool $archive = false): void
    {
        $entity = (string) Str::uuid();
        $type = (string) Str::uuid();
        $doc = ['ID' => (string) Str::uuid(), 'EntityID' => $entity, 'DocumentTypeID' => $type,
            'DocumentSerieID' => (string) Str::uuid(), 'DocumentNumber' => '1681', 'Date' => '2026-09-11'];
        \App\Models\DadosPessoais::updateOrCreate(['user_id' => auth()->id()], ['nome_completo' => 'Exemplo Teste', 'nif' => '123456789']);
        Http::fake(fn ($request) => Http::response(match (true) {
            str_contains($request->url(), '/entities') => [['ID' => $entity, 'IsClient' => true, 'Name' => 'Exemplo Teste', 'VATNumber' => '123456789']],
            str_contains($request->url(), '/document_types') => [['ID' => $type, 'Code' => 'FATREC']],
            str_contains($request->url(), '/product_documents/') && ($request['embed'] ?? '') === 'Product_Document_Details.Product,Payments' => $doc + [
                'Payments' => [['Amount' => $signup ? 110 : 90]], 'ProductDocumentDetails' => $signup
                    ? [['Product' => ['Name' => 'Mensalidade'], 'Notes' => 'setembro 2026'], ['Name' => 'Inscrição']]
                    : [['Name' => $historical ? 'Mensalidade julho 2026' : 'Mensalidade setembro 2026']],
            ],
            str_contains($request->url(), '/product_documents') => [$doc],
            default => [],
        }));
        foreach (WintouchReadClient::RESOURCES as $resource) {
            $this->postJson($this->url, compact('resource') + ['offset' => 0])->assertOk();
        }
        $bank = \App\Models\BankStatement::create(['conta' => 'TEST', 'data_movimento' => '2026-09-14',
            'descricao' => 'TRF DE EXEMPLO TESTE', 'valor' => 90, 'saldo' => 90, 'conciliado' => false,
            'valor_conciliado' => 0, 'valor_por_conciliar' => 90, 'conciliacao_status' => 'unreconciled']);
        $period = ['from' => '2026-09-01', 'to' => '2026-12-14'];
        $url = route('financeiro.receipt-imports.index', $period + ['observe' => 1, 'cross' => 1]);
        $run = $this->getJson($url)->assertOk()->assertJsonPath('refresh.0', $doc['ID'])->json('run');
        $this->postJson($this->url, ['detail' => $doc['ID'], 'run' => $run])->assertOk();
        if ($archive) {
            $endpoint = route('financeiro.bank.season-history');
            $line = ['row' => 3, 'name' => 'Exemplo Teste', 'payer' => null, 'due' => 4500, 'paid' => 4500, 'receipt' => '1681'];
            $input = ['run' => $run, 'carry' => [], 'lines' => [
                $line + ['month' => '2026-06'], $line + ['month' => '2026-07'],
                array_replace($line, ['row' => 4, 'month' => '2026-07', 'receipt' => '1682']),
            ], 'payments' => [
                ['row' => 12, 'date' => '2026-06-04', 'amount' => 4500, 'refs' => '1681'],
                ['row' => 13, 'date' => '2026-07-04', 'amount' => 9000, 'refs' => '1681+1682'],
            ]];
            $input['carry'] = [
                ['row' => 6, 'name' => 'Atleta Exemplo', 'amount' => -7500, 'description' => 'Mensalidades dos Meses: 05, 06, 07 em falta'],
                ['row' => 9, 'name' => 'Outro Exemplo', 'amount' => 12000, 'description' => 'Adiantamento'],
            ];
            $input['lines'][] = ['row' => 8, 'name' => 'Atleta Exemplo', 'payer' => 'Familiar Exemplo', 'month' => '2026-04',
                'receipt' => '100', 'due' => 2500, 'paid' => 2500];
            $this->postJson($endpoint, $input)->assertOk();
            $this->postJson($endpoint, $input)->assertOk();
            $this->assertDatabaseCount('wintouch_season_history', 1);
            $input['payments'][0]['amount']++;
            $this->postJson($endpoint, $input)->assertStatus(409);
            $this->getJson($url)->assertOk()->assertJsonPath('rows.0.reason', 'Histórico conferido no Excel')
                ->assertJsonPath('rows.0.historic.group.bank', 13500)->assertJsonPath('rows.0.plan', null)
                ->assertJsonPath('rows.0.matches', []);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('invoices', 0);
            $person = User::factory()->create(['name' => 'Atleta Exemplo']);
            \App\Models\DadosPessoais::updateOrCreate(['user_id' => $person->id], ['nome_completo' => 'Atleta Exemplo']);
            $fee = \App\Models\Invoice::create([
                'user_id' => $person->id, 'tipo' => 'mensalidade', 'mes' => '2026-09', 'oculta' => false,
                'data_fatura' => '2026-09-01', 'data_emissao' => '2026-09-01', 'data_vencimento' => '2026-09-14',
                'valor_total' => 25, 'valor_em_aberto' => 25, 'valor_pago' => 0, 'estado_pagamento' => 'pendente',
            ]);
            $preview = $this->getJson($url)->assertOk()->assertJsonPath('history.carry.0.plan.months.0', '2026-05')
                ->assertJsonPath('history.carry.1.plan', null);
            $payload = ['run' => $run, 'token' => $preview->json('history.token')];
            $route = route('financeiro.bank.season-history.apply');
            $bank->update(['descricao' => 'TRF DE FAMILIAR EXEMPLO']);
            $this->postJson($route, $payload)->assertStatus(409);
            $bank->update(['descricao' => 'TRF DE EXEMPLO TESTE']);
            $this->postJson($route, $payload)->assertOk()->assertJsonPath('created', 3);
            $this->postJson($route, $payload)->assertStatus(409);
            $this->assertDatabaseCount('invoices', 4);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('fiscal_document_requests', 0);
            $this->getJson($url)->assertOk()->assertJsonPath('history.carry.0.open', 7500)->assertJsonPath('history.token', null);
            $this->actingAs(User::factory()->create())->postJson($endpoint, $input)->assertForbidden();
            $this->postJson($route, $payload)->assertForbidden();
            return;
        }
        $this->getJson($url)->assertJsonPath('rows.0.reason', 'Sem mensalidade no agregado · '.($historical ? '2026-07' : '2026-09'));
        $this->assertDatabaseCount('invoices', 0);
        $fee = \App\Models\Invoice::create([
            'user_id' => auth()->id(), 'tipo' => 'mensalidade', 'mes' => '2026-09', 'oculta' => false,
            'data_fatura' => '2026-09-01', 'data_emissao' => '2026-09-01',
            'data_vencimento' => '2026-09-14', 'valor_total' => 90, 'valor_em_aberto' => 90, 'valor_pago' => 0,
            'estado_pagamento' => 'pendente',
        ]);
        $review = $this->getJson($url)->assertOk()->assertJsonPath('rows.0.plan.bank', $signup ? null : $bank->id);
        $this->assertDatabaseCount('payments', 0);
        $data = $period + ['run' => $run, 'fingerprint' => $review->json('fingerprint')];
        $apply = route('financeiro.bank-reconciliation-suggestions.confirm-receipts');
        if ($historical) {
            $review->assertJsonPath('rows.0.plan.restore.month', '2026-07');
            $fee->update(['valor_total' => 80]);
            $this->postJson($apply, $data)->assertStatus(409);
            $this->assertDatabaseCount('invoices', 1);
            $fee->update(['valor_total' => 90]);
        }
        if ($paid) {
            app(\App\Services\Financeiro\BankReconciliationSuggestionService::class)
                ->receiptCandidate($bank, collect([$fee]), auth()->user(), '1681');
            if ($signup) {
                $bank->refresh()->update(['valor' => 110, 'valor_conciliado' => 110]);
                $payment = $bank->payments()->sole();
                $payment->update(['amount' => 110, 'allocated_amount' => 110]);
                $entry = \App\Models\FinancialEntry::create(['user_id' => auth()->id(), 'data' => '2026-09-11',
                    'tipo' => 'receita', 'categoria' => 'Inscrição', 'descricao' => 'Inscrição', 'valor' => 20,
                    'estado' => 'pago', 'valor_pago' => 20, 'valor_em_aberto' => 0, 'bank_statement_id' => $bank->id,
                    'data_pagamento' => '2026-09-14']);
                $payment->allocations()->create(['financial_entry_id' => $entry->id, 'amount' => 20,
                    'status' => 'confirmed', 'allocated_at' => now()]);
                app(\App\Services\Financeiro\FiscalEmissionQueueService::class)->queueFinancialEntry($entry);
            }
            $this->postJson($apply, $data)->assertStatus(409);
            $review = $this->getJson($url)->assertOk()->assertJsonPath('rows.0.reason', null);
            $data['fingerprint'] = $review->json('fingerprint');
        }
        $duplicate = $bank->replicate();
        $duplicate->referencia = 'another';
        $duplicate->save();
        $this->postJson($apply, $data)->assertStatus(409);
        $this->assertDatabaseCount('payments', (int) $paid);
        $duplicate->delete();
        $this->postJson($apply, $data)->assertOk()->assertJsonPath('settled', $paid ? 0 : 1)->assertJsonPath('linked', (int) $paid);
        if ($historical) {
            $this->assertDatabaseHas('invoices', ['mes' => '2026-07', 'numero_recibo' => '1681', 'estado_pagamento' => 'pago']);
            self::assertSame('pendente', $fee->fresh()->estado_pagamento);
            $this->assertDatabaseCount('invoices', 2);
        }
        $this->assertDatabaseHas('invoices', ['numero_recibo' => '1681', 'estado_pagamento' => 'pago']);
        $this->assertDatabaseHas('fiscal_document_requests', ['external_document_id' => $doc['ID'], 'status' => 'issued']);
        if ($signup) {
            self::assertSame(2, \App\Models\FiscalDocumentRequest::where('external_document_id', $doc['ID'])->where('status', 'issued')->count());
        }
        self::assertTrue($bank->refresh()->conciliado);
        $this->postJson($apply, $data)->assertStatus(409);
        $this->assertDatabaseCount('payments', 1);
        foreach (Http::recorded() as [$request]) {
            self::assertSame('GET', $request->method());
        }
    }

    public function test_all_resources_use_get_and_repeated_runs_replace_only_the_completed_index(): void
    {
        $row = ['ID' => (string) Str::uuid(), 'Name' => 'TestName', 'IsClient' => true, 'DocumentTypeID' => (string) Str::uuid(), 'Notes' => 'private'];
        Http::fake(fn () => Http::response([$row]));
        foreach (WintouchReadClient::RESOURCES as $resource) {
            for ($n = 0; $n < 2; $n++) {
                $this->postJson($this->url, compact('resource') + ['offset' => 0])->assertOk()
                    ->assertJson(['done' => true, 'stored' => 1])->assertDontSee('TestName');
            }
        }
        foreach (Http::recorded() as [$request]) {
            self::assertSame('GET', $request->method());
        }
        self::assertCount(6, WintouchSettings::status()['sync']);
        $this->assertDatabaseCount('wintouch_sync_rows', 6);
        $this->assertDatabaseCount('wintouch_sync_runs', 6);
        foreach (DB::table('wintouch_sync_rows')->pluck('encrypted_data') as $value) {
            self::assertStringNotContainsString('TestName', $value);
            self::assertStringNotContainsString('private', Crypt::decryptString($value));
        }
    }

    public function test_repeated_page_preserves_the_previous_complete_read_and_foreign_cursor_is_rejected(): void
    {
        $page = array_map(fn ($i) => ['ID' => (string) Str::uuid(), 'IsClient' => $i !== 1, 'Name' => 'Sample'], range(1, 50));
        Http::fakeSequence()->push([$page[1]])->push($page)->push($page)->push('private', 403)->push([]);
        $data = ['resource' => 'entities', 'offset' => 0];
        $this->postJson($this->url, $data)->assertOk();
        $result = $this->postJson($this->url, $data)->assertOk()->assertJson(['done' => false, 'stored' => 49])->json();
        $next = ['run' => $result['run'], 'resource' => 'entities', 'offset' => 50];
        $this->postJson($this->url, ['resource' => 'products'] + $next)->assertStatus(409);
        $this->postJson($this->url, $next)->assertStatus(502);
        $this->postJson($this->url, $next)->assertStatus(502)->assertDontSee('private');
        self::assertSame(1, WintouchSettings::status()['sync']['entities']->stored);
        $this->postJson($this->url, $next)->assertOk()->assertJson(['done' => true, 'stored' => 49]);
        $this->postJson($this->url, $next)->assertStatus(409);
        $this->assertDatabaseCount('wintouch_sync_rows', 49);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'entities?limit=50&skip=50'));
    }

    public function test_denies_unknown_resources_disabled_connection_and_non_admin(): void
    {
        Http::fake();
        $data = ['resource' => 'entities', 'offset' => 0];
        $this->postJson($this->url, ['resource' => 'other'] + $data)->assertStatus(422);
        DB::table('wintouch_settings')->update(['encrypted_key' => null]);
        $this->postJson($this->url, $data)->assertStatus(409);
        $this->actingAs(User::factory()->create(['perfil' => 'atleta']))->postJson($this->url, $data)->assertForbidden();
        Http::assertNothingSent();
    }
}
