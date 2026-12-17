<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\User;
use App\Services\DigitalOffice\FinanceObservationAgent;
use App\Services\DigitalOffice\ObservationSchedule;
use App\Services\DigitalOffice\OfficeOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ObservationScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard/gabinete-digital/agendamento';

    protected function setUp(): void
    {
        parent::setUp();
        config(['digital_office.schedule_blocked' => false, 'clubos.automations.reconciliation_observation' => false]);
    }

    public function test_default_off_and_only_admin_can_enable_after_manual_observation(): void
    {
        $this->assertSame(0, Artisan::call('agents:observe-scheduled'));
        $this->assertDatabaseCount('digital_office_runs', 0);
        $this->postJson(self::URL, ['enabled' => true])->assertUnauthorized();
        $this->actingAs(User::factory()->athlete()->create())->postJson(self::URL, ['enabled' => true])->assertForbidden();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->postJson(self::URL, ['enabled' => true])->assertUnprocessable();
        $this->assertFalse(app(ObservationSchedule::class)->isEnabled());

        $this->assertSame(0, Artisan::call('agents:observe', ['agent' => FinanceObservationAgent::KEY]));
        $this->post(self::URL, ['enabled' => true, 'updated_by' => 'fake'])
            ->assertRedirect(route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']));
        $this->assertTrue(app(ObservationSchedule::class)->isEnabled());
        $this->assertDatabaseHas('digital_office_schedule_settings', ['id' => 1, 'enabled' => true, 'updated_by' => $admin->id]);
        $this->assertArrayNotHasKey('updated_by', app(OfficeOverview::class)->read()['schedule']);
    }

    public function test_daily_run_is_idempotent_and_stops_on_opt_out_or_legacy_or_emergency_stop(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->admin()->create();
        $this->travelTo(Carbon::parse('2026-12-17 06:30:00', 'Europe/Lisbon'));
        $this->assertSame(0, Artisan::call('agents:observe', ['agent' => FinanceObservationAgent::KEY]));
        $schedule = app(ObservationSchedule::class);
        $this->assertTrue($schedule->setEnabled($admin, true));
        $tables = ['payments', 'payment_allocations', 'movements', 'fiscal_document_requests', 'stock_movements', 'digital_office_budget_reservations'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        $this->assertSame(0, Artisan::call('agents:observe-scheduled'));
        $this->assertSame(0, Artisan::call('agents:observe-scheduled'));
        $this->assertDatabaseHas('digital_office_runs', [
            'trigger_channel' => 'scheduled', 'scheduled_for' => '2026-12-17',
            'sample_limit' => 25, 'triggered_by' => null, 'external_calls' => 0,
        ]);
        $this->assertDatabaseCount('digital_office_runs', 2);
        $this->assertContains('scheduled', array_column(app(OfficeOverview::class)->read()['runs'], 'trigger_channel'));

        $this->travelTo(Carbon::parse('2026-12-18 06:30:00', 'Europe/Lisbon'));
        $lock = Cache::lock('financeiro:observar-conciliacao', 300);
        $this->assertTrue($lock->get());
        try {
            $this->assertNotSame(0, Artisan::call('agents:observe-scheduled'));
        } finally {
            $lock->release();
        }
        config(['clubos.automations.reconciliation_observation' => true]);
        $this->assertSame('legacy_schedule', $schedule->state()['block_reason']);
        $this->assertSame(0, Artisan::call('agents:observe-scheduled'));
        config(['clubos.automations.reconciliation_observation' => false, 'digital_office.schedule_blocked' => true]);
        $this->assertSame('emergency_stop', $schedule->state()['block_reason']);
        $this->assertSame(0, Artisan::call('agents:observe-scheduled'));
        config(['digital_office.schedule_blocked' => false]);
        $this->assertSame(0, Artisan::call('agents:observe-scheduled'));
        $this->assertDatabaseCount('digital_office_runs', 3);

        $this->assertTrue($schedule->setEnabled($admin, false));
        $this->travelTo(Carbon::parse('2026-12-19 06:30:00', 'Europe/Lisbon'));
        $this->assertSame(0, Artisan::call('agents:observe-scheduled'));
        $this->assertDatabaseCount('digital_office_runs', 3);
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        Http::assertNothingSent();
        $this->travelBack();
    }
}
