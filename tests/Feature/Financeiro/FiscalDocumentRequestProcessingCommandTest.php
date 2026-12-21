<?php

declare(strict_types=1);

namespace Tests\Feature\Financeiro;

use App\Models\DadosPessoais;
use App\Models\FiscalDocumentRequest;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Services\Financeiro\FiscalProvider\FiscalDocumentProviderAdapter;
use App\Services\Financeiro\FiscalProvider\FiscalDocumentProviderResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class FiscalDocumentRequestProcessingCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['fiscal.operation_mode' => 'provider_api']);
        Carbon::setTestNow(Carbon::parse('2026-07-17 12:00:00'));
        FakeFiscalProviderAdapter::$result = FiscalDocumentProviderResult::success(
            externalDocumentNumber: 'WT-REC-1',
            externalDocumentId: 'wt-doc-1',
            issuedAt: '2026-07-17 12:00:00',
            rawResponse: ['ok' => true],
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_default_without_apply_is_dry_run_and_does_not_change_database(): void
    {
        [, , , $request] = $this->paidPendingChain();
        $before = $this->snapshot();

        $payload = $this->jsonPayload(['--fiscal-request' => [$request->id]]);

        $this->assertTrue($payload['dry_run']);
        $this->assertFalse($payload['apply']);
        $this->assertSame(1, $payload['summary']['ready_count']);
        $this->assertSame('dry_run_ready', $payload['items'][0]['action']);
        $this->assertFalse($payload['items'][0]['processed']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_explicit_dry_run_does_not_change_database(): void
    {
        [, , , $request] = $this->paidPendingChain();
        $before = $this->snapshot();

        $payload = $this->jsonPayload([
            '--fiscal-request' => [$request->id],
            '--dry-run' => true,
        ]);

        $this->assertTrue($payload['dry_run']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_export_payload_path_writes_ready_payloads_without_database_changes(): void
    {
        [, , , $request] = $this->paidPendingChain();
        $before = $this->snapshot();
        $relativePath = 'storage/app/testing/fiscal-processing-export.json';
        $absolutePath = base_path($relativePath);

        $payload = $this->jsonPayload([
            '--fiscal-request' => [$request->id],
            '--export-payload-path' => $relativePath,
        ]);

        $this->assertSame(1, $payload['summary']['exported_count']);
        $this->assertSame($absolutePath, $payload['export_path']);
        $this->assertFileExists($absolutePath);
        $export = json_decode((string) file_get_contents($absolutePath), true);
        $this->assertSame($request->id, $export['payloads'][0]['references']['fiscal_request_id']);
        $this->assertSame($before, $this->snapshot());
        @unlink($absolutePath);
    }

    public function test_apply_without_confirm_external_issue_aborts_without_changes(): void
    {
        [, , , $request] = $this->paidPendingChain();
        $before = $this->snapshot();

        $exitCode = Artisan::call('finance:process-fiscal-document-requests', [
            '--fiscal-request' => [$request->id],
            '--apply' => true,
            '--json' => true,
        ]);
        $payload = json_decode(trim(Artisan::output()), true);

        $this->assertSame(1, $exitCode);
        $this->assertContains('missing_confirm_external_issue', $payload['items'][0]['blocked_reasons']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_with_blocked_candidate_aborts_without_changes(): void
    {
        [, , , $request] = $this->paidPendingChain(requestOverrides: ['customer_tax_number' => null], withMemberFiscalData: false);
        $before = $this->snapshot();

        $exitCode = Artisan::call('finance:process-fiscal-document-requests', [
            '--fiscal-request' => [$request->id],
            '--apply' => true,
            '--confirm-external-issue' => true,
            '--json' => true,
        ]);
        $payload = json_decode(trim(Artisan::output()), true);

        $this->assertSame(1, $exitCode);
        $this->assertContains('missing_customer_fiscal_identity', $payload['items'][0]['blocked_reasons']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_with_missing_provider_adapter_aborts_without_changes(): void
    {
        [, , , $request] = $this->paidPendingChain();
        $before = $this->snapshot();

        $exitCode = Artisan::call('finance:process-fiscal-document-requests', [
            '--fiscal-request' => [$request->id],
            '--apply' => true,
            '--confirm-external-issue' => true,
            '--json' => true,
        ]);
        $payload = json_decode(trim(Artisan::output()), true);

        $this->assertSame(1, $exitCode);
        $this->assertContains('provider_adapter_not_configured', $payload['items'][0]['blocked_reasons']);
        $this->assertSame('blocked_provider_adapter_not_configured', $payload['items'][0]['action']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_is_fail_closed_in_manual_wintouch_mode_even_with_an_adapter_registered(): void
    {
        config(['fiscal.operation_mode' => 'manual_wintouch']);
        $this->app->instance(FiscalDocumentProviderAdapter::class, new FakeFiscalProviderAdapter());
        [, , , $request] = $this->paidPendingChain();
        $before = $this->snapshot();

        $exitCode = Artisan::call('finance:process-fiscal-document-requests', [
            '--fiscal-request' => [$request->id],
            '--apply' => true,
            '--confirm-external-issue' => true,
            '--json' => true,
        ]);
        $payload = json_decode(trim(Artisan::output()), true);

        $this->assertSame(1, $exitCode);
        $this->assertSame('manual_wintouch', $payload['operation_mode']);
        $this->assertContains('automated_provider_mode_disabled', $payload['items'][0]['blocked_reasons']);
        $this->assertSame('blocked_automated_provider_mode_disabled', $payload['items'][0]['action']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_credit_and_undistributed_amount_require_manual_review_even_after_credit_is_spent(): void
    {
        [$invoice, $payment, , $request] = $this->paidPendingChain(amount: 30);
        $payment->update(['amount' => 35, 'unallocated_amount' => 5]);
        $provider = \Mockery::mock(FiscalDocumentProviderAdapter::class);
        $provider->allows('provider')->andReturn(FiscalDocumentRequest::PROVIDER_WINTOUCH);
        $provider->shouldNotReceive('issueReceipt');
        $this->app->instance(FiscalDocumentProviderAdapter::class, $provider);

        $guard = app(\App\Services\Financeiro\FiscalCreditReviewGuard::class);
        $this->assertTrue($guard->requiresManualReview($request));
        $credit = app(\App\Services\Financeiro\AccountCreditService::class)->createFromPaymentOverpayment($payment);
        $this->assertSame(5.0, (float) $credit->amount);
        $this->assertSame(0.0, (float) $payment->fresh()->unallocated_amount);
        $this->assertTrue($guard->requiresManualReview($request));
        $credit->update(['remaining_amount' => 0, 'status' => \App\Models\AccountCredit::STATUS_USED]);

        $exitCode = Artisan::call('finance:process-fiscal-document-requests', [
            '--fiscal-request' => [$request->id],
            '--apply' => true,
            '--confirm-external-issue' => true,
            '--json' => true,
        ]);
        $payload = json_decode(trim(Artisan::output()), true);
        $this->assertSame(1, $exitCode);
        $this->assertContains(\App\Services\Financeiro\FiscalCreditReviewGuard::REASON, $payload['items'][0]['blocked_reasons']);
        $this->assertSame(FiscalDocumentRequest::STATUS_PENDING, $request->fresh()->status);
        $this->assertNull($invoice->fresh()->numero_recibo);
    }

    public function test_credit_guard_is_rechecked_after_preflight_before_provider_dispatch(): void
    {
        [, $payment, , $request] = $this->paidPendingChain(amount: 30);
        $provider = \Mockery::mock(FiscalDocumentProviderAdapter::class);
        $provider->shouldReceive('provider')->andReturnUsing(function () use ($payment): string {
            $payment->update(['amount' => 35, 'unallocated_amount' => 5]);

            return FiscalDocumentRequest::PROVIDER_WINTOUCH;
        });
        $provider->shouldNotReceive('issueReceipt');
        $this->app->instance(FiscalDocumentProviderAdapter::class, $provider);

        $exitCode = Artisan::call('finance:process-fiscal-document-requests', [
            '--fiscal-request' => [$request->id],
            '--apply' => true,
            '--confirm-external-issue' => true,
            '--json' => true,
        ]);
        $payload = json_decode(trim(Artisan::output()), true);
        $this->assertSame(1, $exitCode);
        $this->assertSame('blocked_credit_manual_review', $payload['items'][0]['action']);
        $this->assertSame(FiscalDocumentRequest::STATUS_PENDING, $request->fresh()->status);
    }

    public function test_credit_approval_is_explicit_idempotent_and_invalidated_by_changed_documents(): void
    {
        [$invoice, $payment, $request] = $this->creditPendingChain();
        $actor = User::factory()->admin()->create();
        $guard = app(\App\Services\Financeiro\FiscalCreditReviewGuard::class);
        $approval = app(\App\Services\Financeiro\FiscalCreditApprovalService::class);
        $this->assertTrue($guard->requiresManualReview($request));
        $endpoint = route('financeiro.fiscal-document-requests.mark-in-progress', $request);
        $unconfigured = User::factory()->create();
        $this->actingAs($unconfigured)->postJson($endpoint, ['credit_review' => 'preview'])->assertForbidden();
        $this->postJson($endpoint, ['credit_review' => 'approve', 'token' => str_repeat('a', 64)])->assertForbidden();
        $preview = $this->actingAs($actor)->postJson($endpoint, ['credit_review' => 'preview'])
            ->assertOk()->json('data');
        $this->assertSame(3500, $preview['paid_cents']);
        $this->assertSame(3000, $preview['allocated_cents']);
        $this->assertSame(500, $preview['credit_cents']);
        $this->assertCount(1, $preview['documents']);
        $this->assertNull(data_get($payment->fresh()->metadata, 'fiscal_credit_approval'));
        $this->postJson($endpoint, ['credit_review' => 'approve', 'token' => $preview['token']])
            ->assertOk()->assertJsonPath('data.approved', true);
        $saved = data_get($payment->fresh()->metadata, 'fiscal_credit_approval');
        $this->assertSame($actor->id, $saved['approved_by']);
        $approval->approve($request, $actor->id, $preview['token']);
        $this->assertSame($saved, data_get($payment->fresh()->metadata, 'fiscal_credit_approval'));
        $this->assertFalse($guard->requiresManualReview($request->fresh()));
        $this->assertSame(FiscalDocumentRequest::STATUS_PENDING, $request->fresh()->status);

        $wrongBank = \App\Models\BankStatement::query()->create([
            'conta' => 'TEST', 'data_movimento' => '2026-06-11', 'descricao' => 'Outra transferência',
            'valor' => 35, 'conciliado' => false,
        ]);
        $request->update(['bank_statement_id' => $wrongBank->id]);
        $this->assertTrue($guard->requiresManualReview($request->fresh()));
        $this->postJson($endpoint, ['credit_review' => 'preview'])->assertUnprocessable();
        $request->update(['bank_statement_id' => null]);
        $this->assertFalse($guard->requiresManualReview($request->fresh()));

        InvoiceItem::query()->where('fatura_id', $invoice->id)->update(['descricao' => 'Descrição alterada']);
        $this->assertTrue($guard->requiresManualReview($request->fresh()));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $approval->approve($request->fresh(), $actor->id, $preview['token']);
    }

    public function test_approved_credit_cannot_issue_partial_receipt_for_bank_payment(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        [$invoice, , $request] = $this->creditPendingChain();
        $endpoint = route('financeiro.fiscal-document-requests.mark-in-progress', $request);
        $this->actingAs(User::factory()->create())->postJson($endpoint, ['payment_receipt_preview' => true])->assertForbidden();
        $operator = User::factory()->admin()->create();
        $preview = $this->actingAs($operator)->postJson($endpoint, ['payment_receipt_preview' => true])
            ->assertOk()->assertJsonPath('data.total_received_cents', 3500)
            ->assertJsonPath('data.lines_total_cents', 3500)
            ->assertJsonPath('data.safe_to_issue', false)->json('data');
        $creditLine = collect($preview['lines'])->firstWhere('kind', 'credit');
        $this->assertSame(500, $creditLine['amount_cents']);
        $this->assertSame('Donativo', $creditLine['requested_article']);
        $this->assertTrue($creditLine['classification_needs_confirmation']);
        $credit = \App\Models\AccountCredit::query()->findOrFail($creditLine['credit_id']);
        $credit->update(['status' => \App\Models\AccountCredit::STATUS_USED, 'remaining_amount' => 0]);
        $this->assertSame($preview, $this->postJson($endpoint, ['payment_receipt_preview' => true])->assertOk()->json('data'));
        $this->assertSame('pending', $request->fresh()->status);

        $approval = app(\App\Services\Financeiro\FiscalCreditApprovalService::class);
        $approval->approve($request, User::factory()->admin()->create()->id, $approval->preview($request)['token']);
        config(['fiscal.auto_approved_credit_enabled' => true, 'fiscal.auto_exact_bank_receipt_enabled' => true]);
        $adapter = new FakeIdempotentFiscalProviderAdapter([FakeFiscalProviderAdapter::$result]);
        $this->app->instance(FiscalDocumentProviderAdapter::class, $adapter);
        $processor = app(\App\Services\Financeiro\FiscalDocumentRequestProcessingService::class);
        $this->assertSame(0, $processor->dispatchApprovedRequests());
        $processor->continueApprovedRequest($request->id);
        $exit = Artisan::call('finance:process-fiscal-document-requests', [
            '--fiscal-request' => [$request->id], '--apply' => true, '--confirm-external-issue' => true, '--json' => true,
        ]);
        $this->assertSame(1, $exit);
        $payload = json_decode(trim(Artisan::output()), true);
        $this->assertContains(\App\Services\Financeiro\FiscalPaymentReceiptCoverage::REASON, $payload['items'][0]['blocked_reasons']);
        $this->assertSame(3500, $payload['items'][0]['payment_receipt_coverage']['payment_total_cents']);
        $this->assertSame(500, $payload['items'][0]['payment_receipt_coverage']['credit_cents']);
        $this->assertSame(500, $payload['items'][0]['payment_receipt_coverage']['difference_cents']);
        $this->assertCount(0, $adapter->keys);
        $this->assertNull($invoice->fresh()->numero_recibo);
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_exact_bank_payment_continues_in_background_only_with_idempotent_adapter_and_opt_in(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Mail::fake();
        [$invoice, , $request] = $this->exactBankPendingChain();
        $processor = app(\App\Services\Financeiro\FiscalDocumentRequestProcessingService::class);
        $adapter = new FakeIdempotentFiscalProviderAdapter([
            FiscalDocumentProviderResult::failure('temporary', retryable: true),
            FakeFiscalProviderAdapter::$result,
        ]);
        $this->app->instance(FiscalDocumentProviderAdapter::class, $adapter);
        config(['fiscal.auto_exact_bank_receipt_enabled' => false]);
        $this->assertSame(0, $processor->dispatchApprovedRequests());
        $processor->continueApprovedRequest($request->id);
        config(['fiscal.auto_exact_bank_receipt_enabled' => true, 'fiscal.operation_mode' => 'manual_wintouch']);
        $processor->continueApprovedRequest($request->id);
        $this->assertSame(0, $processor->dispatchApprovedRequests());
        config(['fiscal.operation_mode' => 'provider_api']);
        $this->app->instance(FiscalDocumentProviderAdapter::class, new FakeFiscalProviderAdapter());
        $this->assertSame(0, $processor->dispatchApprovedRequests());
        $processor->continueApprovedRequest($request->id);
        $this->assertSame(FiscalDocumentRequest::STATUS_PENDING, $request->fresh()->status);
        $this->app->instance(FiscalDocumentProviderAdapter::class, $adapter);

        $this->assertSame(1, $processor->dispatchApprovedRequests());
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\Financeiro\ContinueApprovedFiscalRequest::class,
            fn ($job) => $job->requestId === $request->id);
        $job = new \App\Jobs\Financeiro\ContinueApprovedFiscalRequest($request->id);
        $job->handle($processor);
        $this->assertSame('retrying', data_get($request->fresh()->metadata, 'automatic_issue.state'));
        $this->assertSame(FiscalDocumentRequest::STATUS_PENDING, $request->fresh()->status);
        $job->handle($processor);
        $this->assertCount(1, $adapter->keys);

        Carbon::setTestNow(now()->addMinutes(6));
        $job->handle($processor);
        $job->handle($processor);
        $this->assertSame(['clubos-fiscal-'.$request->id, 'clubos-fiscal-'.$request->id], $adapter->keys);
        $this->assertSame(FiscalDocumentRequest::STATUS_ISSUED, $request->fresh()->status);
        $this->assertSame('WT-REC-1', $invoice->fresh()->numero_recibo);
        $this->assertSame('completed', data_get($request->fresh()->metadata, 'automatic_issue.state'));
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_exact_bank_receipt_rejects_conflicting_email_proof(): void
    {
        [, $payment, $request] = $this->exactBankPendingChain();
        $evidence = \App\Models\PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'different-proof-amount',
            'subject' => 'Comprovativo', 'received_at' => now(), 'status' => 'reconciled',
            'settled_payment_id' => $payment->id, 'candidate_bank_statement_id' => $payment->bank_statement_id,
            'proof' => ['amount_cents' => 3500],
        ]);
        $payment->update(['metadata' => ['payment_email_evidence_id' => $evidence->id]]);
        config(['fiscal.auto_exact_bank_receipt_enabled' => true]);
        $adapter = new FakeIdempotentFiscalProviderAdapter([FakeFiscalProviderAdapter::$result]);
        $this->app->instance(FiscalDocumentProviderAdapter::class, $adapter);
        $processor = app(\App\Services\Financeiro\FiscalDocumentRequestProcessingService::class);
        $this->assertSame(0, $processor->dispatchApprovedRequests());
        $processor->continueApprovedRequest($request->id);
        $this->assertCount(0, $adapter->keys);
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_automatic_issue_exhaustion_stops_after_three_attempts_and_leaves_existing_fiscal_exception(): void
    {
        [, , $request] = $this->exactBankPendingChain();
        config(['fiscal.auto_exact_bank_receipt_enabled' => true]);
        $adapter = new FakeIdempotentFiscalProviderAdapter(array_fill(0, 3,
            FiscalDocumentProviderResult::failure('temporary', retryable: true)));
        $this->app->instance(FiscalDocumentProviderAdapter::class, $adapter);
        $processor = app(\App\Services\Financeiro\FiscalDocumentRequestProcessingService::class);
        for ($i = 0; $i < 4; $i++) {
            $processor->continueApprovedRequest($request->id);
            Carbon::setTestNow(now()->addMinutes(11));
        }
        $this->assertCount(3, $adapter->keys);
        $this->assertCount(1, array_unique($adapter->keys));
        $this->assertSame(FiscalDocumentRequest::STATUS_API_ERROR, $request->fresh()->status);
        $this->assertSame('needs_review', data_get($request->fresh()->metadata, 'automatic_issue.state'));
        $this->assertNull($request->fresh()->external_document_number);
        $this->assertSame(0, $processor->dispatchApprovedRequests());
    }

    public function test_issued_receipt_archive_retries_without_issuing_and_links_private_original_once(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Bus::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Mail::fake();
        [$invoice, $payment, $request] = $this->exactBankPendingChain();
        config(['fiscal.auto_exact_bank_receipt_enabled' => true]);
        $this->app->instance(FiscalDocumentProviderAdapter::class, new FakeIdempotentFiscalProviderAdapter([FakeFiscalProviderAdapter::$result]));
        app(\App\Services\Financeiro\FiscalDocumentRequestProcessingService::class)->continueApprovedRequest($request->id);
        $this->assertSame(FiscalDocumentRequest::STATUS_ISSUED, $request->fresh()->status);

        $pdf = app(\App\Services\Financeiro\Wintouch\ReceiptTrial::class)->sample(30);
        $artifact = new \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact(
            'wt-doc-1', 'WT-REC-1', '2026-07-17', 3000, '123456789', $pdf,
        );
        $adapter = new FakeReceiptArtifactAdapter($artifact, 1);
        $this->app->instance(FiscalDocumentProviderAdapter::class, $adapter);
        $archive = app(\App\Services\Financeiro\FiscalReceiptArchiveContinuation::class);
        config(['fiscal.auto_archive_enabled' => false]);
        $this->assertSame(0, $archive->dispatch());
        $archive->archive($request->id);
        $this->assertSame(0, $adapter->downloads);
        config(['fiscal.auto_archive_enabled' => true]);
        $this->assertSame(1, $archive->dispatch());
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\Financeiro\ArchiveIssuedFiscalReceipt::class,
            fn ($job) => $job->requestId === $request->id);
        $job = new \App\Jobs\Financeiro\ArchiveIssuedFiscalReceipt($request->id);
        $before = $payment->fresh()->toArray();
        $job->handle($archive);
        $this->assertSame('retrying', data_get($request->fresh()->metadata, 'receipt_archive.state'));
        $this->assertSame(FiscalDocumentRequest::STATUS_ISSUED, $request->fresh()->status);
        $job->handle($archive);
        $this->assertSame(1, $adapter->downloads);

        Carbon::setTestNow(now()->addMinutes(6));
        $job->handle($archive);
        $job->handle($archive);
        $this->assertSame(2, $adapter->downloads);
        $invoice->refresh();
        $item = $invoice->receiptImportItem;
        $this->assertNotNull($item);
        $this->assertSame(\App\Models\ReceiptImportItem::STATUS_IMPORTED, $item->status);
        $this->assertSame('provider_archive', $item->batch->source_type);
        $this->assertSame(hash('sha256', $pdf), $item->file_hash);
        $this->assertSame($item->storage_path, $invoice->recibo_pdf_path);
        $this->assertSame($pdf, \Illuminate\Support\Facades\Storage::disk('local')->get($item->storage_path));
        $this->assertSame('completed', data_get($request->fresh()->metadata, 'receipt_archive.state'));
        $this->assertDatabaseCount('receipt_import_items', 1);
        $this->assertDatabaseCount('receipt_import_batches', 1);
        $this->assertSame($before, $payment->fresh()->toArray());
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_archived_receipt_delivery_uses_existing_queue_and_never_resends(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Bus::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        config(['mail.mailers.smtp' => ['transport' => 'array']]);
        \Illuminate\Support\Facades\Mail::purge('smtp');
        [$invoice, , $request] = $this->exactBankPendingChain();
        config(['fiscal.auto_exact_bank_receipt_enabled' => true]);
        $this->app->instance(FiscalDocumentProviderAdapter::class, new FakeIdempotentFiscalProviderAdapter([FakeFiscalProviderAdapter::$result]));
        app(\App\Services\Financeiro\FiscalDocumentRequestProcessingService::class)->continueApprovedRequest($request->id);
        $pdf = app(\App\Services\Financeiro\Wintouch\ReceiptTrial::class)->sample(30);
        app(\App\Services\Financeiro\ReceiptImportService::class)->archiveIssuedReceipt($request->id,
            new \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact('wt-doc-1', 'WT-REC-1', '2026-07-17', 3000, '123456789', $pdf));
        $request->user->forceFill(['email' => 'atleta@example.test', 'email_utilizador' => null])->save();
        $delivery = app(\App\Services\Financeiro\FiscalReceiptDeliveryService::class);
        config(['fiscal.auto_receipt_delivery_enabled' => false]);
        $this->assertSame(0, $delivery->dispatch());
        config(['fiscal.auto_receipt_delivery_enabled' => true]);
        $this->assertSame(0, $delivery->dispatch());
        $this->assertSame('needs_contact', data_get($request->fresh()->metadata, 'receipt_delivery.state'));

        $request->user->forceFill(['email' => 'atleta@bscn.pt'])->save();
        $this->assertSame(1, $delivery->dispatch());
        $this->assertSame(0, $delivery->dispatch());
        $campaign = \App\Models\CommunicationCampaign::query()->where('source_type', 'fiscal_receipt')->sole();
        $this->assertSame($request->id, $campaign->source_id);
        $job = new \App\Jobs\ProcessCommunicationCampaignJob($campaign->id);
        $deliveries = app(\App\Services\Communication\CommunicationDeliveryService::class);
        $campaigns = app(\App\Services\Communication\CommunicationCampaignService::class);
        $transport = \Illuminate\Support\Facades\Mail::mailer('smtp')->getSymfonyTransport();
        config(['fiscal.auto_receipt_delivery_enabled' => false]);
        $job->handle($deliveries, $campaigns);
        $this->assertCount(0, $transport->messages());
        config(['fiscal.auto_receipt_delivery_enabled' => true]);

        $path = $invoice->fresh()->recibo_pdf_path;
        \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
        $job->handle($deliveries, $campaigns);
        $this->assertCount(0, $transport->messages());
        $recipient = \App\Models\CommunicationDeliveryRecipient::query()->sole();
        $this->assertNotNull($recipient->next_attempt_at);
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, $pdf);
        Carbon::setTestNow(now()->addMinutes(2));
        $job->handle($deliveries, $campaigns);
        $job->handle($deliveries, $campaigns);
        $this->assertSame('enviada', $campaign->fresh()->status);
        $this->assertCount(1, $transport->messages());
        $message = $transport->messages()->first()->getOriginalMessage();
        $this->assertSame('atleta@bscn.pt', $message->getTo()[0]->getAddress());
        $this->assertSame($pdf, $message->getAttachments()[0]->getBody());
        $this->assertDatabaseCount('communication_delivery_recipients', 1);
        $this->assertDatabaseCount('communication_delivery_attempts', 2);
        $this->assertSame('issued', $request->fresh()->status);
        $this->assertSame('WT-REC-1', $invoice->fresh()->numero_recibo);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_uncertain_smtp_submission_is_not_automatically_repeated(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Bus::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        [$invoice, , $request] = $this->exactBankPendingChain();
        config(['fiscal.auto_exact_bank_receipt_enabled' => true]);
        $this->app->instance(FiscalDocumentProviderAdapter::class, new FakeIdempotentFiscalProviderAdapter([FakeFiscalProviderAdapter::$result]));
        app(\App\Services\Financeiro\FiscalDocumentRequestProcessingService::class)->continueApprovedRequest($request->id);
        $pdf = app(\App\Services\Financeiro\Wintouch\ReceiptTrial::class)->sample(30);
        app(\App\Services\Financeiro\ReceiptImportService::class)->archiveIssuedReceipt($request->id,
            new \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact('wt-doc-1', 'WT-REC-1', '2026-07-17', 3000, '123456789', $pdf));
        $request->user->forceFill(['email' => 'atleta@bscn.pt', 'email_utilizador' => null])->save();
        config(['fiscal.auto_receipt_delivery_enabled' => true]);
        $this->assertSame(1, app(\App\Services\Financeiro\FiscalReceiptDeliveryService::class)->dispatch());
        $campaign = \App\Models\CommunicationCampaign::query()->where('source_type', 'fiscal_receipt')->sole();
        \Illuminate\Support\Facades\Mail::shouldReceive('mailer')->with('smtp')->once()->andThrow(new \RuntimeException('SMTP outcome unknown'));
        $job = new \App\Jobs\ProcessCommunicationCampaignJob($campaign->id);
        $deliveries = app(\App\Services\Communication\CommunicationDeliveryService::class);
        $campaigns = app(\App\Services\Communication\CommunicationCampaignService::class);
        $job->handle($deliveries, $campaigns);
        Carbon::setTestNow(now()->addMinutes(20));
        $job->handle($deliveries, $campaigns);
        $recipient = \App\Models\CommunicationDeliveryRecipient::query()->sole();
        $this->assertSame('failed', $recipient->status);
        $this->assertNull($recipient->next_attempt_at);
        $this->assertSame(1, $recipient->attempt_count);
        $this->assertSame('falhada', $campaign->fresh()->status);
        $this->assertSame('issued', $request->fresh()->status);
    }

    public function test_archive_rejects_mismatched_original_and_preserves_issued_document(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        [$invoice, , $request] = $this->exactBankPendingChain();
        config(['fiscal.auto_exact_bank_receipt_enabled' => true, 'fiscal.auto_archive_enabled' => true]);
        $this->app->instance(FiscalDocumentProviderAdapter::class, new FakeIdempotentFiscalProviderAdapter([FakeFiscalProviderAdapter::$result]));
        app(\App\Services\Financeiro\FiscalDocumentRequestProcessingService::class)->continueApprovedRequest($request->id);
        $this->assertSame(FiscalDocumentRequest::STATUS_ISSUED, $request->fresh()->status);
        $adapter = new FakeReceiptArtifactAdapter(new \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact(
            'wrong-id', 'WT-REC-1', '2026-07-17', 3000, '123456789',
            app(\App\Services\Financeiro\Wintouch\ReceiptTrial::class)->sample(30),
        ));
        $this->app->instance(FiscalDocumentProviderAdapter::class, $adapter);
        $archive = app(\App\Services\Financeiro\FiscalReceiptArchiveContinuation::class);
        $archive->archive($request->id);
        $archive->archive($request->id);
        $this->assertSame(1, $adapter->downloads);
        $this->assertSame('needs_review', data_get($request->fresh()->metadata, 'receipt_archive.state'));
        $this->assertSame(FiscalDocumentRequest::STATUS_ISSUED, $request->fresh()->status);
        $this->assertSame('WT-REC-1', $invoice->fresh()->numero_recibo);
        $this->assertNull($invoice->fresh()->recibo_pdf_path);
        $this->assertDatabaseCount('receipt_import_items', 0);
    }

    private function exactBankPendingChain(): array
    {
        [$invoice, $payment, , $request] = $this->paidPendingChain(amount: 30);
        $bank = \App\Models\BankStatement::query()->create([
            'conta' => 'TEST', 'data_movimento' => '2026-06-10', 'descricao' => 'Transferência mensalidade',
            'valor' => 30, 'conciliado' => true, 'valor_conciliado' => 30,
            'valor_por_conciliar' => 0, 'conciliacao_status' => 'reconciled',
        ]);
        $payment->update(['bank_statement_id' => $bank->id, 'method' => 'transferencia', 'source' => Payment::SOURCE_RECONCILIATION]);

        return [$invoice, $payment, $request];
    }

    private function creditPendingChain(): array
    {
        [$invoice, $payment, , $request] = $this->paidPendingChain(amount: 30);
        $bank = \App\Models\BankStatement::query()->create([
            'conta' => 'TEST', 'data_movimento' => '2026-06-10', 'descricao' => 'Transferência mensalidade',
            'valor' => 35, 'conciliado' => true, 'valor_conciliado' => 35,
            'valor_por_conciliar' => 0, 'conciliacao_status' => 'reconciled',
        ]);
        $payment->update(['bank_statement_id' => $bank->id, 'amount' => 35, 'unallocated_amount' => 5]);
        // The invoice observer may have created the request before the bank link.
        $this->assertNull($request->bank_statement_id);
        app(\App\Services\Financeiro\AccountCreditService::class)->createFromPaymentOverpayment($payment);
        $evidence = \App\Models\PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => 'credit-approval-test',
            'subject' => 'Comprovativo', 'received_at' => now(), 'status' => 'reconciled',
            'settled_payment_id' => $payment->id,
        ]);
        $payment->refresh();
        $payment->update(['metadata' => array_merge((array) $payment->metadata, [
            'manual_credit_review' => true, 'payment_email_evidence_id' => $evidence->id,
        ])]);
        return [$invoice, $payment, $request];
    }

    public function test_apply_with_fake_provider_success_marks_request_and_invoice_issued(): void
    {
        $this->app->instance(FiscalDocumentProviderAdapter::class, new FakeFiscalProviderAdapter());
        [$invoice, , , $request] = $this->paidPendingChain();

        $payload = $this->jsonPayload([
            '--fiscal-request' => [$request->id],
            '--apply' => true,
            '--confirm-external-issue' => true,
        ]);

        $this->assertFalse($payload['dry_run']);
        $this->assertSame(1, $payload['summary']['processed_count']);
        $this->assertSame('processed', $payload['items'][0]['action']);
        $this->assertSame('WT-REC-1', $payload['items'][0]['external_document_number']);

        $request->refresh();
        $invoice->refresh();

        $this->assertSame(FiscalDocumentRequest::STATUS_ISSUED, $request->status);
        $this->assertSame('WT-REC-1', $request->external_document_number);
        $this->assertSame('wt-doc-1', $request->external_document_id);
        $this->assertSame('WT-REC-1', $invoice->numero_recibo);
        $this->assertSame('2026-07-17', $invoice->recibo_emitido_em?->toDateString());
    }

    public function test_provider_failure_does_not_mark_request_as_issued(): void
    {
        FakeFiscalProviderAdapter::$result = FiscalDocumentProviderResult::failure('provider_error', ['ok' => false]);
        $this->app->instance(FiscalDocumentProviderAdapter::class, new FakeFiscalProviderAdapter());
        [$invoice, , , $request] = $this->paidPendingChain();

        $exitCode = Artisan::call('finance:process-fiscal-document-requests', [
            '--fiscal-request' => [$request->id],
            '--apply' => true,
            '--confirm-external-issue' => true,
            '--json' => true,
        ]);
        $payload = json_decode(trim(Artisan::output()), true);

        $this->assertSame(1, $exitCode);
        $this->assertSame('provider_failed', $payload['items'][0]['action']);
        $this->assertSame('provider_error', $payload['items'][0]['error']);
        $this->assertSame(FiscalDocumentRequest::STATUS_PENDING, $request->refresh()->status);
        $this->assertNull($request->external_document_number);
        $this->assertNull($invoice->refresh()->numero_recibo);
    }

    public function test_already_issued_request_is_skipped_idempotently(): void
    {
        [$invoice, , , $request] = $this->paidPendingChain();
        $request->forceFill([
            'status' => FiscalDocumentRequest::STATUS_ISSUED,
            'external_document_number' => 'WT-OLD',
            'external_document_id' => 'old-id',
            'issued_at' => '2026-07-16 10:00:00',
            'handled_at' => '2026-07-16 10:00:00',
        ])->save();
        $invoice->forceFill([
            'numero_recibo' => 'WT-OLD',
            'recibo_emitido_em' => '2026-07-16',
        ])->save();

        $payload = $this->jsonPayload([
            '--fiscal-request' => [$request->id],
            '--apply' => true,
            '--confirm-external-issue' => true,
        ]);

        $this->assertSame(1, $payload['summary']['skipped_count']);
        $this->assertSame('skipped_already_issued', $payload['items'][0]['action']);
        $this->assertSame('WT-OLD', $payload['items'][0]['external_document_number']);
    }

    public function test_filters_by_fiscal_request_invoice_payment_and_provider(): void
    {
        [$invoiceA, $paymentA, , $requestA] = $this->paidPendingChain(amount: 20);
        [, , , $requestB] = $this->paidPendingChain(amount: 30);

        $this->assertSame([$requestA->id], collect($this->jsonPayload(['--fiscal-request' => [$requestA->id]])['items'])->pluck('fiscal_request_id')->all());
        $this->assertSame([$requestA->id], collect($this->jsonPayload(['--invoice' => [$invoiceA->id]])['items'])->pluck('fiscal_request_id')->all());
        $this->assertSame([$requestA->id], collect($this->jsonPayload(['--payment' => [$paymentA->id]])['items'])->pluck('fiscal_request_id')->all());
        $this->assertEqualsCanonicalizing([$requestA->id, $requestB->id], collect($this->jsonPayload(['--provider' => FiscalDocumentRequest::PROVIDER_WINTOUCH])['items'])->pluck('fiscal_request_id')->all());
    }

    public function test_fail_on_blocked_returns_exit_one_for_blocked_items(): void
    {
        [, , , $request] = $this->paidPendingChain(requestOverrides: ['customer_tax_number' => null], withMemberFiscalData: false);

        $exitCode = Artisan::call('finance:process-fiscal-document-requests', [
            '--fiscal-request' => [$request->id],
            '--fail-on-blocked' => true,
        ]);

        $this->assertSame(1, $exitCode);
    }

    public function test_json_output_and_report_path_are_valid(): void
    {
        [, , , $request] = $this->paidPendingChain();
        $relativePath = 'storage/app/testing/fiscal-processing-report.json';
        $absolutePath = base_path($relativePath);

        $payload = $this->jsonPayload(['--fiscal-request' => [$request->id]]);

        $this->assertSame('a6-4-fiscal-document-request-processing-v1', $payload['version']);
        $this->assertArrayHasKey('summary', $payload);

        $exitCode = Artisan::call('finance:process-fiscal-document-requests', [
            '--fiscal-request' => [$request->id],
            '--report-path' => $relativePath,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertFileExists($absolutePath);
        $this->assertSame($request->id, json_decode((string) file_get_contents($absolutePath), true)['items'][0]['fiscal_request_id']);
        @unlink($absolutePath);
    }

    public function test_dry_run_is_read_only(): void
    {
        $this->paidPendingChain();
        $before = $this->snapshot();

        $payload = $this->jsonPayload();

        $this->assertSame(1, $payload['summary']['total_candidates']);
        $this->assertSame($before, $this->snapshot());
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function jsonPayload(array $options = []): array
    {
        $exitCode = Artisan::call('finance:process-fiscal-document-requests', array_merge($options, ['--json' => true]));

        $this->assertSame(0, $exitCode);
        $payload = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($payload);

        return $payload;
    }

    private function member(bool $withFiscalData = true): User
    {
        $user = User::factory()->create([
            'name' => 'Processing Member',
            'email' => 'processing-' . (string) str()->uuid() . '@example.test',
        ]);

        if ($withFiscalData) {
            DadosPessoais::query()->create([
                'user_id' => $user->id,
                'nome_completo' => 'Processing Member',
                'nif' => '123456789',
                'morada' => 'Rua Fiscal 1',
                'codigo_postal' => '1000-100',
                'localidade' => 'Lisboa',
            ]);
        }

        return $user;
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function invoice(User $user, array $overrides = [], float $amount = 20): Invoice
    {
        $invoice = Invoice::query()->create(array_merge([
            'user_id' => $user->id,
            'data_fatura' => '2026-06-01',
            'data_emissao' => '2026-06-01',
            'data_vencimento' => '2026-06-15',
            'mes' => '2026-06',
            'valor_total' => $amount,
            'valor_pago' => $amount,
            'valor_em_aberto' => 0,
            'estado_pagamento' => 'pago',
            'data_pagamento' => '2026-06-10',
            'tipo' => 'mensalidade',
            'origem_tipo' => 'monthly_fee_legacy',
        ], $overrides));

        InvoiceItem::query()->create([
            'fatura_id' => $invoice->id,
            'descricao' => 'Mensalidade',
            'quantidade' => 1,
            'valor_unitario' => $amount,
            'imposto_percentual' => 0,
            'total_linha' => $amount,
        ]);

        return $invoice->fresh();
    }

    /**
     * @param array<string,mixed> $requestOverrides
     * @return array{0:Invoice,1:Payment,2:PaymentAllocation,3:FiscalDocumentRequest}
     */
    private function paidPendingChain(float $amount = 20, array $requestOverrides = [], bool $withMemberFiscalData = true): array
    {
        $user = $this->member($withMemberFiscalData);
        $invoice = $this->invoice($user, amount: $amount);
        $payment = Payment::query()->create([
            'user_id' => $invoice->user_id,
            'amount' => $amount,
            'allocated_amount' => $amount,
            'unallocated_amount' => 0,
            'payment_date' => '2026-06-10',
            'method' => 'dinheiro',
            'source' => Payment::SOURCE_MANUAL,
            'status' => Payment::STATUS_CONFIRMED,
        ]);
        $allocation = PaymentAllocation::query()->create([
            'payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'status' => PaymentAllocation::STATUS_CONFIRMED,
            'allocated_at' => '2026-06-10 12:00:00',
        ]);
        $request = $this->pendingRequest($invoice, $requestOverrides, $amount);

        return [$invoice, $payment, $allocation, $request];
    }

    /**
     * @param array<string,mixed> $overrides
     */
    private function pendingRequest(Invoice $invoice, array $overrides = [], float $amount = 20): FiscalDocumentRequest
    {
        $payload = array_merge([
            'invoice_id' => $invoice->id,
            'user_id' => $invoice->user_id,
            'provider' => FiscalDocumentRequest::PROVIDER_WINTOUCH,
            'document_type' => FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT,
            'status' => FiscalDocumentRequest::STATUS_PENDING,
            'priority' => FiscalDocumentRequest::PRIORITY_NORMAL,
            'amount' => $amount,
            'paid_at' => '2026-06-10',
            'due_at' => '2026-06-15',
            'customer_name' => 'Processing Member',
            'customer_tax_number' => '123456789',
            'customer_email' => 'processing@example.test',
            'customer_address' => 'Rua Fiscal 1',
            'created_at' => now()->subDays(10),
            'last_error' => null,
        ], $overrides);

        $existing = FiscalDocumentRequest::withTrashed()
            ->where('invoice_id', $invoice->id)
            ->orderBy('created_at')
            ->first();

        if ($existing instanceof FiscalDocumentRequest) {
            $existing->forceFill($payload)->save();

            return $existing->fresh();
        }

        return FiscalDocumentRequest::query()->create($payload)->fresh();
    }

    /**
     * @return array<string,mixed>
     */
    private function snapshot(): array
    {
        return [
            'invoices' => Invoice::query()->orderBy('id')->get()->toArray(),
            'invoice_items' => InvoiceItem::query()->orderBy('id')->get()->toArray(),
            'payments' => Payment::withTrashed()->orderBy('id')->get()->toArray(),
            'allocations' => PaymentAllocation::withTrashed()->orderBy('id')->get()->toArray(),
            'fiscal_requests' => FiscalDocumentRequest::withTrashed()->orderBy('id')->get()->toArray(),
        ];
    }
}

final class FakeFiscalProviderAdapter implements FiscalDocumentProviderAdapter
{
    public static FiscalDocumentProviderResult $result;

    public function provider(): string
    {
        return FiscalDocumentRequest::PROVIDER_WINTOUCH;
    }

    public function issueReceipt(array $payload): FiscalDocumentProviderResult
    {
        return self::$result;
    }
}


final class FakeIdempotentFiscalProviderAdapter implements \App\Services\Financeiro\FiscalProvider\IdempotentFiscalDocumentProviderAdapter
{
    public array $keys = [];

    public function __construct(private array $results) {}

    public function provider(): string
    {
        return FiscalDocumentRequest::PROVIDER_WINTOUCH;
    }

    public function issueReceipt(array $payload): FiscalDocumentProviderResult
    {
        throw new \LogicException('Unattended issuance must never use the legacy method.');
    }

    public function issueReceiptIdempotently(array $payload, string $key): FiscalDocumentProviderResult
    {
        $this->keys[] = $key;

        return array_shift($this->results) ?? throw new \LogicException('Unexpected provider call.');
    }
}


final class FakeReceiptArtifactAdapter implements \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifactProvider
{
    public int $downloads = 0;

    public function __construct(
        private readonly \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact $artifact,
        private readonly int $temporaryFailures = 0,
    ) {}

    public function provider(): string
    {
        return FiscalDocumentRequest::PROVIDER_WINTOUCH;
    }

    public function issueReceipt(array $payload): FiscalDocumentProviderResult
    {
        throw new \LogicException('The archive must never issue documents.');
    }

    public function fetchIssuedReceipt(string $externalId): \App\Services\Financeiro\FiscalProvider\FiscalReceiptArtifact
    {
        if (++$this->downloads <= $this->temporaryFailures) {
            throw new \RuntimeException('Temporary retrieval failure');
        }

        return $this->artifact;
    }
}
