<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\User;
use App\Services\DigitalOffice\DecisionQueue;
use App\Services\DigitalOffice\FinanceObservationAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DecisionReviewWebTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard/gabinete-digital/triagem';

    public function test_session_identity_is_used_and_review_cannot_be_repeated(): void
    {
        Http::preventStrayRequests();
        $id = $this->pendingTask();
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $payload = ['id' => $id, 'resolution' => 'acknowledged', 'reason' => 'investigation_required', 'reviewer' => $other->id];
        $before = DB::table('movements')->count();

        $this->actingAs($admin)->post(self::URL, $payload)
            ->assertRedirect(route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']));
        $this->assertDatabaseHas('digital_office_decisions', [
            'id' => $id, 'status' => 'acknowledged', 'declared_reviewer_id' => $admin->id,
            'review_channel' => 'web_authenticated', 'review_reason' => 'investigation_required',
        ]);
        $this->postJson(self::URL, $payload)->assertUnprocessable();
        $this->assertDatabaseCount('movements', $before);
        Http::assertNothingSent();
    }

    public function test_guests_non_admins_and_invalid_reasons_cannot_review(): void
    {
        $id = $this->pendingTask();
        $payload = ['id' => $id, 'resolution' => 'dismissed', 'reason' => 'duplicate_observation'];
        $this->postJson(self::URL, $payload)->assertUnauthorized();
        $this->actingAs(User::factory()->athlete()->create())->postJson(self::URL, $payload)->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->postJson(self::URL, array_replace($payload, ['reason' => 'investigation_required']))->assertUnprocessable();
        $this->assertDatabaseHas('digital_office_decisions', ['id' => $id, 'status' => 'pending', 'review_channel' => null]);
    }

    private function pendingTask(): string
    {
        $run = (string) Str::uuid();
        DB::table('digital_office_runs')->insert([
            'id' => $run, 'agent_key' => FinanceObservationAgent::KEY, 'mode' => 'observation',
            'decision' => 'review_required', 'sample_limit' => 1, 'external_calls' => 0,
            'metrics' => '{}', 'started_at' => now(), 'finished_at' => now(),
        ]);
        app(DecisionQueue::class)->recordForRun($run);

        return (string) DB::table('digital_office_decisions')->where('run_id', $run)->value('id');
    }
}
