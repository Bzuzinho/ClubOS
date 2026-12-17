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
