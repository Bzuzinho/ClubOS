<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\AthleteSportsData;
use App\Models\DadosConfiguracao;
use App\Models\User;
use App\Services\DigitalOffice\AgentExecutionPolicy;
use App\Services\DigitalOffice\OfficeOverview;
use App\Services\DigitalOffice\SecretaryObservationAgent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class SecretaryObservationAgentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard/gabinete-digital/observar';

    public function test_bounded_active_member_sample_uses_registered_document_date_and_configuration(): void
    {
        $agent = app(SecretaryObservationAgent::class);
        $this->assertSame('insufficient_evidence', $agent->observe(25)['decision']);
        $today = CarbonImmutable::today('Europe/Lisbon');
        $past = User::factory()->athlete()->create(['data_atestado_medico' => $today->addYear()->toDateString()]);
        $near = User::factory()->athlete()->create();
        $missing = User::factory()->athlete()->create(['data_atestado_medico' => null]);
        $complete = User::factory()->athlete()->create();
        $inactiveSports = User::factory()->athlete()->create();
        AthleteSportsData::query()->create(['user_id' => $inactiveSports->id, 'ativo' => false]);
        User::factory()->athlete()->create(['estado' => 'inativo']);
        User::factory()->admin()->create();

        $this->configuration($past, $today->subDay()->toDateString());
        $this->configuration($near, $today->addDays(30)->toDateString());
        $this->configuration($complete, $today->addDays(31)->toDateString());
        DadosConfiguracao::query()->create([
            'user_id' => $missing->id, 'consentimento_rgpd' => false, 'afiliacao_federativa' => false,
        ]);

        $result = $agent->observe(25);
        $this->assertSame('review_required', $result['decision']);
        $metrics = $result['metrics'];
        $this->assertSame(6, $metrics['sample']);
        $this->assertSame(0, $metrics['sample_truncated']);
        $this->assertSame(4, $metrics['active_athletes']);
        $this->assertSame(1, $metrics['registration_file_unrecorded']);
        $this->assertSame(1, $metrics['rgpd_unvalidated']);
        $this->assertSame(1, $metrics['federation_unvalidated']);
        $this->assertSame(1, $metrics['medical_date_unrecorded']);
        $this->assertSame(1, $metrics['medical_date_past']);
        $this->assertSame(1, $metrics['medical_date_next_30_days']);
        $this->assertSame(3, $metrics['review_athletes']);

        $partial = $agent->observe(1)['metrics'];
        $this->assertSame(1, $partial['sample']);
        $this->assertSame(1, $partial['sample_truncated']);
    }

    public function test_registered_current_document_metadata_does_not_certify_compliance(): void
    {
        $athlete = User::factory()->athlete()->create();
        $this->configuration($athlete, CarbonImmutable::today('Europe/Lisbon')->addDays(31)->toDateString());
        $result = app(SecretaryObservationAgent::class)->observe(25);
        $this->assertSame('observed_without_disagreement', $result['decision']);
        $this->assertSame(0, $result['metrics']['review_athletes']);
    }

    public function test_authenticated_observation_persists_only_aggregate_counts_and_triage(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->admin()->create();
        $member = User::factory()->athlete()->create();
        $configuration = $this->configuration($member, CarbonImmutable::today('Europe/Lisbon')->subDay()->toDateString());
        $snapshot = $configuration->fresh()->getAttributes();
        $userSnapshot = $member->fresh()->getAttributes();
        $tables = ['users', 'dados_configuracao', 'athlete_sports_data', 'user_documents', 'payments', 'digital_office_budget_reservations'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $this->actingAs($admin)->post(self::URL, [
            'selected_agent' => SecretaryObservationAgent::KEY, 'limit' => 1000, 'capability' => 'notify',
        ])->assertRedirect(route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']));
        $this->assertDatabaseHas('digital_office_runs', [
            'agent_key' => SecretaryObservationAgent::KEY, 'sample_limit' => 25,
            'decision' => 'review_required', 'external_calls' => 0,
        ]);
        $run = DB::table('digital_office_runs')->where('agent_key', SecretaryObservationAgent::KEY)->first();
        $this->assertStringNotContainsString((string) $member->id, $run->metrics);
        $this->assertStringNotContainsString('PRIVATE_PATH', $run->metrics);
        $this->assertStringNotContainsString($member->email, $run->metrics);
        $this->assertDatabaseHas('digital_office_decisions', ['run_id' => $run->id, 'status' => 'pending']);
        $overview = app(OfficeOverview::class)->read();
        $secretary = collect($overview['additional_agents'])->firstWhere('agent.key', SecretaryObservationAgent::KEY);
        $this->assertSame(1, $secretary['runs'][0]['metrics']->medical_date_past);
        $this->assertSame(SecretaryObservationAgent::KEY, $overview['decision_queue']['items'][0]['agent_key']);
        $this->assertSame($snapshot, $configuration->fresh()->getAttributes());
        $this->assertSame($userSnapshot, $member->fresh()->getAttributes());
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        Http::assertNothingSent();
    }

    public function test_policy_and_unauthorized_execution(): void
    {
        $policy = app(AgentExecutionPolicy::class);
        $this->assertTrue($policy->allows(SecretaryObservationAgent::KEY, 'observe', 'web_authenticated', 25));
        $this->assertFalse($policy->allows(SecretaryObservationAgent::KEY, 'observe', 'web_authenticated', 26));
        $this->assertFalse($policy->allows(SecretaryObservationAgent::KEY, 'observe', 'console', 101));
        $this->assertFalse($policy->allows(SecretaryObservationAgent::KEY, 'observe', 'scheduled', 25));
        $this->assertFalse($policy->allows(SecretaryObservationAgent::KEY, 'notify', 'console', 1));
        $this->actingAs(User::factory()->athlete()->create())->postJson(self::URL, [
            'selected_agent' => SecretaryObservationAgent::KEY,
        ])->assertForbidden();
        $this->assertDatabaseCount('digital_office_runs', 0);
    }

    private function configuration(User $user, string $date): DadosConfiguracao
    {
        return DadosConfiguracao::query()->create([
            'user_id' => $user->id,
            'consentimento_rgpd' => true,
            'afiliacao_federativa' => true,
            'ficha_inscricao_ficheiro' => 'PRIVATE_PATH/registration.pdf',
            'certificado_medico_ficheiro' => 'PRIVATE_PATH/medical.pdf',
            'configuracao_extra' => ['medical_certificate' => ['date' => $date]],
        ]);
    }
}
