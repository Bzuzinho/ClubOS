<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\User;
use App\Services\DigitalOffice\AgentExecutionPolicy;
use App\Services\DigitalOffice\FinanceObservationAgent;
use App\Services\DigitalOffice\OfficeOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ObservationWebTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard/gabinete-digital/observar';

    public function test_manual_observation_uses_authenticated_actor_and_fixed_limit_without_business_writes(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $tables = ['payments', 'payment_allocations', 'movements', 'fiscal_document_requests', 'stock_movements'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $this->actingAs($admin)->post(self::URL, [
            'agent' => 'not-registered', 'limit' => 99999, 'actor' => $other->id, 'capability' => 'emit_receipt',
        ])->assertRedirect(route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']));

        $this->assertDatabaseHas('digital_office_runs', [
            'agent_key' => FinanceObservationAgent::KEY,
            'sample_limit' => AgentExecutionPolicy::WEB_LIMIT,
            'external_calls' => 0,
            'trigger_channel' => 'web_authenticated',
            'triggered_by' => $admin->id,
        ]);
        $this->assertDatabaseCount('digital_office_runs', 1);
        $this->assertDatabaseCount('digital_office_decisions', 1);
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        $run = app(OfficeOverview::class)->read()['runs'][0];
        $this->assertSame('web_authenticated', $run['trigger_channel']);
        $this->assertArrayNotHasKey('triggered_by', $run);
        Http::assertNothingSent();
    }

    public function test_unauthorized_users_cannot_trigger_an_observation(): void
    {
        $this->postJson(self::URL)->assertUnauthorized();
        $this->actingAs(User::factory()->athlete()->create())->postJson(self::URL)->assertForbidden();
        $this->assertDatabaseCount('digital_office_runs', 0);
    }

    public function test_policy_denies_unknown_capabilities_sources_and_excessive_samples(): void
    {
        $policy = app(AgentExecutionPolicy::class);
        $key = FinanceObservationAgent::KEY;
        $this->assertTrue($policy->allows($key, 'observe', 'web_authenticated', 25));
        $this->assertTrue($policy->allows($key, 'observe', 'console', 1000));
        foreach ([
            [$key, 'observe', 'web_authenticated', 26],
            [$key, 'observe', 'schedule', 1],
            [$key, 'emit_receipt', 'console', 1],
            [$key, 'external_api', 'web_authenticated', 1],
            ['unknown', 'observe', 'console', 1],
        ] as [$agent, $capability, $source, $limit]) {
            $this->assertFalse($policy->allows($agent, $capability, $source, $limit));
        }
    }
}
