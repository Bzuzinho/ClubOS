<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\FiscalDocumentRequest;
use App\Models\User;
use App\Services\DigitalOffice\AgentExecutionPolicy;
use App\Services\DigitalOffice\DecisionQueue;
use App\Services\DigitalOffice\FiscalObservationAgent;
use App\Services\DigitalOffice\OfficeOverview;
use App\Services\Financeiro\FiscalDocumentAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class FiscalObservationAgentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard/gabinete-digital/observar';

    public function test_bounded_canonical_audit_preserves_full_audit_behavior_and_detects_review(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 3; $i++) {
            $this->request($user, $i);
        }

        $audit = app(FiscalDocumentAuditService::class);
        $this->assertSame(3, $audit->audit()['summary']['total_fiscal_requests_scanned']);
        $this->assertSame(2, $audit->audit(['sample_limit' => 2])['summary']['total_fiscal_requests_scanned']);

        $result = app(FiscalObservationAgent::class)->observe(2);
        $this->assertSame('review_required', $result['decision']);
        $this->assertSame(2, $result['metrics']['sample']);
        $this->assertGreaterThan(0, $result['metrics']['actionable']);
    }

    public function test_authenticated_fiscal_agent_uses_aggregate_data_and_shared_decision_queue(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->admin()->create();
        $request = $this->request(User::factory()->create(), 0);
        $snapshot = $request->fresh()->getAttributes();
        $tables = ['payments', 'payment_allocations', 'movements', 'fiscal_document_requests', 'stock_movements', 'digital_office_budget_reservations'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $this->actingAs($admin)->post(self::URL, [
            'selected_agent' => FiscalObservationAgent::KEY, 'limit' => 1000, 'capability' => 'issue',
        ])->assertRedirect(route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']));
        $this->assertDatabaseHas('digital_office_runs', [
            'agent_key' => FiscalObservationAgent::KEY, 'sample_limit' => 25, 'decision' => 'review_required', 'external_calls' => 0,
        ]);
        $run = DB::table('digital_office_runs')->where('agent_key', FiscalObservationAgent::KEY)->first();
        $this->assertStringNotContainsString((string) $request->id, $run->metrics);
        $this->assertStringNotContainsString('PRIVATE_REFERENCE', $run->metrics);
        $this->assertDatabaseHas('digital_office_decisions', ['run_id' => $run->id, 'status' => 'pending']);
        $this->assertSame(0, app(DecisionQueue::class)->syncRecent(100));

        $overview = app(OfficeOverview::class)->read();
        $this->assertSame([], $overview['runs']);
        $this->assertSame(FiscalObservationAgent::KEY, $overview['additional_agents'][0]['agent']['key']);
        $this->assertSame(1, $overview['additional_agents'][0]['runs'][0]['metrics']['sample']);
        $this->assertSame(FiscalObservationAgent::KEY, $overview['decision_queue']['items'][0]['agent_key']);
        $this->assertSame($snapshot, $request->fresh()->getAttributes());
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        Http::assertNothingSent();
    }

    public function test_empty_and_unauthorized_cases_and_policy(): void
    {
        $policy = app(AgentExecutionPolicy::class);
        $this->assertFalse($policy->allows(FiscalObservationAgent::KEY, 'observe', 'scheduled', 25));
        $this->assertFalse($policy->allows(FiscalObservationAgent::KEY, 'observe', 'console', 101));
        $this->assertSame('insufficient_evidence', app(FiscalObservationAgent::class)->observe(25)['decision']);
        $this->actingAs(User::factory()->athlete()->create())->postJson(self::URL, ['selected_agent' => FiscalObservationAgent::KEY])->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->postJson(self::URL, ['selected_agent' => 'unknown'])->assertUnprocessable();
        $this->assertDatabaseCount('digital_office_runs', 0);
        $this->assertSame(0, Artisan::call('agents:observe', ['agent' => FiscalObservationAgent::KEY, '--limit' => 25]));
        $this->assertDatabaseHas('digital_office_runs', ['agent_key' => FiscalObservationAgent::KEY, 'decision' => 'insufficient_evidence']);
    }

    private function request(User $user, int $index): FiscalDocumentRequest
    {
        return FiscalDocumentRequest::query()->create([
            'user_id' => $user->id,
            'provider' => FiscalDocumentRequest::PROVIDER_WINTOUCH,
            'document_type' => FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT,
            'status' => FiscalDocumentRequest::STATUS_PENDING,
            'amount' => 20 + $index,
            'external_document_number' => 'PRIVATE_REFERENCE_'.$index,
        ]);
    }
}
