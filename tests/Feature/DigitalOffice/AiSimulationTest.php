<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\User;
use App\Services\DigitalOffice\Ai\AiAssessmentRequest;
use App\Services\DigitalOffice\Ai\AiCostCalculator;
use App\Services\DigitalOffice\Ai\SimulatedAiProvider;
use App\Services\DigitalOffice\AiSimulationRunner;
use App\Services\DigitalOffice\OfficeOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

final class AiSimulationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard/gabinete-digital/simular';

    public function test_fixture_classifications_and_integer_costs_are_reproducible(): void
    {
        $provider = app(SimulatedAiProvider::class);
        foreach ([
            'divergences' => 'review_required',
            'insufficient' => 'insufficient_evidence',
            'agreement' => 'observed_without_disagreement',
        ] as $scenario => $decision) {
            $result = $provider->assess(AiAssessmentRequest::synthetic($scenario));
            $this->assertSame($decision, $result->decision);
            $this->assertSame(128, $result->inputTokens);
            $this->assertSame(32, $result->outputTokens);
        }

        $calculator = app(AiCostCalculator::class);
        $this->assertSame(1024, $calculator->quote(256, 64, 2_000_000, 8_000_000));
        $this->assertSame(512, $calculator->quote(128, 32, 2_000_000, 8_000_000));
        $this->assertSame(2, $calculator->quote(1, 1, 1, 1));
        $this->expectException(InvalidArgumentException::class);
        $calculator->quote(-1, 1, 1, 1);
    }

    public function test_web_simulation_never_uses_business_data_or_live_budget(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $tables = ['digital_office_runs', 'digital_office_decisions', 'digital_office_budget_reservations',
            'payments', 'payment_allocations', 'movements', 'fiscal_document_requests', 'stock_movements'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $this->actingAs($admin)->post(self::URL, [
            'scenario' => 'divergences', 'provider' => 'external', 'prompt' => 'PRIVATE_INPUT_TEST',
            'triggered_by' => $other->id, 'input_tokens' => 99999,
        ])->assertRedirect(route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']));

        $this->assertDatabaseHas('digital_office_ai_simulations', [
            'triggered_by' => $admin->id, 'provider_version' => 'simulated-v1',
            'tariff_version' => 'synthetic-v1', 'scenario' => 'divergences',
            'decision' => 'review_required', 'maximum_micros' => 1024, 'hypothetical_micros' => 512,
        ]);
        $simulation = app(OfficeOverview::class)->read()['simulation'];
        $this->assertCount(1, $simulation['items']);
        $this->assertArrayNotHasKey('triggered_by', $simulation['items'][0]);
        $this->assertStringNotContainsString('PRIVATE_INPUT_TEST', json_encode($simulation, JSON_THROW_ON_ERROR));
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        Http::assertNothingSent();
    }

    public function test_guests_non_admins_invalid_scenarios_and_get_projection_do_not_simulate(): void
    {
        $this->postJson(self::URL, ['scenario' => 'agreement'])->assertUnauthorized();
        $this->actingAs(User::factory()->athlete()->create())->postJson(self::URL, ['scenario' => 'agreement'])->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->postJson(self::URL, ['scenario' => 'custom'])->assertUnprocessable();
        $this->assertSame([], app(AiSimulationRunner::class)->read()['items']);
        $this->assertDatabaseCount('digital_office_ai_simulations', 0);
    }
}
