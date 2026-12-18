<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\PaymentEmailEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class RawEmailRetentionTest extends TestCase
{
    use RefreshDatabase;

    private function evidence(string $id, int $days): PaymentEmailEvidence
    {
        return PaymentEmailEvidence::query()->create([
            'mailbox' => 'club@example.test', 'provider_id' => $id,
            'received_at' => now()->subYear(), 'created_at' => now()->subDays($days),
            'subject' => 'Synthetic transfer', 'raw_message' => base64_encode('SYNTHETIC MIME'),
            'raw_sha256' => hash('sha256', 'SYNTHETIC MIME'),
            'proof' => ['date' => '2026-09-01', 'amount_cents' => 3000, 'reference' => 'REF-TEST-1'],
            'proof_fingerprint' => hash('sha256', 'synthetic-proof'),
            'status' => 'waiting_statement', 'reason' => 'import_statement',
        ]);
    }

    public function test_retention_is_opt_in_and_dry_run_by_default_then_only_removes_expired_mime(): void
    {
        $old = $this->evidence('old', 91);
        $recent = $this->evidence('recent', 5);
        $before = (array) DB::table('payment_email_evidence')->where('id', $old->id)->first();

        config(['payment_evidence.raw_retention_days' => null]);
        $this->artisan('finance:purge-raw-email-evidence', ['--apply' => true])->assertSuccessful();
        $this->assertNotNull($old->fresh()->raw_message);

        config(['payment_evidence.raw_retention_days' => 90]);
        $this->artisan('finance:purge-raw-email-evidence')->expectsOutput('Cópias locais expiradas: 1')->assertSuccessful();
        $this->assertNotNull($old->fresh()->raw_message);

        $this->artisan('finance:purge-raw-email-evidence', ['--apply' => true])->expectsOutput('Cópias locais removidas: 1')->assertSuccessful();
        $this->assertNull($old->fresh()->raw_message);
        $this->assertNotNull($recent->fresh()->raw_message);
        $this->assertSame(array_merge($before, ['raw_message' => null]), (array) DB::table('payment_email_evidence')->where('id', $old->id)->first());
        $this->assertDatabaseCount('payment_email_evidence', 2);
        $this->assertDatabaseCount('bank_statements', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('fiscal_document_requests', 0);
        $this->artisan('finance:purge-raw-email-evidence', ['--apply' => true])->expectsOutput('Cópias locais removidas: 0')->assertSuccessful();
    }

    public function test_invalid_retention_does_not_remove_anything(): void
    {
        config(['payment_evidence.raw_retention_days' => 1]);
        $old = $this->evidence('old', 91);
        $this->artisan('finance:purge-raw-email-evidence', ['--apply' => true])->assertFailed();
        $this->assertNotNull($old->fresh()->raw_message);
    }
}
