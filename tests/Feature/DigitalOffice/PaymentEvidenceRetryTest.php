<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\BankStatement;
use App\Models\PaymentEmailEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PaymentEvidenceRetryTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    public function test_retry_updates_existing_unparsed_evidence_without_duplicate_or_financial_writes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18', 'Europe/Lisbon'));
        $iban = 'PT50'.str_repeat('1', 21);
        config([
            'payment_evidence.gmail_enabled' => true, 'payment_evidence.documents_enabled' => false,
            'payment_evidence.auto_reconcile_enabled' => true, 'payment_evidence.mailbox' => 'club@example.test',
            'payment_evidence.client_id' => 'test', 'payment_evidence.client_secret' => 'test',
            'payment_evidence.refresh_token' => 'test', 'payment_evidence.beneficiary_iban' => $iban,
            'payment_evidence.statement_account' => 'TEST_ACCOUNT',
        ]);
        $old = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'old1', 'received_at' => now()->subDay(),
            'status' => 'review_extraction', 'reason' => 'unsupported_proof_format',
            'raw_message' => base64_encode('ORIGINAL'),
            'raw_sha256' => hash('sha256', 'ORIGINAL'),
        ]);
        $scheduled = PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'old2', 'received_at' => now()->subDay(),
            'status' => 'review_extraction', 'reason' => 'unsupported_proof_format',
        ]);
        $bank = BankStatement::query()->create([
            'conta' => 'TEST_ACCOUNT', 'data_movimento' => '2026-12-16',
            'descricao' => 'REF-TEST-90812', 'valor' => 35, 'valor_por_conciliar' => 35,
        ]);
        $notice = "*Transferência efetuada*\nA seguinte transferência foi efetuada em 16-12-2026.\n*Conta Destino:* $iban\n*Descritivo:* REF-TEST-90812\n*Valor:* 35,00";
        $payload = fn (string $id, string $subject): array => [
            'id' => $id, 'internalDate' => (string) now()->getTimestampMs(), 'sizeEstimate' => 100,
            'payload' => ['mimeType' => 'text/plain', 'headers' => [['name' => 'Subject', 'value' => $subject]], 'body' => ['data' => base64_encode($notice)]],
        ];
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake']),
            self::API.'/profile' => Http::response(['emailAddress' => 'club@example.test']),
            self::API.'/messages/old1?format=full' => Http::response($payload('old1', 'Aviso de transferência')),
            self::API.'/messages/old2?format=full' => Http::response($payload('old2', 'Agendamento transferência')),
        ]);

        $this->artisan('finance:receive-payment-evidence', ['--retry-unparsed' => true])
            ->expectsOutput('Evidências reprocessadas: 2')->assertSuccessful();
        $this->assertDatabaseCount('payment_email_evidence', 2);
        $this->assertSame('bank_candidate', $old->fresh()->status);
        $this->assertSame($bank->id, $old->fresh()->candidate_bank_statement_id);
        $this->assertSame(base64_encode('ORIGINAL'), $old->fresh()->raw_message);
        $this->assertSame($old->created_at->toIso8601String(), $old->fresh()->created_at->toIso8601String());
        $this->assertSame('scheduled_not_payment', $scheduled->fresh()->reason);
        $this->assertNull($scheduled->fresh()->proof);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('fiscal_document_requests', 0);
        Http::assertSentCount(4);
    }

    public function test_invalid_beneficiary_cannot_ingest_mail(): void
    {
        config([
            'payment_evidence.gmail_enabled' => true, 'payment_evidence.documents_enabled' => false,
            'payment_evidence.mailbox' => 'club@example.test', 'payment_evidence.client_id' => 'test',
            'payment_evidence.client_secret' => 'test', 'payment_evidence.refresh_token' => 'test',
            'payment_evidence.beneficiary_iban' => '',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake']),
            self::API.'/profile' => Http::response(['emailAddress' => 'club@example.test']),
        ]);
        $this->artisan('finance:receive-payment-evidence')->assertFailed();
        $this->assertDatabaseCount('payment_email_evidence', 0);
        Http::assertSentCount(2);
    }
}
