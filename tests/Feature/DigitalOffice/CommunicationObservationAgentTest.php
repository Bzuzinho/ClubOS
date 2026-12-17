<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\CommunicationCampaign;
use App\Models\CommunicationDelivery;
use App\Models\CommunicationDeliveryRecipient;
use App\Models\User;
use App\Services\Communication\CommunicationAsyncPipelineAuditService;
use App\Services\DigitalOffice\AgentExecutionPolicy;
use App\Services\DigitalOffice\CommunicationObservationAgent;
use App\Services\DigitalOffice\OfficeOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CommunicationObservationAgentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard/gabinete-digital/observar';

    public function test_bounded_sample_reuses_existing_audit_predicates_and_preserves_full_audit(): void
    {
        $agent = app(CommunicationObservationAgent::class);
        $audit = app(CommunicationAsyncPipelineAuditService::class);
        $this->assertSame('insufficient_evidence', $agent->observe(25)['decision']);

        $delivery = $this->delivery();
        $this->recipient($delivery, [
            'status' => 'failed', 'attempt_count' => 3, 'max_attempts' => 3,
        ], 60);
        $this->recipient($delivery, [
            'status' => 'pending', 'processing_at' => now()->subMinutes(11),
        ], 50);
        $this->recipient($delivery, [
            'status' => 'sent', 'provider' => null, 'provider_message_id' => null,
        ], 40);
        $this->recipient($delivery, [
            'status' => 'failed', 'attempt_count' => 1, 'max_attempts' => 3, 'next_attempt_at' => now()->subMinute(),
        ], 30);
        $this->recipient($delivery, [
            'status' => 'failed', 'attempt_count' => 1, 'max_attempts' => 3, 'next_attempt_at' => now()->addHour(),
        ], 20);
        $this->recipient($delivery, [
            'status' => 'delivered', 'provider' => 'synthetic', 'provider_message_id' => 'PRIVATE_REFERENCE',
        ], 10);

        $full = $audit->audit()['summary'];
        $result = $agent->observe(25);
        $metrics = $result['metrics'];
        $this->assertSame('review_required', $result['decision']);
        $this->assertSame(6, $metrics['sample']);
        $this->assertSame(0, $metrics['sample_truncated']);
        $this->assertSame(1, $metrics['pending']);
        $this->assertSame(1, $metrics['processing']);
        $this->assertSame(1, $metrics['delivered']);
        $this->assertSame(3, $metrics['failed']);
        foreach ([
            'retry_due' => 'retry_due_count',
            'retry_waiting' => 'retry_waiting_count',
            'exhausted' => 'exhausted_recipient_count',
            'stale_processing' => 'stale_processing_count',
            'missing_provider' => 'managed_success_missing_provider_count',
            'missing_provider_reference' => 'managed_success_missing_provider_message_id_count',
        ] as $key => $originalKey) {
            $this->assertSame(1, $metrics[$key]);
            $this->assertSame($full[$originalKey], $metrics[$key]);
        }

        $partial = $agent->observe(2);
        $this->assertSame('insufficient_evidence', $partial['decision']);
        $this->assertSame(2, $partial['metrics']['sample']);
        $this->assertSame(1, $partial['metrics']['sample_truncated']);
        $this->assertSame(0, $partial['metrics']['exhausted']);
        $this->assertSame(1, $partial['metrics']['retry_waiting']);
        $this->assertSame(6, $audit->audit()['summary']['recipient_count']);
    }

    public function test_authenticated_observation_only_records_aggregate_review_without_sending(): void
    {
        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
        $admin = User::factory()->admin()->create();
        $delivery = $this->delivery();
        $recipient = $this->recipient($delivery, [
            'status' => 'failed', 'attempt_count' => 3, 'max_attempts' => 3,
            'error_message' => 'PRIVATE_ERROR',
        ], 15);
        $snapshot = $recipient->fresh()->getAttributes();
        $deliverySnapshot = $delivery->fresh()->getAttributes();
        $tables = ['communication_campaigns', 'communication_deliveries', 'communication_delivery_recipients',
            'communication_delivery_attempts', 'communication_provider_events', 'in_app_alerts', 'digital_office_budget_reservations'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        Queue::fake();
        Mail::fake();
        $this->actingAs($admin)->post(self::URL, [
            'selected_agent' => CommunicationObservationAgent::KEY, 'limit' => 1000, 'capability' => 'send',
        ])->assertRedirect(route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']));
        $this->assertDatabaseHas('digital_office_runs', [
            'agent_key' => CommunicationObservationAgent::KEY, 'sample_limit' => 25,
            'decision' => 'review_required', 'external_calls' => 0,
        ]);
        $run = DB::table('digital_office_runs')->where('agent_key', CommunicationObservationAgent::KEY)->first();
        $this->assertStringNotContainsString((string) $recipient->id, $run->metrics);
        $this->assertStringNotContainsString('PRIVATE_ERROR', $run->metrics);
        $this->assertStringNotContainsString('private@example.test', $run->metrics);
        $this->assertDatabaseHas('digital_office_decisions', ['run_id' => $run->id, 'status' => 'pending']);
        $overview = app(OfficeOverview::class)->read();
        $agent = collect($overview['additional_agents'])->firstWhere('agent.key', CommunicationObservationAgent::KEY);
        $this->assertSame(1, $agent['runs'][0]['metrics']->exhausted);
        $this->assertSame(CommunicationObservationAgent::KEY, $overview['decision_queue']['items'][0]['agent_key']);
        $this->assertSame($snapshot, $recipient->fresh()->getAttributes());
        $this->assertSame($deliverySnapshot, $delivery->fresh()->getAttributes());
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_policy_and_unauthorized_execution(): void
    {
        $policy = app(AgentExecutionPolicy::class);
        $this->assertTrue($policy->allows(CommunicationObservationAgent::KEY, 'observe', 'web_authenticated', 25));
        $this->assertFalse($policy->allows(CommunicationObservationAgent::KEY, 'observe', 'web_authenticated', 26));
        $this->assertFalse($policy->allows(CommunicationObservationAgent::KEY, 'observe', 'console', 101));
        $this->assertFalse($policy->allows(CommunicationObservationAgent::KEY, 'observe', 'scheduled', 25));
        $this->assertFalse($policy->allows(CommunicationObservationAgent::KEY, 'send', 'console', 1));
        $this->actingAs(User::factory()->athlete()->create())->postJson(self::URL, [
            'selected_agent' => CommunicationObservationAgent::KEY,
        ])->assertForbidden();
        $this->assertDatabaseCount('digital_office_runs', 0);
    }

    private function delivery(): CommunicationDelivery
    {
        $campaign = CommunicationCampaign::query()->create([
            'codigo' => 'TEST-COMM-'.Str::random(8),
            'title' => 'PRIVATE_CAMPAIGN',
            'author_id' => User::factory()->create()->id,
            'status' => 'rascunho',
        ]);
        return CommunicationDelivery::query()->create([
            'campaign_id' => $campaign->id,
            'channel' => 'email',
            'status' => 'pending',
        ]);
    }

    private function recipient(CommunicationDelivery $delivery, array $attributes, int $minutesAgo): CommunicationDeliveryRecipient
    {
        $recipient = CommunicationDeliveryRecipient::query()->create(array_replace([
            'delivery_id' => $delivery->id,
            'contact_email' => 'private@example.test',
            'status' => 'pending',
            'idempotency_key' => hash('sha256', (string) Str::uuid()),
        ], $attributes));
        $recipient->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();
        return $recipient;
    }
}
