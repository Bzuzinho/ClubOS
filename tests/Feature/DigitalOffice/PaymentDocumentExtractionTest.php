<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\PaymentEmailEvidence;
use App\Services\Financeiro\Gmail\CompletedTransferDocument;
use App\Services\Financeiro\Gmail\PaymentDocumentTextExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PaymentDocumentExtractionTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    private function notice(string $iban, string $state = 'Executada'): string
    {
        return "Detalhe Transferência\nOperação       Transferência IBAN\nDescrição       REF-TEST-90812\nIBAN Ordenante       PT50".str_repeat('2', 21)."\nBeneficiário       Clube Teste\nIBAN      $iban\nMontante       35,00 EUR\nData Transferência       16-12-2026\nSituação       $state";
    }

    public function test_parser_requires_completed_state_exact_destination_and_unambiguous_amount(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18', 'Europe/Lisbon'));
        $parser = app(CompletedTransferDocument::class);
        $iban = 'PT50'.str_repeat('1', 21);
        $proof = $parser->extract($this->notice($iban), $iban);
        $this->assertSame(['date' => '2026-12-16', 'amount_cents' => 3500, 'reference' => 'REF-TEST-90812'], $proof);
        $this->assertNull($parser->extract($this->notice($iban, 'Aceite'), $iban));
        $this->assertNull($parser->extract($this->notice($iban, 'Agendada'), $iban));
        $this->assertNull($parser->extract($this->notice($iban), 'PT50'.str_repeat('3', 21)));
        $this->assertNull($parser->extract($this->notice($iban)."\nMontante       30,00 EUR", $iban));
        $second = "Transferência imediata    Sim\nIBAN destino    $iban\nMontante    35,00 EUR\nDescritivo    REF-TEST-90812\nData de criação    16-12-2026 10:00\nEstado    Concluída";
        $this->assertSame($proof, $parser->extract($second, $iban));
    }

    public function test_single_document_is_downloaded_and_stored_as_review_only_evidence(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18', 'Europe/Lisbon'));
        $iban = 'PT50'.str_repeat('1', 21);
        config([
            'payment_evidence.gmail_enabled' => true, 'payment_evidence.documents_enabled' => true,
            'payment_evidence.auto_reconcile_enabled' => false, 'payment_evidence.mailbox' => 'club@example.test',
            'payment_evidence.client_id' => 'test', 'payment_evidence.client_secret' => 'test',
            'payment_evidence.refresh_token' => 'test', 'payment_evidence.beneficiary_iban' => $iban,
        ]);
        $pdf = '%PDF-synthetic';
        $extractor = $this->mock(PaymentDocumentTextExtractor::class);
        $extractor->shouldReceive('available')->twice()->andReturn(true);
        $extractor->shouldReceive('extract')->once()->with('application/pdf', $pdf)->andReturn($this->notice($iban));

        Http::preventStrayRequests();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'fake']),
            self::API.'/profile' => Http::response(['emailAddress' => 'club@example.test']),
            self::API.'/messages?*' => Http::response(['messages' => [['id' => 'doc1']]]),
            self::API.'/messages/doc1?format=full' => Http::response([
                'id' => 'doc1', 'internalDate' => (string) now()->getTimestampMs(), 'sizeEstimate' => 100,
                'payload' => ['mimeType' => 'multipart/mixed', 'parts' => [
                    ['mimeType' => 'application/pdf', 'filename' => 'proof.pdf', 'body' => ['attachmentId' => 'attachment1', 'size' => strlen($pdf)]],
                ]],
            ]),
            self::API.'/messages/doc1?format=raw' => Http::response(['raw' => base64_encode('SYNTHETIC MIME')]),
            self::API.'/messages/doc1/attachments/attachment1' => Http::response(['data' => base64_encode($pdf)]),
        ]);
        $this->artisan('finance:receive-payment-evidence')->assertSuccessful();
        $this->artisan('finance:receive-payment-evidence')->assertSuccessful();
        $item = PaymentEmailEvidence::query()->sole();
        $this->assertSame('attachment', $item->proof['source']);
        $this->assertSame(hash('sha256', $iban), $item->proof['document_beneficiary_sha256']);
        $this->assertSame(hash('sha256', json_encode(['date' => '2026-12-16', 'amount_cents' => 3500, 'reference' => 'REF-TEST-90812'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), $item->proof_fingerprint);
        $this->assertSame('waiting_statement', $item->status);
        $this->assertSame(3500, $item->proof['amount_cents']);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('bank_statements', 0);
        $this->assertDatabaseCount('fiscal_document_requests', 0);

        // Even when auto-reconcile is enabled later, attachments require human validation.
        $item->update(['status' => 'bank_candidate']);
        config(['payment_evidence.auto_reconcile_enabled' => true]);
        $this->assertSame(0, app(\App\Services\Financeiro\Gmail\ExactPaymentEvidenceSettlement::class)->reconcile());
        $this->assertSame('document_extraction_requires_review', $item->fresh()->reason);
    }

    public function test_sandbox_unavailable_stops_before_contacting_gmail(): void
    {
        config(['payment_evidence.gmail_enabled' => true, 'payment_evidence.documents_enabled' => true]);
        $this->mock(PaymentDocumentTextExtractor::class)->shouldReceive('available')->once()->andReturn(false);
        Http::preventStrayRequests();
        $this->artisan('finance:receive-payment-evidence')->assertFailed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('payment_email_evidence', 0);
    }
}
