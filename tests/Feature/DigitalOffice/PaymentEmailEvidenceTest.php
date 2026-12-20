<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\BankStatement;
use App\Models\PaymentEmailEvidence;
use App\Services\Financeiro\Gmail\GmailPaymentEvidenceReader;
use App\Services\Financeiro\Gmail\PaymentEvidenceBankMatcher;
use App\Services\Financeiro\Gmail\PaymentEvidenceOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PaymentEmailEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    public function test_default_off_never_contacts_gmail(): void
    {
        config(['payment_evidence.gmail_enabled' => false]);
        Http::preventStrayRequests();
        $this->artisan('finance:receive-payment-evidence')->assertSuccessful();
        $this->assertDatabaseCount('payment_email_evidence', 0);
        Http::assertNothingSent();
    }

    public function test_email_intake_is_idempotent_and_late_import_is_rechecked_without_financial_writes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 12:00:00', 'Europe/Lisbon'));
        $iban = 'PT50'.str_repeat('1', 21);
        config([
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.mailbox' => 'club@example.test',
            'payment_evidence.client_id' => 'test',
            'payment_evidence.client_secret' => 'test',
            'payment_evidence.refresh_token' => 'test',
            'payment_evidence.beneficiary_iban' => $iban,
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
        ]);
        $notice = "*Transferência efetuada*\nA seguinte transferência foi efetuada em 16-12-2026.\n*Conta Destino:* $iban\n*Descritivo:* TEST PAYMENT\n*Valor:* 35,00";
        $raw = base64_encode('SYNTHETIC MIME CONTENT');
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake']),
            self::API.'/profile' => Http::response(['emailAddress' => 'club@example.test']),
            self::API.'/messages?*' => Http::response(['messages' => [['id' => 'gmail1']]]),
            self::API.'/messages/gmail1?format=full' => Http::response([
                'id' => 'gmail1', 'internalDate' => (string) now()->getTimestampMs(), 'sizeEstimate' => 100,
                'payload' => ['mimeType' => 'text/plain', 'headers' => [['name' => 'Subject', 'value' => 'Test payment']], 'body' => ['data' => base64_encode($notice)]],
            ]),
            self::API.'/messages/gmail1?format=raw' => Http::response(['raw' => $raw]),
        ]);
        $this->artisan('finance:receive-payment-evidence')->assertSuccessful();
        $this->artisan('finance:receive-payment-evidence')->assertSuccessful();
        $this->assertDatabaseCount('payment_email_evidence', 1);
        $evidence = PaymentEmailEvidence::query()->sole();
        $this->assertSame('waiting_statement', $evidence->status);
        $this->assertSame(3500, $evidence->proof['amount_cents']);
        $this->assertSame($raw, $evidence->raw_message);
        $this->assertNotSame($raw, DB::table('payment_email_evidence')->value('raw_message'));

        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-16',
            'descricao' => 'TEST PAYMENT', 'valor' => 35, 'valor_por_conciliar' => 35,
        ]);
        app(PaymentEvidenceBankMatcher::class)->recheck();
        $this->assertSame('bank_candidate', $evidence->fresh()->status);
        $this->assertSame($bank->id, $evidence->fresh()->candidate_bank_statement_id);
        $this->assertFalse($bank->fresh()->conciliado);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('fiscal_document_requests', 0);
        $overview = app(PaymentEvidenceOverview::class)->read();
        $this->assertSame(1, $overview['bank_candidates']);
        $this->assertArrayNotHasKey('raw_message', $overview['items'][0]);
    }

    public function test_only_explicit_unique_invoice_reference_can_settle_and_repeat_is_safe(): void
    {
        config([
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => false,
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
        ]);
        $reference = 'REF-TEST-90812';
        $user = \App\Models\User::factory()->create();
        $center = \App\Models\CostCenter::query()->create(['codigo' => 'CC-EMAIL', 'nome' => 'Teste', 'tipo' => 'departamento', 'ativo' => true]);
        $invoice = \App\Models\Invoice::query()->create([
            'user_id' => $user->id, 'data_fatura' => '2026-12-01', 'data_emissao' => '2026-12-01',
            'data_vencimento' => '2026-12-10', 'valor_total' => 35, 'estado_pagamento' => 'pendente',
            'referencia_pagamento' => $reference, 'centro_custo_id' => $center->id, 'tipo' => 'mensalidade', 'oculta' => false,
        ]);
        \App\Models\InvoiceItem::query()->create([
            'fatura_id' => $invoice->id, 'descricao' => 'Mensalidade', 'quantidade' => 1,
            'valor_unitario' => 35, 'imposto_percentual' => 0, 'total_linha' => 35, 'centro_custo_id' => $center->id,
        ]);
        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-16', 'descricao' => $reference,
            'referencia' => $reference, 'valor' => 35, 'valor_por_conciliar' => 35, 'valor_conciliado' => 0,
            'conciliado' => false, 'conciliacao_status' => 'unreconciled',
        ]);
        $proof = ['date' => '2026-12-16', 'reference' => $reference, 'amount_cents' => 3500];
        $evidence = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'exact1', 'received_at' => now(),
            'proof' => $proof, 'proof_fingerprint' => hash('sha256', json_encode($proof)),
            'status' => 'waiting_statement',
        ]);
        app(PaymentEvidenceBankMatcher::class)->recheck();
        $this->assertSame('bank_candidate', $evidence->fresh()->status);
        $service = app(\App\Services\Financeiro\Gmail\ExactPaymentEvidenceSettlement::class);
        $this->assertSame(0, $service->reconcile());
        $this->assertDatabaseCount('payments', 0);
        config(['payment_evidence.auto_reconcile_enabled' => true]);
        $this->assertSame(1, $service->reconcile());
        $this->assertSame(0, $service->reconcile());
        $this->assertSame('reconciled', $evidence->fresh()->status);
        $this->assertNotNull($evidence->fresh()->settled_payment_id);
        $this->assertSame('pago', $invoice->fresh()->estado_pagamento);
        $this->assertTrue($bank->fresh()->conciliado);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseMissing('fiscal_document_requests', ['status' => 'issued']);
    }

    public function test_date_amount_candidate_and_learned_payer_are_review_only(): void
    {
        config([
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => true,
        ]);
        $user = \App\Models\User::factory()->create(['name' => 'Atleta Teste']);
        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-16',
            'descricao' => 'TRF CR INTRAB 14 DE ORDENANTE TESTE', 'valor' => 35,
            'valor_por_conciliar' => 35, 'valor_conciliado' => 0, 'conciliado' => false,
        ]);
        $proof = ['date' => '2026-12-16', 'reference' => 'NATACAO ATLETA TESTE', 'amount_cents' => 3500];
        $evidence = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'review1', 'received_at' => now(),
            'proof' => $proof, 'proof_fingerprint' => hash('sha256', json_encode($proof)),
            'status' => 'waiting_statement',
        ]);
        app(PaymentEvidenceBankMatcher::class)->recheck();
        $this->assertSame('review_bank', $evidence->fresh()->status);
        $this->assertSame('same_date_amount_review', $evidence->fresh()->reason);
        $this->assertSame($bank->id, $evidence->fresh()->candidate_bank_statement_id);
        $review = app(PaymentEvidenceOverview::class)->read()['items'][0]['bank_review'];
        $this->assertNull($review['confirmed_payer_target']);

        $aliases = app(\App\Services\Financeiro\ReconciliationAliasService::class);
        $aliases->learnFromConfirmedReconciliation($bank, $user->id);
        $review = app(PaymentEvidenceOverview::class)->read()['items'][0]['bank_review'];
        $this->assertSame('Atleta Teste', $review['confirmed_payer_target']);
        $this->assertSame(3500, $review['available_cents']);
        $other = \App\Models\User::factory()->create();
        $aliases->learnFromConfirmedReconciliation($bank, $other->id);
        $review = app(PaymentEvidenceOverview::class)->read()['items'][0]['bank_review'];
        $this->assertTrue($review['payer_ambiguous']);
        $this->assertNull($review['confirmed_payer_target']);
        $this->assertSame(0, app(\App\Services\Financeiro\Gmail\ExactPaymentEvidenceSettlement::class)->reconcile());
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('fiscal_document_requests', 0);
    }

    public function test_bridge_prepares_canonical_bank_proposals_without_settling(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00', 'Europe/Lisbon'));
        config([
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => false,
        ]);
        $user = \App\Models\User::factory()->create(['name' => 'Atleta Teste']);
        $center = \App\Models\CostCenter::query()->create(['codigo' => 'CC-BRIDGE', 'nome' => 'Teste', 'tipo' => 'departamento', 'ativo' => true]);
        $invoice = \App\Models\Invoice::query()->create([
            'user_id' => $user->id, 'data_fatura' => '2026-12-01', 'data_emissao' => '2026-12-01',
            'data_vencimento' => '2026-12-16', 'mes' => '2026-12', 'valor_total' => 35,
            'estado_pagamento' => 'pendente', 'centro_custo_id' => $center->id, 'tipo' => 'mensalidade', 'oculta' => false,
        ]);
        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-16',
            'descricao' => 'TRF CR INTRAB 14 DE ORDENANTE TESTE', 'valor' => 35, 'valor_por_conciliar' => 35,
            'valor_conciliado' => 0, 'conciliado' => false,
        ]);
        $proof = ['date' => '2026-12-16', 'reference' => 'NATACAO ATLETA TESTE', 'amount_cents' => 3500];
        $evidence = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'bridge1', 'received_at' => now(),
            'proof' => $proof, 'proof_fingerprint' => hash('sha256', json_encode($proof)),
            'status' => 'waiting_statement',
        ]);
        app(\App\Services\Financeiro\ReconciliationAliasService::class)->learnFromConfirmedReconciliation($bank, $user->id);
        app(PaymentEvidenceBankMatcher::class)->recheck();

        $bridge = app(\App\Services\Financeiro\Gmail\PaymentEvidenceSuggestionBridge::class);
        $this->assertSame(1, $bridge->prepare());
        $this->assertSame(0, $bridge->prepare());
        $this->assertSame('review_bank', $evidence->fresh()->status);
        $suggestion = $bank->suggestions()->where('status', 'suggested')->firstOrFail();
        $this->assertSame($invoice->id, $suggestion->suggested_allocations[0]['invoice_id']);
        $review = app(PaymentEvidenceOverview::class)->read()['items'][0]['bank_review'];
        $this->assertSame($bank->id, $review['id']);
        $this->assertSame($suggestion->id, $review['proposals'][0]['id']);
        $this->assertSame(3500, $review['proposals'][0]['allocated_cents']);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('fiscal_document_requests', 0);
        $this->assertFalse($bank->fresh()->conciliado);
    }

    public function test_known_payer_auto_confirmation_is_explicit_opt_in_and_reversal_never_replays(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00', 'Europe/Lisbon'));
        config([
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => true,
            'payment_evidence.auto_known_payer_enabled' => false,
        ]);
        $user = \App\Models\User::factory()->create(['name' => 'Atleta Teste']);
        $actor = \App\Models\User::factory()->create();
        $center = \App\Models\CostCenter::query()->create(['codigo' => 'CC-KNOWN', 'nome' => 'Teste', 'tipo' => 'departamento', 'ativo' => true]);
        $invoice = \App\Models\Invoice::query()->create([
            'user_id' => $user->id, 'data_fatura' => '2026-12-01', 'data_emissao' => '2026-12-01',
            'data_vencimento' => '2026-12-16', 'mes' => '2026-12', 'valor_total' => 35,
            'estado_pagamento' => 'pendente', 'centro_custo_id' => $center->id, 'tipo' => 'mensalidade', 'oculta' => false,
        ]);
        \App\Models\InvoiceItem::query()->create([
            'fatura_id' => $invoice->id, 'descricao' => 'Mensalidade', 'quantidade' => 1,
            'valor_unitario' => 35, 'imposto_percentual' => 0, 'total_linha' => 35, 'centro_custo_id' => $center->id,
        ]);
        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-16',
            'descricao' => 'TRF CR INTRAB 14 DE ORDENANTE TESTE', 'valor' => 35, 'valor_por_conciliar' => 35,
            'valor_conciliado' => 0, 'conciliado' => false,
        ]);
        $proof = ['date' => '2026-12-16', 'reference' => 'NATACAO ATLETA TESTE', 'amount_cents' => 3500];
        $evidence = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'known1', 'received_at' => now(),
            'proof' => $proof, 'proof_fingerprint' => hash('sha256', json_encode($proof)),
            'status' => 'waiting_statement',
        ]);
        $aliases = app(\App\Services\Financeiro\ReconciliationAliasService::class);
        $alias = $aliases->learnFromConfirmedReconciliation($bank, $user->id, null, $actor->id)[0];
        app(PaymentEvidenceBankMatcher::class)->recheck();
        app(\App\Services\Financeiro\Gmail\PaymentEvidenceSuggestionBridge::class)->prepare();
        $proposal = $bank->suggestions()->where('status', 'suggested')->sole();

        $service = app(\App\Services\Financeiro\Gmail\KnownPayerPaymentEvidenceSettlement::class);
        $this->assertSame(0, $service->reconcile());
        config(['payment_evidence.auto_known_payer_enabled' => true]);
        $this->assertSame(0, $service->reconcile()); // generic description does not establish purpose
        $proof['reference'] = 'MENSALIDADE';
        $evidence->update(['proof' => $proof, 'proof_fingerprint' => hash('sha256', json_encode($proof))]);
        $proposal->update(['unallocated_amount' => 5]);
        $this->assertSame(0, $service->reconcile()); // no automatic credit or excess receipt
        $proposal->update(['unallocated_amount' => 0]);

        $other = \App\Models\User::factory()->create();
        $conflict = $aliases->learnFromConfirmedReconciliation($bank, $other->id, null, $actor->id)[0];
        $this->assertSame(0, $service->reconcile());
        $aliases->deactivateAlias($conflict);

        $this->assertSame(1, $service->reconcile());
        $this->assertSame(0, $service->reconcile());
        $this->assertSame('pago', $invoice->fresh()->estado_pagamento);
        $this->assertSame('confirmed', $proposal->fresh()->status);
        $this->assertSame('reconciled', $evidence->fresh()->status);
        $this->assertSame(1, $alias->fresh()->match_count);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseMissing('fiscal_document_requests', ['status' => 'issued']);
        app(\App\Services\Financeiro\BankReconciliationService::class)->unreconcile($bank->fresh());
        $this->assertSame('payment_reversed_manual_review', $evidence->fresh()->reason);
        $this->assertSame(1, $alias->fresh()->match_count);
        app(PaymentEvidenceBankMatcher::class)->recheck();
        $this->assertSame(0, $service->reconcile());
    }

    public function test_known_payer_settles_all_due_months_only_with_explicit_plural_purpose(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00', 'Europe/Lisbon'));
        config([
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => true,
            'payment_evidence.auto_known_payer_enabled' => true,
        ]);
        $user = \App\Models\User::factory()->create(['name' => 'Atleta Teste']);
        $actor = \App\Models\User::factory()->create();
        $center = \App\Models\CostCenter::query()->create(['codigo' => 'CC-MULTI', 'nome' => 'Teste', 'tipo' => 'departamento', 'ativo' => true]);
        $invoice = \App\Models\Invoice::query()->create([
            'user_id' => $user->id, 'data_fatura' => '2026-12-01', 'data_emissao' => '2026-12-01',
            'data_vencimento' => '2026-12-16', 'mes' => '2026-12', 'valor_total' => 35,
            'estado_pagamento' => 'pendente', 'centro_custo_id' => $center->id, 'tipo' => 'mensalidade', 'oculta' => false,
        ]);
        \App\Models\InvoiceItem::query()->create([
            'fatura_id' => $invoice->id, 'descricao' => 'Mensalidade', 'quantidade' => 1,
            'valor_unitario' => 35, 'imposto_percentual' => 0, 'total_linha' => 35, 'centro_custo_id' => $center->id,
        ]);
        $previous = $invoice->replicate();
        $previous->fill([
            'mes' => '2026-11', 'data_fatura' => '2026-11-01', 'data_emissao' => '2026-11-01',
            'data_vencimento' => '2026-11-16',
        ])->save();
        \App\Models\InvoiceItem::query()->create([
            'fatura_id' => $previous->id, 'descricao' => 'Mensalidade', 'quantidade' => 1,
            'valor_unitario' => 35, 'imposto_percentual' => 0, 'total_linha' => 35, 'centro_custo_id' => $center->id,
        ]);
        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-16',
            'descricao' => 'TRF CR INTRAB 14 DE ORDENANTE TESTE', 'valor' => 70, 'valor_por_conciliar' => 70,
            'valor_conciliado' => 0, 'conciliado' => false,
        ]);
        $proof = ['date' => '2026-12-16', 'reference' => 'MENSALIDADE', 'amount_cents' => 7000];
        $evidence = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'multi1', 'received_at' => now(),
            'proof' => $proof, 'proof_fingerprint' => hash('sha256', json_encode($proof)),
            'status' => 'waiting_statement',
        ]);
        $aliases = app(\App\Services\Financeiro\ReconciliationAliasService::class);
        $alias = $aliases->learnFromConfirmedReconciliation($bank, $user->id, null, $actor->id)[0];
        app(PaymentEvidenceBankMatcher::class)->recheck();
        app(\App\Services\Financeiro\Gmail\PaymentEvidenceSuggestionBridge::class)->prepare();
        $proposal = $bank->suggestions()->where('status', 'suggested')->sole();

        $service = app(\App\Services\Financeiro\Gmail\KnownPayerPaymentEvidenceSettlement::class);
        $this->assertSame(0, $service->reconcile()); // singular cannot settle two months
        $proof['reference'] = 'MENSALIDADES';
        $evidence->update(['proof' => $proof, 'proof_fingerprint' => hash('sha256', json_encode($proof))]);
        $allocations = $proposal->suggested_allocations;
        $this->assertCount(2, $allocations);
        $proposal->update(['suggested_allocations' => [$allocations[0], $allocations[0]]]);
        $this->assertSame(0, $service->reconcile()); // repeated obligation
        $proposal->update(['suggested_allocations' => $allocations]);

        $previous->update(['data_vencimento' => '2026-12-20']);
        $this->assertSame(0, $service->reconcile()); // not yet due
        $previous->update(['data_vencimento' => '2026-11-16']);
        $this->assertSame(1, $service->reconcile());
        $this->assertSame(0, $service->reconcile());
        $this->assertSame('pago', $invoice->fresh()->estado_pagamento);
        $this->assertSame('pago', $previous->fresh()->estado_pagamento);
        $this->assertSame('reconciled', $evidence->fresh()->status);
        $this->assertSame('confirmed', $proposal->fresh()->status);
        $this->assertSame(1, $alias->fresh()->match_count);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseMissing('fiscal_document_requests', ['status' => 'issued']);
    }

    public function test_wrong_mailbox_fails_before_listing_messages(): void
    {
        config([
            'payment_evidence.gmail_enabled' => true, 'payment_evidence.mailbox' => 'club@example.test',
            'payment_evidence.client_id' => 'test', 'payment_evidence.client_secret' => 'test', 'payment_evidence.refresh_token' => 'test',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake']),
            self::API.'/profile' => Http::response(['emailAddress' => 'another@example.test']),
        ]);
        $this->expectException(\RuntimeException::class);
        app(GmailPaymentEvidenceReader::class)->sync();
    }
}
