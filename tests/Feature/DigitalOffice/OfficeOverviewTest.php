<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Models\UserType;
use App\Services\DigitalOffice\FinanceObservationAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OfficeOverviewTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard?mode=admin&section=gabinete-digital';

    public function test_admin_reads_only_whitelisted_history_without_executing_agent(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->admin()->create(['tipo_membro' => ['admin']]);
        $id = (string) Str::uuid();
        DB::table('digital_office_runs')->insert([
            'id' => $id,
            'agent_key' => FinanceObservationAgent::KEY,
            'mode' => 'observation',
            'decision' => 'review_required',
            'sample_limit' => 250,
            'external_calls' => 0,
            'metrics' => json_encode(['sample' => 12, 'wrong_amount' => 3, 'private_data' => 'PRIVATE_TEST'], JSON_THROW_ON_ERROR),
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);
        $response = $this->viewAs($admin, self::URL);
        $response->assertOk()
            ->assertJsonPath('component', 'Dashboard/DigitalOffice')
            ->assertJsonPath('props.office.available', true)
            ->assertJsonPath('props.office.runs.0.id', $id)
            ->assertJsonPath('props.office.runs.0.metrics.sample', 12)
            ->assertJsonPath('props.office.runs.0.metrics.wrong_amount', 3)
            ->assertJsonMissingPath('props.office.runs.0.metrics.private_data');
        $this->assertDatabaseCount('digital_office_runs', 1);
        $this->assertDatabaseCount('digital_office_decisions', 0);
        $response->assertJsonPath('props.office.decision_queue.pending_count', 0);
        Http::assertNothingSent();

        $this->viewAs($admin, '/dashboard?mode=admin')->assertJsonPath(
            'props.digitalOfficeUrl',
            route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']),
        );
    }

    public function test_non_admin_and_editable_type_name_cannot_open_overview(): void
    {
        $athlete = User::factory()->athlete()->create();
        $this->viewAs($athlete, self::URL)->assertForbidden();
        $staff = User::factory()->create(['perfil' => 'tesouraria']);
        $type = UserType::query()->create([
            'codigo' => 'digital-office-lookalike',
            'nome' => 'Administrador',
            'ativo' => true,
        ]);
        $staff->userTypes()->attach($type->id);
        $this->viewAs($staff, self::URL)->assertForbidden();
    }

    public function test_empty_history_is_not_a_successful_observation(): void
    {
        $admin = User::factory()->admin()->create();
        $this->viewAs($admin, self::URL)->assertOk()
            ->assertJsonPath('props.office.available', true)
            ->assertJsonCount(0, 'props.office.runs');
        $this->assertDatabaseCount('digital_office_runs', 0);
    }

    private function viewAs(User $user, string $url)
    {
        return $this->actingAs($user)->withHeaders([
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        ])->get($url);
    }
}
