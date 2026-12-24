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

    public function test_overview_keeps_old_open_cases_visible_separately_from_recent_activity(): void
    {
        $base = ['mailbox' => 'club@example.test', 'received_at' => '2026-12-01 10:00:00'];
        for ($i = 0; $i < 21; $i++) {
            PaymentEmailEvidence::query()->create($base + [
                'provider_id' => 'old-'.$i, 'subject' => 'Open '.$i, 'status' => 'review_extraction',
            ]);
        }
        for ($i = 0; $i < 21; $i++) {
            PaymentEmailEvidence::query()->create([
                'mailbox' => 'club@example.test', 'provider_id' => 'late-'.$i,
                'received_at' => '2026-12-20 10:00:00', 'subject' => 'Recent '.$i, 'status' => 'reconciled',
            ]);
        }
        PaymentEmailEvidence::query()->create($base + [
            'provider_id' => 'waiting', 'subject' => 'Waiting', 'status' => 'waiting_statement',
        ]);
        $first = app(PaymentEvidenceOverview::class)->read();
        $second = app(PaymentEvidenceOverview::class)->read(2);
        $this->assertSame(43, $first['total']);
        $this->assertSame(21, $first['open_count']);
        $this->assertSame(21, $first['reconciled']);
        $this->assertSame(1, $first['waiting_statement']);
        $this->assertSame(2, $first['work_last_page']);
        $this->assertCount(20, $first['work_items']);
        $this->assertCount(1, $second['work_items']);
        $this->assertSame(2, $second['work_page']);
        $this->assertSame(2, app(PaymentEvidenceOverview::class)->read(999)['work_page']);
        $this->assertSame(['review_extraction'], collect($first['work_items'])->pluck('status')->unique()->values()->all());
        $this->assertSame(['reconciled'], collect($first['items'])->pluck('status')->unique()->values()->all());
        $this->assertNotContains($second['work_items'][0]['id'], collect($first['work_items'])->pluck('id')->all());
        $this->assertDatabaseCount('payment_email_evidence', 43);
    }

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

    public function test_bank_window_is_inclusive_and_late_import_remains_review_only(): void
    {
        config(['payment_evidence.statement_account' => 'TEST_ACCOUNT']);
        $evidence = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'window',
            'received_at' => '2026-12-16 10:00:00', 'subject' => 'Window',
            'status' => 'waiting_statement', 'proof_fingerprint' => hash('sha256', 'window'),
            'proof' => ['date' => '2026-12-16', 'amount_cents' => 3500, 'reference' => 'WINDOW PAYMENT'],
        ]);
        $matcher = app(PaymentEvidenceBankMatcher::class);
        BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-12',
            'descricao' => 'WINDOW PAYMENT', 'valor' => 35, 'valor_por_conciliar' => 35,
        ]);
        BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-17',
            'descricao' => 'OTHER', 'valor' => 10, 'valor_por_conciliar' => 10,
        ]);
        $matcher->recheck();
        $this->assertSame('waiting_statement', $evidence->fresh()->status);

        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-23',
            'descricao' => 'WINDOW PAYMENT', 'valor' => 35, 'valor_por_conciliar' => 35,
        ]);
        $matcher->recheck();
        $this->assertSame('window_amount_review', $evidence->fresh()->reason);
        $this->assertSame($bank->id, $evidence->fresh()->candidate_bank_statement_id);
        BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-13',
            'descricao' => 'WINDOW PAYMENT', 'valor' => 35, 'valor_por_conciliar' => 35,
        ]);
        $matcher->recheck();
        $this->assertSame('ambiguous_bank_rows', $evidence->fresh()->reason);
        $this->assertNull($evidence->fresh()->candidate_bank_statement_id);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('fiscal_document_requests', 0);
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

    #[\PHPUnit\Framework\Attributes\DataProvider('documentReconciliationCases')]
    public function test_exact_reconciliation_requires_current_destination_and_unique_bank_and_invoice(string $case, ?string $reason, string $bankDate = '2026-12-16', bool $document = true, string $candidateState = 'bank_candidate'): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 12:00:00', 'Europe/Lisbon'));
        $iban = 'PT50'.str_repeat('1', 21);
        config([
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.documents_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => true,
            'payment_evidence.auto_document_reconcile_enabled' => $case !== 'disabled',
            'payment_evidence.auto_exact_window_enabled' => str_starts_with($case, 'window_') && $case !== 'window_disabled',
            'payment_evidence.beneficiary_iban' => $iban,
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
        ]);
        Http::preventStrayRequests();
        $reference = 'REF-DOCUMENT-90812';
        $user = \App\Models\User::factory()->create();
        $center = \App\Models\CostCenter::query()->create(['codigo' => 'CC-DOCUMENT', 'nome' => 'Teste', 'tipo' => 'departamento', 'ativo' => true]);
        $invoice = \App\Models\Invoice::query()->create([
            'user_id' => $user->id, 'data_fatura' => '2026-12-01',
            'data_emissao' => match ($case) { 'future_invoice' => '2026-12-17', 'window_future_invoice' => '2026-12-14', default => '2026-12-01' },
            'data_vencimento' => '2026-12-20', 'valor_total' => 35, 'estado_pagamento' => 'pendente',
            'referencia_pagamento' => $reference, 'centro_custo_id' => $center->id, 'tipo' => 'mensalidade', 'oculta' => false,
        ]);
        \App\Models\InvoiceItem::query()->create([
            'fatura_id' => $invoice->id, 'descricao' => 'Mensalidade', 'quantidade' => 1,
            'valor_unitario' => 35, 'imposto_percentual' => 0, 'total_linha' => 35, 'centro_custo_id' => $center->id,
        ]);
        $fields = ['date' => '2026-12-16', 'amount_cents' => 3500, 'reference' => $reference];
        $proof = $document ? $fields + ['source' => 'attachment'] : $fields;
        if ($document && $case !== 'legacy') {
            $proof['document_beneficiary_sha256'] = hash('sha256', $case === 'changed_destination' ? 'PT50'.str_repeat('2', 21) : $iban);
        }
        $evidence = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'document-exact', 'received_at' => now(),
            'proof' => $proof,
            'proof_fingerprint' => hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
            'status' => 'waiting_statement',
        ]);
        $matcher = app(PaymentEvidenceBankMatcher::class);
        $service = app(\App\Services\Financeiro\Gmail\ExactPaymentEvidenceSettlement::class);
        $matcher->recheck();
        $this->assertSame('waiting_statement', $evidence->fresh()->status);
        $this->assertSame(0, $service->reconcile());
        $this->assertDatabaseCount('bank_statements', 0);
        $this->assertDatabaseCount('payments', 0);

        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => $bankDate, 'descricao' => $reference,
            'referencia' => $reference, 'valor' => 35, 'valor_por_conciliar' => 35, 'valor_conciliado' => 0,
            'conciliado' => false, 'conciliacao_status' => 'unreconciled',
        ]);
        $matcher->recheck();
        $this->assertSame($candidateState, $evidence->fresh()->status);
        if (in_array($case, ['ambiguous_bank', 'window_ambiguous_bank'], true)) {
            // Simulate another imported row appearing after candidate selection.
            BankStatement::query()->create([
                'conta' => 'TEST_ACCOUNT', 'data_movimento' => $case === 'window_ambiguous_bank' ? '2026-12-13' : '2026-12-17', 'descricao' => 'Outra transferência',
                'referencia' => 'DIFFERENT-REFERENCE', 'valor' => 35,
                'valor_por_conciliar' => 35, 'valor_conciliado' => 0, 'conciliado' => false,
            ]);
        }
        if ($case === 'duplicate_claim') {
            PaymentEmailEvidence::query()->create([
                'mailbox' => 'club@example.test', 'provider_id' => 'document-copy', 'received_at' => now(),
                'proof' => $fields, 'proof_fingerprint' => $evidence->proof_fingerprint,
                'status' => 'review_bank',
            ]);
        }
        if ($case === 'window_revoked') {
            config(['payment_evidence.auto_exact_window_enabled' => false]);
        }
        if ($reason !== null) {
            $this->assertSame(0, $service->reconcile());
            $this->assertSame($candidateState === 'review_bank' || $case === 'window_revoked' ? 'review_bank' : 'review_allocation', $evidence->fresh()->status);
            $this->assertSame($reason, $evidence->fresh()->reason);
            $this->assertDatabaseCount('payments', 0);
            $this->assertFalse($bank->fresh()->conciliado);
            $this->assertDatabaseCount('fiscal_document_requests', 0);
        } else {
            $this->assertSame(1, $service->reconcile());
            $matcher->recheck();
            $this->assertSame(0, $service->reconcile());
            $this->assertSame('reconciled', $evidence->fresh()->status);
            $this->assertNotNull($evidence->fresh()->settled_payment_id);
            $payment = \App\Models\Payment::query()->findOrFail($evidence->fresh()->settled_payment_id);
            $this->assertSame($bankDate, $payment->payment_date->toDateString());
            if ($bankDate !== $fields['date']) {
                $this->assertSame($fields['date'], data_get($payment->metadata, 'evidence_transfer_date'));
                $this->assertSame($bankDate, data_get($payment->metadata, 'evidence_bank_date'));
            }
            $this->assertTrue($bank->fresh()->conciliado);
            $this->assertSame('pago', $invoice->fresh()->estado_pagamento);
            $this->assertDatabaseCount('bank_statements', 1);
            $this->assertDatabaseCount('payments', 1);
            $this->assertDatabaseCount('payment_allocations', 1);
            $this->assertDatabaseHas('fiscal_document_requests', ['invoice_id' => $invoice->id]);
            $this->assertDatabaseMissing('fiscal_document_requests', ['status' => 'issued']);
        }
        Http::assertNothingSent();
    }

    public static function documentReconciliationCases(): array
    {
        return [
            'exact document' => ['exact', null],
            'disabled by default' => ['disabled', 'document_extraction_requires_review'],
            'historical proof without destination attestation' => ['legacy', 'document_extraction_requires_review'],
            'changed destination' => ['changed_destination', 'document_extraction_requires_review'],
            'bank ambiguity after matching' => ['ambiguous_bank', 'document_bank_match_ambiguous'],
            'duplicated proof' => ['duplicate_claim', 'duplicate_claim'],
            'future invoice' => ['future_invoice', 'document_invoice_date_requires_review'],
            'exact text at minus three days' => ['window_before', null, '2026-12-13', false],
            'exact document at plus seven days' => ['window_after', null, '2026-12-23'],
            'cross-date option off' => ['window_disabled', 'window_amount_review', '2026-12-17', false, 'review_bank'],
            'cross-date option revoked after matching' => ['window_revoked', 'window_amount_review', '2026-12-17', false],
            'another bank row after candidate selected' => ['window_ambiguous_bank', 'window_bank_match_ambiguous', '2026-12-23'],
            'outside window' => ['window_outside', 'bank_not_matched', '2026-12-24', false, 'review_bank'],
            'invoice newer than earliest date' => ['window_future_invoice', 'window_invoice_date_requires_review', '2026-12-13', false],
        ];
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

    #[\PHPUnit\Framework\Attributes\DataProvider('knownPayerEvidenceSources')]
    public function test_known_payer_auto_confirmation_is_explicit_opt_in_and_reversal_never_replays(bool $document): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00', 'Europe/Lisbon'));
        config([
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => true,
            'payment_evidence.auto_known_payer_enabled' => false,
            'payment_evidence.documents_enabled' => $document,
            'payment_evidence.auto_document_reconcile_enabled' => $document,
            'payment_evidence.auto_document_known_payer_enabled' => false,
            'payment_evidence.beneficiary_iban' => 'PT50'.str_repeat('1', 21),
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
            ...$this->proofValues($proof, $document),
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
        $evidence->update($this->proofValues($proof, $document));
        if ($document) {
            $this->assertSame(0, $service->reconcile()); // the document-by-alias option is independent
            config(['payment_evidence.auto_document_known_payer_enabled' => true]);
            config(['payment_evidence.beneficiary_iban' => 'PT50'.str_repeat('2', 21)]);
            $this->assertSame(0, $service->reconcile());
            config(['payment_evidence.beneficiary_iban' => 'PT50'.str_repeat('1', 21)]);
            $invalidProof = $this->proofValues($proof, true);
            unset($invalidProof['proof']['document_beneficiary_sha256']);
            $evidence->update($invalidProof);
            $this->assertSame(0, $service->reconcile());
            $evidence->update($this->proofValues($proof, true));
        }
        $proposal->update(['unallocated_amount' => 5]);
        $this->assertSame(0, $service->reconcile()); // no automatic credit or excess receipt
        $proposal->update(['unallocated_amount' => 0]);

        $other = \App\Models\User::factory()->create();
        $conflict = $aliases->learnFromConfirmedReconciliation($bank, $other->id, null, $actor->id)[0];
        $this->assertSame(0, $service->reconcile());
        $aliases->deactivateAlias($conflict);

        if ($document) {
            $invoice->update(['data_emissao' => '2026-12-17']);
            $this->assertSame(0, $service->reconcile());
            $invoice->update(['data_emissao' => '2026-12-01']);
        }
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

    #[\PHPUnit\Framework\Attributes\DataProvider('knownPayerEvidenceSources')]
    public function test_known_payer_plural_reference_settles_all_monthly_fees_once(bool $document): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00', 'Europe/Lisbon'));
        Http::fake();
        \Illuminate\Support\Facades\Mail::fake();
        config([
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => true,
            'payment_evidence.auto_known_payer_enabled' => true,
            'payment_evidence.documents_enabled' => $document,
            'payment_evidence.auto_document_reconcile_enabled' => $document,
            'payment_evidence.auto_document_known_payer_enabled' => $document,
            'payment_evidence.beneficiary_iban' => 'PT50'.str_repeat('1', 21),
        ]);
        $user = \App\Models\User::factory()->create(['name' => 'Atleta Teste']);
        $actor = \App\Models\User::factory()->create();
        $center = \App\Models\CostCenter::query()->create(['codigo' => 'CC-MULTI', 'nome' => 'Teste', 'tipo' => 'departamento', 'ativo' => true]);
        $invoices = [];
        foreach (['2026-11', '2026-12'] as $month) {
            $invoice = \App\Models\Invoice::query()->create([
                'user_id' => $user->id, 'data_fatura' => $month.'-01', 'data_emissao' => $month.'-01',
                'data_vencimento' => $month.'-16', 'mes' => $month, 'valor_total' => 35,
                'estado_pagamento' => 'pendente', 'centro_custo_id' => $center->id, 'tipo' => 'mensalidade', 'oculta' => false,
            ]);
            \App\Models\InvoiceItem::query()->create([
                'fatura_id' => $invoice->id, 'descricao' => 'Mensalidade', 'quantidade' => 1,
                'valor_unitario' => 35, 'imposto_percentual' => 0, 'total_linha' => 35, 'centro_custo_id' => $center->id,
            ]);
            $invoices[] = $invoice;
        }
        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-16',
            'descricao' => 'TRF CR INTRAB 14 DE ORDENANTE TESTE', 'valor' => 70, 'valor_por_conciliar' => 70,
            'valor_conciliado' => 0, 'conciliado' => false,
        ]);
        $proof = ['date' => '2026-12-16', 'reference' => 'MENSALIDADE', 'amount_cents' => 7000];
        $evidence = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'known-multi', 'received_at' => now(),
            ...$this->proofValues($proof, $document),
            'status' => 'waiting_statement',
        ]);
        app(\App\Services\Financeiro\ReconciliationAliasService::class)
            ->learnFromConfirmedReconciliation($bank, $user->id, null, $actor->id);
        app(PaymentEvidenceBankMatcher::class)->recheck();
        app(\App\Services\Financeiro\Gmail\PaymentEvidenceSuggestionBridge::class)->prepare();
        $proposal = $bank->suggestions()->where('status', 'suggested')->sole();
        $this->assertCount(2, $proposal->suggested_allocations);

        $service = app(\App\Services\Financeiro\Gmail\KnownPayerPaymentEvidenceSettlement::class);
        $this->assertSame(0, $service->reconcile()); // singular purpose cannot authorise multiple months
        $proof['reference'] = 'MENSALIDADES';
        $evidence->update($this->proofValues($proof, $document));

        // A bank import after matching can invalidate the formerly unique candidate.
        $duplicate = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-18',
            'descricao' => 'OUTRA TRANSFERENCIA', 'valor' => 70, 'valor_por_conciliar' => 70,
            'valor_conciliado' => 0, 'conciliado' => false,
        ]);
        $this->assertSame(0, $service->reconcile());
        $duplicate->delete();

        $original = $proposal->suggested_allocations;
        $proposal->update(['suggested_allocations' => [$original[0], $original[0]]]);
        $this->assertSame(0, $service->reconcile()); // duplicate allocation target
        $proposal->update(['suggested_allocations' => $original]);
        $invoices[0]->update(['estado_pagamento' => 'parcial', 'valor_pago' => 5]);
        $this->assertSame(0, $service->reconcile());
        $invoices[0]->update(['estado_pagamento' => 'pendente', 'valor_pago' => 0]);

        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(1, $service->reconcile());
        $this->assertSame(0, $service->reconcile());
        foreach ($invoices as $invoice) {
            $this->assertSame('pago', $invoice->fresh()->estado_pagamento);
            $this->assertDatabaseHas('payment_allocations', ['invoice_id' => $invoice->id, 'amount' => 35]);
        }
        $this->assertSame('confirmed', $proposal->fresh()->status);
        $this->assertSame('reconciled', $evidence->fresh()->status);
        $this->assertTrue($bank->fresh()->conciliado);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 2);
        $this->assertDatabaseCount('fiscal_document_requests', 2);
        $this->assertDatabaseMissing('fiscal_document_requests', ['status' => 'issued']);
        Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingQueued();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('knownPayerEvidenceSources')]
    public function test_known_family_settles_two_members_from_either_learned_payer(bool $document): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00', 'Europe/Lisbon'));
        Http::fake();
        \Illuminate\Support\Facades\Mail::fake();
        config([
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => true,
            'payment_evidence.auto_known_payer_enabled' => true,
            'payment_evidence.documents_enabled' => $document,
            'payment_evidence.auto_document_reconcile_enabled' => $document,
            'payment_evidence.auto_document_known_payer_enabled' => $document,
            'payment_evidence.beneficiary_iban' => 'PT50'.str_repeat('1', 21),
        ]);
        $first = \App\Models\User::factory()->create(['name' => 'Atleta Um']);
        $second = \App\Models\User::factory()->create(['name' => 'Atleta Dois']);
        $actor = \App\Models\User::factory()->create();
        $family = \App\Models\Familia::query()->create([
            'nome' => 'Familia Teste', 'responsavel_user_id' => $first->id, 'ativo' => true,
        ]);
        $family->members()->attach($first->id, ['papel_na_familia' => 'responsavel']);
        $family->members()->attach($second->id, ['papel_na_familia' => 'educando']);
        $other = \App\Models\User::factory()->create();
        $otherFamily = \App\Models\Familia::query()->create([
            'nome' => 'Outra Familia', 'responsavel_user_id' => $other->id, 'ativo' => true,
        ]);
        $otherFamily->members()->attach($other->id, ['papel_na_familia' => 'responsavel']);
        $center = \App\Models\CostCenter::query()->create(['codigo' => 'CC-FAMILY', 'nome' => 'Teste', 'tipo' => 'departamento', 'ativo' => true]);
        $aliases = app(\App\Services\Financeiro\ReconciliationAliasService::class);
        $service = app(\App\Services\Financeiro\Gmail\KnownPayerPaymentEvidenceSettlement::class);

        $firstAlias = null;
        foreach ([
            ['2026-11', 'ORDENANTE ALFA', $first],
            ['2026-12', 'PAGADOR BETA', $second],
            ['2027-01', 'ORDENANTE ALFA', $first],
        ] as [$month, $payer, $knownUser]) {
            $this->travelTo(Carbon::parse($month.'-18 12:00:00', 'Europe/Lisbon'));
            $invoices = [];
            foreach ([$first, $second] as $user) {
                $invoice = \App\Models\Invoice::query()->create([
                    'user_id' => $user->id, 'data_fatura' => $month.'-01', 'data_emissao' => $month.'-01',
                    'data_vencimento' => $month.'-16', 'mes' => $month, 'valor_total' => 35,
                    'estado_pagamento' => 'pendente', 'centro_custo_id' => $center->id, 'tipo' => 'mensalidade', 'oculta' => false,
                ]);
                \App\Models\InvoiceItem::query()->create([
                    'fatura_id' => $invoice->id, 'descricao' => 'Mensalidade', 'quantidade' => 1,
                    'valor_unitario' => 35, 'imposto_percentual' => 0, 'total_linha' => 35, 'centro_custo_id' => $center->id,
                ]);
                $invoices[] = $invoice;
            }
            $bank = BankStatement::query()->create([
                'conta' => 'TEST_ACCOUNT', 'data_movimento' => $month.'-16',
                'descricao' => 'TRF CR INTRAB 14 DE '.$payer, 'valor' => 70, 'valor_por_conciliar' => 70,
                'valor_conciliado' => 0, 'conciliado' => false,
            ]);
            $proof = ['date' => $month.'-16', 'reference' => 'MENSALIDADES', 'amount_cents' => 7000];
            $evidence = PaymentEmailEvidence::query()->create([
                'mailbox' => 'club@example.test', 'provider_id' => 'family-'.$month, 'received_at' => now(),
                ...$this->proofValues($proof, $document),
                'status' => 'waiting_statement',
            ]);
            $alias = $month === '2027-01'
                ? $firstAlias
                : $aliases->learnFromConfirmedReconciliation($bank, $knownUser->id, $family->id, $actor->id)[0];
            if ($month === '2026-11') {
                $firstAlias = $alias;
            }
            app(PaymentEvidenceBankMatcher::class)->recheck();
            app(\App\Services\Financeiro\Gmail\PaymentEvidenceSuggestionBridge::class)->prepare();
            $proposal = $bank->suggestions()->where('status', 'suggested')->sole();
            $this->assertSame($family->id, $proposal->family_id);
            $this->assertCount(2, $proposal->suggested_allocations);
            if ($month === '2027-01') {
                $this->assertContains('repository_match', $proposal->matched_rules);
            }

            $family->update(['ativo' => false]);
            $this->assertSame(0, $service->reconcile());
            $family->update(['ativo' => true]);
            $otherFamily->members()->attach($second->id, ['papel_na_familia' => 'educando']);
            $this->assertSame(0, $service->reconcile());
            $otherFamily->members()->detach($second->id);
            $conflict = $aliases->learnFromConfirmedReconciliation($bank, $other->id, $otherFamily->id, $actor->id)[0];
            $this->assertSame(0, $service->reconcile());
            $aliases->deactivateAlias($conflict);

            // The same calendar month is valid for different athletes, never for duplicate invoices.
            $original = $proposal->suggested_allocations;
            $proposal->update(['suggested_allocations' => [$original[0], $original[0]]]);
            $this->assertSame(0, $service->reconcile());
            $proposal->update(['suggested_allocations' => $original]);
            $this->assertSame('review_bank', $evidence->fresh()->status);

            $this->assertSame(1, $service->reconcile());
            $this->assertSame(0, $service->reconcile());
            foreach ($invoices as $invoice) {
                $this->assertSame('pago', $invoice->fresh()->estado_pagamento);
                $this->assertDatabaseHas('payment_allocations', [
                    'invoice_id' => $invoice->id, 'payment_id' => $evidence->fresh()->settled_payment_id, 'amount' => 35,
                ]);
            }
            $this->assertDatabaseHas('payments', [
                'id' => $evidence->fresh()->settled_payment_id, 'family_id' => $family->id, 'bank_statement_id' => $bank->id,
            ]);
            $this->assertSame('reconciled', $evidence->fresh()->status);
            $this->assertSame('confirmed', $proposal->fresh()->status);
            $this->assertSame(1, $alias->fresh()->match_count);
        }

        $this->assertDatabaseCount('payments', 3);
        $this->assertDatabaseCount('payment_allocations', 6);
        $this->assertDatabaseCount('fiscal_document_requests', 6);
        $this->assertDatabaseMissing('fiscal_document_requests', ['status' => 'issued']);
        Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingQueued();
    }

    public static function knownPayerEvidenceSources(): array
    {
        return ['text notice' => [false], 'validated document' => [true]];
    }

    private function proofValues(array $fields, bool $document): array
    {
        $canonical = ['date' => $fields['date'], 'amount_cents' => $fields['amount_cents'], 'reference' => $fields['reference']];

        return [
            'proof' => $document ? $canonical + [
                'source' => 'attachment',
                'document_beneficiary_sha256' => hash('sha256', 'PT50'.str_repeat('1', 21)),
            ] : $canonical,
            'proof_fingerprint' => hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
        ];
    }

    public static function mixedPaymentEvidenceCases(): array
    {
        return [
            'text exact' => [false, false],
            'document exact' => [true, false],
            'text surplus' => [false, true],
            'document surplus' => [true, true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mixedPaymentEvidenceCases')]
    public function test_explicit_mixed_payment_settles_obligations_once(bool $document, bool $surplus): void
    {
        $this->travelTo(Carbon::parse('2026-09-18 12:00:00', 'Europe/Lisbon'));
        Http::fake();
        \Illuminate\Support\Facades\Mail::fake();
        config([
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => true,
            'payment_evidence.auto_known_payer_enabled' => true,
            'payment_evidence.documents_enabled' => true,
            'payment_evidence.auto_document_reconcile_enabled' => true,
            'payment_evidence.auto_document_known_payer_enabled' => true,
            'payment_evidence.auto_document_mixed_enabled' => $document,
            'payment_evidence.auto_document_credit_enabled' => $document,
            'payment_evidence.auto_mixed_credit_enabled' => false,
            'payment_evidence.beneficiary_iban' => 'PT50'.str_repeat('1', 21),
        ]);
        $user = \App\Models\User::factory()->create(['name' => 'Atleta Teste']);
        $actor = \App\Models\User::factory()->create();
        $center = \App\Models\CostCenter::query()->create(['codigo' => 'CC-MIXED', 'nome' => 'Teste', 'tipo' => 'departamento', 'ativo' => true]);
        $fee = \App\Models\Invoice::query()->create([
            'user_id' => $user->id, 'data_fatura' => '2026-09-01', 'data_emissao' => '2026-09-01',
            'data_vencimento' => '2026-09-16', 'mes' => '2026-09', 'valor_total' => 35,
            'estado_pagamento' => 'pendente', 'centro_custo_id' => $center->id, 'tipo' => 'mensalidade', 'oculta' => false,
        ]);
        $material = \App\Models\Invoice::query()->create([
            'user_id' => $user->id, 'data_fatura' => '2026-09-01', 'data_emissao' => '2026-09-01',
            'data_vencimento' => '2026-09-16', 'valor_total' => 15,
            'estado_pagamento' => 'pendente', 'centro_custo_id' => $center->id, 'tipo' => 'material', 'oculta' => false,
            'origem_tipo' => 'logistics_request', 'origem_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        foreach ([$fee, $material] as $invoice) {
            \App\Models\InvoiceItem::query()->create([
                'fatura_id' => $invoice->id, 'descricao' => $invoice->tipo, 'quantidade' => 1,
                'valor_unitario' => $invoice->valor_total, 'imposto_percentual' => 0, 'total_linha' => $invoice->valor_total,
                'centro_custo_id' => $center->id,
            ]);
        }
        $registration = null;
        if (! $surplus) {
            $registration = \App\Models\Movement::query()->create([
                'user_id' => $user->id, 'classificacao' => 'receita', 'tipo' => 'inscricao',
                'origem_tipo' => 'season_registration', 'origem_id' => $fee->id,
                'data_emissao' => '2026-09-01', 'data_vencimento' => '2026-09-16',
                'centro_custo_id' => $center->id, 'estado_pagamento' => 'pendente', 'valor_total' => 20,
                'observacoes' => 'Inscrição anual',
            ]);
            $registration->items()->create([
                'descricao' => 'Inscrição anual', 'valor_unitario' => 20, 'quantidade' => 1,
                'total_linha' => 20, 'centro_custo_id' => $center->id,
            ]);
        }
        $amount = $surplus ? 55 : 70;
        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-09-16',
            'descricao' => 'TRF CR INTRAB 14 DE ORDENANTE TESTE', 'valor' => $amount, 'valor_por_conciliar' => $amount,
            'valor_conciliado' => 0, 'conciliado' => false,
        ]);
        $proof = ['date' => '2026-09-16', 'reference' => $surplus ? 'MENSALIDADE' : 'MENSALIDADE INSCRICAO', 'amount_cents' => $amount * 100];
        $evidence = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'known-mixed', 'received_at' => now(),
            ...$this->proofValues($proof, $document),
            'status' => 'waiting_statement',
        ]);
        app(\App\Services\Financeiro\ReconciliationAliasService::class)
            ->learnFromConfirmedReconciliation($bank, $user->id, null, $actor->id);
        app(PaymentEvidenceBankMatcher::class)->recheck();
        app(\App\Services\Financeiro\Gmail\PaymentEvidenceSuggestionBridge::class)->prepare();
        $this->assertTrue($bank->suggestions()->where('status', 'suggested')->exists());

        $service = app(\App\Services\Financeiro\Gmail\KnownPayerPaymentEvidenceSettlement::class);
        $this->assertSame(0, $service->reconcile()); // excess is not permission to infer material
        $proof['reference'] = $surplus ? 'MENSALIDADE MATERIAL' : 'MENSALIDADE INSCRIÇÃO E MATERIAL';
        $evidence->update($this->proofValues($proof, $document));
        $material->update(['oculta' => true]);
        $this->assertSame(0, $service->reconcile()); // an unpublished obligation cannot be collected
        $material->update(['oculta' => false]);
        if ($registration) {
            $registration->update(['valor_total' => 25]);
            $this->assertSame(0, $service->reconcile()); // no repricing or partial allocation
            $registration->update(['valor_total' => 20]);
        }
        if ($document) {
            config(['payment_evidence.auto_document_mixed_enabled' => false]);
            config(['payment_evidence.auto_document_credit_enabled' => true]);
            $this->assertSame(0, $service->reconcile()); // a credit opt-in cannot authorise mixed purposes
            config(['payment_evidence.auto_document_mixed_enabled' => true]);
            $material->update(['valor_total' => 10]);
            $this->assertSame(0, $service->reconcile()); // the declared obligations do not consume the full transfer
            $material->update(['valor_total' => 15]);
        }

        if (! $surplus) {
            config(['payment_evidence.auto_mixed_credit_enabled' => true]);
            $material->update(['valor_total' => 10]);
            $this->assertSame(0, $service->reconcile()); // registration plus surplus remains unsupported
            $material->update(['valor_total' => 15]);
        }
        if ($surplus) {
            $this->assertSame(0, $service->reconcile()); // mixed credit is an independent opt-in
            config(['payment_evidence.auto_mixed_credit_enabled' => true]);
            if ($document) {
                config(['payment_evidence.auto_document_credit_enabled' => false]);
                $this->assertSame(0, $service->reconcile());
                config(['payment_evidence.auto_document_credit_enabled' => true]);
            }
            $other = \App\Models\Invoice::query()->create([
                'user_id' => $user->id, 'data_fatura' => '2026-09-01', 'data_emissao' => '2026-09-01',
                'data_vencimento' => '2026-09-16', 'valor_total' => 5, 'estado_pagamento' => 'pendente',
                'centro_custo_id' => $center->id, 'tipo' => 'inscricao', 'oculta' => false,
            ]);
            $this->assertSame(0, $service->reconcile()); // residual may belong to another obligation
            $other->update(['oculta' => true]);
        }

        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(1, $service->reconcile());
        $this->assertSame(0, $service->reconcile());
        $paymentId = $evidence->fresh()->settled_payment_id;
        foreach ([$fee, $material] as $invoice) {
            $this->assertSame('pago', $invoice->fresh()->estado_pagamento);
            $this->assertDatabaseHas('payment_allocations', [
                'invoice_id' => $invoice->id, 'payment_id' => $paymentId, 'amount' => $invoice->valor_total,
            ]);
        }
        if ($registration) {
            $this->assertSame('pago', $registration->fresh()->estado_pagamento);
            $entry = $registration->financialEntries()->sole();
            $this->assertDatabaseHas('payment_allocations', [
                'financial_entry_id' => $entry->id, 'payment_id' => $paymentId, 'amount' => 20,
            ]);
        }
        $this->assertDatabaseHas('payments', [
            'id' => $paymentId, 'bank_statement_id' => $bank->id, 'allocated_amount' => $surplus ? 50 : 70, 'unallocated_amount' => 0,
        ]);
        $this->assertSame('reconciled', $evidence->fresh()->status);
        $this->assertTrue($bank->fresh()->conciliado);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', $surplus ? 2 : 3);
        $this->assertDatabaseCount('fiscal_document_requests', $surplus ? 2 : 3);
        $this->assertDatabaseCount('account_credits', $surplus ? 1 : 0);
        if ($registration) {
            $payment = \App\Models\Payment::query()->findOrFail($paymentId);
            $request = $fee->fiscalDocumentRequests()->sole();
            $coverage = app(\App\Services\Financeiro\FiscalPaymentReceiptCoverage::class);
            $planner = app(\App\Services\Financeiro\FiscalGroupedReceiptPlan::class);
            $plan = fn () => $planner->build($coverage->inspect($request, collect([$payment])));
            $original = $plan();
            $this->assertSame(7000, $original['lines_total_cents']);
            $this->assertSame(3500, collect($original['lines'])->where('requested_article', 'Mensalidade')->sum('amount_cents'));
            $this->assertSame(2000, collect($original['lines'])->where('kind', 'registration')->where('requested_article', 'Inscrição')->sum('amount_cents'));
            $this->assertSame(1500, collect($original['lines'])->where('requested_article', 'Donativo')->sum('amount_cents'));
            // A stale or inconsistent movement cannot silently become a donation.
            $registration->update(['valor_total' => 25]);
            $changed = $plan();
            $this->assertContains('obligation_allocation_needs_review', $changed['issues']);
            $this->assertNull(collect($changed['lines'])->firstWhere('financial_entry_id', $entry->id)['requested_article']);
            $registration->update(['valor_total' => 20, 'numero_recibo' => 'TEST-EXISTING']);
            $this->assertContains('already_documented_obligation', $plan()['issues']);
            $registration->update(['numero_recibo' => null]);
            $this->assertFalse($plan()['safe_to_issue']);
        }
        if ($surplus) {
            $payment = \App\Models\Payment::query()->findOrFail($paymentId);
            $credit = $payment->credits()->sole();
            $this->assertSame(5.0, (float) $credit->amount);
            $this->assertSame($user->id, $credit->user_id);
            foreach ([$fee, $material] as $invoice) {
                $request = $invoice->fiscalDocumentRequests()->sole();
                $this->assertTrue(app(\App\Services\Financeiro\FiscalCreditReviewGuard::class)->requiresManualReview($request));
                $coverage = app(\App\Services\Financeiro\FiscalPaymentReceiptCoverage::class)->inspect($request, collect([$payment]));
                $this->assertTrue($coverage['balance_verified']);
                $this->assertTrue($coverage['requires_review']);
                $plan = app(\App\Services\Financeiro\FiscalGroupedReceiptPlan::class)->build($coverage);
                $this->assertSame(5500, $plan['total_received_cents']);
                $this->assertSame(5500, $plan['lines_total_cents']);
                $this->assertSame(2000, collect($plan['lines'])->where('requested_article', 'Donativo')->sum('amount_cents'));
                $this->assertFalse($plan['safe_to_issue']);
            }
        }
        $this->assertDatabaseMissing('fiscal_document_requests', ['status' => 'issued']);
        Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingQueued();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('knownPayerEvidenceSources')]
    public function test_monthly_overpayments_create_one_scoped_credit_and_keep_fiscal_review(bool $document): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 12:00:00', 'Europe/Lisbon'));
        Http::fake();
        \Illuminate\Support\Facades\Mail::fake();
        config([
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => true,
            'payment_evidence.auto_known_payer_enabled' => true,
            'payment_evidence.documents_enabled' => true,
            'payment_evidence.auto_document_reconcile_enabled' => true,
            'payment_evidence.auto_document_known_payer_enabled' => true,
            'payment_evidence.auto_document_credit_enabled' => $document,
            'payment_evidence.beneficiary_iban' => 'PT50'.str_repeat('1', 21),
        ]);
        $actor = \App\Models\User::factory()->create();
        $center = \App\Models\CostCenter::query()->create(['codigo' => 'CC-CREDIT', 'nome' => 'Teste', 'tipo' => 'departamento', 'ativo' => true]);
        $service = app(\App\Services\Financeiro\Gmail\KnownPayerPaymentEvidenceSettlement::class);
        $guard = app(\App\Services\Financeiro\FiscalCreditReviewGuard::class);
        $creditService = app(\App\Services\Financeiro\AccountCreditService::class);

        foreach ([false, true] as $familyPayment) {
            $first = \App\Models\User::factory()->create(['name' => 'Atleta Primeiro']);
            $second = $familyPayment ? \App\Models\User::factory()->create(['name' => 'Atleta Segundo']) : null;
            $family = null;
            if ($familyPayment) {
                $family = \App\Models\Familia::query()->create([
                    'nome' => 'Familia Teste', 'responsavel_user_id' => $first->id, 'ativo' => true,
                ]);
                $family->members()->attach($first->id, ['papel_na_familia' => 'responsavel']);
                $family->members()->attach($second->id, ['papel_na_familia' => 'educando']);
            }
            $invoices = [];
            foreach (array_filter([$first, $second]) as $user) {
                \App\Models\DadosPessoais::query()->create([
                    'user_id' => $user->id, 'nome_completo' => $user->name,
                    'nif' => '123456789', 'morada' => 'Rua Teste', 'codigo_postal' => '1000-100', 'localidade' => 'Lisboa',
                ]);
                $invoice = \App\Models\Invoice::query()->create([
                    'user_id' => $user->id, 'data_fatura' => '2026-12-01', 'data_emissao' => '2026-12-01',
                    'data_vencimento' => '2026-12-16', 'mes' => '2026-12', 'valor_total' => 35,
                    'estado_pagamento' => 'pendente', 'centro_custo_id' => $center->id, 'tipo' => 'mensalidade', 'oculta' => false,
                ]);
                \App\Models\InvoiceItem::query()->create([
                    'fatura_id' => $invoice->id, 'descricao' => 'Mensalidade', 'quantidade' => 1,
                    'valor_unitario' => 35, 'imposto_percentual' => 0, 'total_linha' => 35, 'centro_custo_id' => $center->id,
                ]);
                $invoices[] = $invoice;
            }
            $amount = $familyPayment ? 75 : 40;
            $bank = BankStatement::query()->create([
                'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-16',
                'descricao' => $familyPayment ? 'TRF CR INTRAB 14 DE ORDENANTE FAMILIAR' : 'TRF CR INTRAB 14 DE PAGADOR INDIVIDUAL',
                'valor' => $amount, 'valor_por_conciliar' => $amount,
                'valor_conciliado' => 0, 'conciliado' => false,
            ]);
            $proof = ['date' => '2026-12-16', 'reference' => $familyPayment ? 'MENSALIDADES' : 'MENSALIDADE', 'amount_cents' => $amount * 100];
            $evidence = PaymentEmailEvidence::query()->create([
                'mailbox' => 'club@example.test', 'provider_id' => 'credit-'.$amount, 'received_at' => now(),
                ...$this->proofValues($proof, $document),
                'status' => 'waiting_statement',
            ]);
            app(\App\Services\Financeiro\ReconciliationAliasService::class)
                ->learnFromConfirmedReconciliation($bank, $first->id, $family?->id, $actor->id);
            app(PaymentEvidenceBankMatcher::class)->recheck();
            app(\App\Services\Financeiro\Gmail\PaymentEvidenceSuggestionBridge::class)->prepare();
            $this->assertTrue($bank->suggestions()->where('status', 'suggested')->where('unallocated_amount', '>', 0)->exists());

            $otherObligation = \App\Models\Invoice::query()->create([
                'user_id' => $first->id, 'data_fatura' => '2026-12-01', 'data_emissao' => '2026-12-01',
                'data_vencimento' => '2026-12-16', 'valor_total' => 5, 'estado_pagamento' => 'pendente',
                'centro_custo_id' => $center->id, 'tipo' => 'inscricao', 'oculta' => false,
            ]);
            $this->assertSame(0, $service->reconcile()); // the residual might belong to another obligation
            $otherObligation->update(['oculta' => true]);
            if ($document) {
                config(['payment_evidence.auto_document_credit_enabled' => false]);
                config(['payment_evidence.auto_document_mixed_enabled' => true]);
                $this->assertSame(0, $service->reconcile()); // mixed opt-in cannot authorise a credit
                config(['payment_evidence.auto_document_credit_enabled' => true]);
            }

            $this->assertSame(1, $service->reconcile());
            $this->assertSame(0, $service->reconcile());
            $paymentId = $evidence->fresh()->settled_payment_id;
            $payment = \App\Models\Payment::query()->findOrFail($paymentId);
            $credit = $payment->credits()->sole();
            $this->assertSame(5.0, (float) $credit->amount);
            $this->assertSame(5.0, (float) $credit->remaining_amount);
            $this->assertSame($familyPayment ? null : $first->id, $credit->user_id);
            $this->assertSame($family?->id, $credit->family_id);
            $this->assertSame(\App\Models\AccountCredit::STATUS_AVAILABLE, $credit->status);
            $this->assertSame(0.0, (float) $payment->unallocated_amount);
            $this->assertSame('reconciled', $evidence->fresh()->status);
            $this->assertTrue($bank->fresh()->conciliado);
            foreach ($invoices as $invoice) {
                $this->assertSame('pago', $invoice->fresh()->estado_pagamento);
                $request = $invoice->fiscalDocumentRequests()->sole();
                $this->assertTrue($guard->requiresManualReview($request));
            }

            // Credit belongs to the whole family, so it can be used by the
            // other athlete on a future fee without releasing the original receipt.
            $nextInvoice = \App\Models\Invoice::query()->create([
                'user_id' => ($second ?? $first)->id, 'data_fatura' => '2027-01-01', 'data_emissao' => '2027-01-01',
                'data_vencimento' => '2027-01-16', 'mes' => '2027-01', 'valor_total' => 35,
                'valor_pago' => 0, 'valor_em_aberto' => 35, 'estado_pagamento' => 'pendente',
                'centro_custo_id' => $center->id, 'tipo' => 'mensalidade', 'oculta' => false,
            ]);
            $creditService->applyToInvoice($credit, $nextInvoice, 5);
            $this->assertSame(0.0, (float) $credit->fresh()->remaining_amount);
            $firstRequest = $invoices[0]->fiscalDocumentRequests()->sole();
            $this->assertTrue($guard->requiresManualReview($firstRequest));
            $approval = app(\App\Services\Financeiro\FiscalCreditApprovalService::class);
            $preview = $approval->preview($firstRequest);
            $this->assertCount(count($invoices), $preview['documents']);
            $this->assertSame(500, $preview['credit_cents']);
            $approval->approve($firstRequest, $actor->id, $preview['token']);
            foreach ($invoices as $invoice) {
                $this->assertFalse($guard->requiresManualReview($invoice->fiscalDocumentRequests()->sole()));
            }
        }
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('account_credits', 2);
        $this->assertDatabaseMissing('fiscal_document_requests', ['status' => 'issued']);
        Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingQueued();
    }

    public function test_manual_settlement_closes_existing_evidence_without_replaying_finance(): void
    {
        config([
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
            'payment_evidence.gmail_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => false,
        ]);
        Http::preventStrayRequests();
        \Illuminate\Support\Facades\Mail::fake();
        $user = \App\Models\User::factory()->create();
        $center = \App\Models\CostCenter::query()->create(['codigo' => 'CC-LINK', 'nome' => 'Teste', 'tipo' => 'departamento', 'ativo' => true]);
        $invoices = [];
        foreach (['2026-11', '2026-12'] as $month) {
            $invoice = \App\Models\Invoice::query()->create([
                'user_id' => $user->id, 'data_fatura' => $month.'-01', 'data_emissao' => $month.'-01',
                'data_vencimento' => $month.'-08', 'mes' => $month, 'valor_total' => 35,
                'estado_pagamento' => 'pendente', 'centro_custo_id' => $center->id, 'tipo' => 'mensalidade', 'oculta' => false,
            ]);
            \App\Models\InvoiceItem::query()->create([
                'fatura_id' => $invoice->id, 'descricao' => 'Mensalidade', 'quantidade' => 1,
                'valor_unitario' => 35, 'imposto_percentual' => 0, 'total_linha' => 35, 'centro_custo_id' => $center->id,
            ]);
            $invoices[] = $invoice;
        }
        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-18',
            'descricao' => 'TRANSFERENCIA', 'referencia' => 'REF-LINK-90812',
            'valor' => 70, 'valor_por_conciliar' => 70, 'valor_conciliado' => 0,
            'conciliado' => false, 'conciliacao_status' => 'unreconciled',
        ]);
        $proof = ['date' => '2026-12-16', 'reference' => 'REF-LINK-90812', 'amount_cents' => 7000];
        $evidence = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'link1', 'received_at' => now(),
            'proof' => $proof, 'proof_fingerprint' => hash('sha256', json_encode($proof)),
            'status' => 'review_allocation',
        ]);
        $matcher = app(PaymentEvidenceBankMatcher::class);
        $settlement = app(\App\Services\Financeiro\FinancialSettlementService::class);
        $options = ['bank_statement_id' => $bank->id, 'method' => 'transferencia', 'user_id' => $user->id, 'create_credit' => false];
        $settlement->settleMixedAllocations($bank, [['invoice_id' => $invoices[0]->id, 'amount' => 35]], $options);
        $matcher->recheck();
        $this->assertSame('review_allocation', $evidence->fresh()->status);
        $this->assertNull($evidence->fresh()->settled_payment_id);
        $payment = $settlement->settleMixedAllocations($bank->fresh(), [['invoice_id' => $invoices[1]->id, 'amount' => 35]], $options);
        $before = DB::table('fiscal_document_requests')->count();
        $matcher->recheck();
        $matcher->recheck();
        $this->assertSame('reconciled', $evidence->fresh()->status);
        $this->assertSame('existing_payment_linked', $evidence->fresh()->reason);
        $this->assertSame($payment->id, $evidence->fresh()->settled_payment_id);
        $this->assertSame($bank->id, $evidence->fresh()->candidate_bank_statement_id);
        $this->assertSame(0, app(PaymentEvidenceOverview::class)->read()['open_count']);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 2);
        $this->assertDatabaseCount('fiscal_document_requests', $before);
        // A second claim for the same payment must never acquire its link.
        $otherProof = ['date' => '2026-12-17', 'reference' => 'REF-LINK-90812', 'amount_cents' => 7000];
        $other = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'link-other', 'received_at' => now(),
            'proof' => $otherProof, 'proof_fingerprint' => hash('sha256', json_encode($otherProof)),
            'status' => 'waiting_statement',
        ]);
        $amountOnlyProof = ['date' => '2026-12-16', 'reference' => 'TRANSFERENCIA', 'amount_cents' => 7000];
        $amountOnly = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'link-amount-only', 'received_at' => now(),
            'proof' => $amountOnlyProof, 'proof_fingerprint' => hash('sha256', json_encode($amountOnlyProof)),
            'status' => 'waiting_statement',
        ]);
        $matcher->recheck();
        $this->assertNull($other->fresh()->settled_payment_id);
        $this->assertNull($amountOnly->fresh()->settled_payment_id);
        $this->assertSame('review_bank', $other->fresh()->status);
        $this->assertSame('review_bank', $amountOnly->fresh()->status);
        $this->assertDatabaseCount('fiscal_document_requests', $before);
        $this->assertDatabaseMissing('fiscal_document_requests', ['status' => 'issued']);
        app(\App\Services\Financeiro\BankReconciliationService::class)->unreconcile($bank->fresh());
        $matcher->recheck();
        $this->assertSame('review_allocation', $evidence->fresh()->status);
        $this->assertSame('payment_reversed_manual_review', $evidence->fresh()->reason);
        $this->assertSame($payment->id, $evidence->fresh()->settled_payment_id);
        $this->assertSame('review_bank', $other->fresh()->status);
        $this->assertSame('duplicate_claim', $other->fresh()->reason);
        $this->assertNull($other->fresh()->settled_payment_id);
        Http::assertNothingSent();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_reconciled_bank_flag_without_payment_is_not_enough_to_close_evidence(): void
    {
        config(['payment_evidence.statement_account' => 'TEST_ACCOUNT']);
        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-16',
            'descricao' => 'TRANSFERENCIA', 'referencia' => 'REF-ONLY-FLAG',
            'valor' => 35, 'valor_por_conciliar' => 0, 'valor_conciliado' => 35,
            'conciliado' => true, 'conciliacao_status' => 'reconciled',
        ]);
        $proof = ['date' => '2026-12-16', 'reference' => 'REF-ONLY-FLAG', 'amount_cents' => 3500];
        $evidence = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'flag1', 'received_at' => now(),
            'proof' => $proof, 'proof_fingerprint' => hash('sha256', json_encode($proof)),
            'status' => 'waiting_statement',
        ]);
        app(PaymentEvidenceBankMatcher::class)->recheck();
        $this->assertSame('review_bank', $evidence->fresh()->status);
        $this->assertSame('already_or_partially_allocated', $evidence->fresh()->reason);
        $this->assertSame($bank->id, $evidence->fresh()->candidate_bank_statement_id);
        $this->assertNull($evidence->fresh()->settled_payment_id);
        $this->assertDatabaseCount('payments', 0);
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
