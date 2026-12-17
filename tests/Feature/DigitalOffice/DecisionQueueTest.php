<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\User;
use App\Services\DigitalOffice\DecisionQueue;
use App\Services\DigitalOffice\FinanceObservationAgent;
use App\Services\DigitalOffice\OfficeOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DecisionQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_observation_creates_a_single_pending_task_without_business_writes(): void
    {
        Http::preventStrayRequests();
        $before = DB::table('movements')->count();
        $this->assertSame(0, Artisan::call('agents:observe', ['agent' => FinanceObservationAgent::KEY]));
        $run = DB::table('digital_office_runs')->first();
        $this->assertDatabaseHas('digital_office_decisions', [
            'run_id' => $run->id, 'kind' => 'insufficient_evidence', 'status' => 'pending',
        ]);
        $this->assertSame(0, app(DecisionQueue::class)->recordForRun($run->id));
        $this->assertSame(0, app(DecisionQueue::class)->syncRecent(100));
        $this->assertDatabaseCount('digital_office_decisions', 1);
        $this->assertDatabaseCount('movements', $before);
        Http::assertNothingSent();
    }

    public function test_sync_only_eligible_runs_and_review_is_one_way_and_admin_declared(): void
    {
        $id = $this->runWith('review_required');
        $this->runWith('observed_without_disagreement');
        $this->runWith('failed', 'other');
        $failed = $this->runWith('failed');
        $queue = app(DecisionQueue::class);
        $this->assertSame(1, $queue->syncRecent(1));
        $this->assertSame(1, $queue->syncRecent(1));
        $this->assertSame(0, $queue->syncRecent(1));
        $this->assertDatabaseCount('digital_office_decisions', 2);
        $task = DB::table('digital_office_decisions')->where('run_id', $id)->first();
        $this->assertDatabaseHas('digital_office_decisions', ['run_id' => $failed, 'status' => 'pending']);
        $admin = User::factory()->admin()->create();
        $athlete = User::factory()->athlete()->create();
        $this->assertFalse($queue->review($task->id, $athlete->id, 'acknowledged', 'investigation_required'));
        $this->assertFalse($queue->review($task->id, $admin->id, 'approved', 'investigation_required'));
        $this->assertFalse($queue->review($task->id, $admin->id, 'dismissed', 'investigation_required'));
        $this->assertTrue($queue->review($task->id, $admin->id, 'acknowledged', 'investigation_required'));
        $this->assertFalse($queue->review($task->id, $admin->id, 'dismissed', 'duplicate_observation'));
        $this->assertDatabaseHas('digital_office_decisions', [
            'id' => $task->id, 'status' => 'acknowledged', 'declared_reviewer_id' => $admin->id,
        ]);
        $projection = app(OfficeOverview::class)->read()['decision_queue'];
        $this->assertSame(1, $projection['pending_count']);
        $this->assertSame('pending', $projection['items'][0]['status']);
        $this->assertArrayNotHasKey('declared_reviewer_id', $projection['items'][1]);
        $this->assertDatabaseHas('digital_office_runs', ['id' => $id, 'decision' => 'review_required']);
    }

    private function runWith(string $decision, string $agent = FinanceObservationAgent::KEY): string
    {
        $id = (string) Str::uuid();
        DB::table('digital_office_runs')->insert([
            'id' => $id, 'agent_key' => $agent, 'mode' => 'observation',
            'decision' => $decision, 'sample_limit' => 1, 'external_calls' => 0,
            'metrics' => '{}', 'started_at' => now(), 'finished_at' => now(),
        ]);

        return $id;
    }
}
