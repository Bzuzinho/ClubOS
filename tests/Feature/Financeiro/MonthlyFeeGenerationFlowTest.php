<?php

namespace Tests\Feature\Financeiro;

use App\Models\ClubSetting;
use App\Models\CommunicationCampaign;
use App\Models\CommunicationDelivery;
use App\Models\CostCenter;
use App\Models\DadosFinanceiros;
use App\Models\FiscalDocumentRequest;
use App\Models\InAppAlert;
use App\Models\Invoice;
use App\Models\MonthlyFee;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Models\UserType;
use App\Services\Financeiro\CurrentAccountService;
use App\Services\Financeiro\MemberMonthlyFeeLifecycleService;
use App\Services\Financeiro\MonthlyFeeCycleLifecycleService;
use Illuminate\Console\Scheduling\Schedule;
use App\Services\Financeiro\MonthlyFeeGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class MonthlyFeeGenerationFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createUserTypeIfMissing('atleta', 'Atleta');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_generates_monthly_fees_for_all_eligible_users_via_endpoint(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = $this->createMonthlyPlan();

        $this->createEligibleUser($plan, [
            'nome_completo' => 'Atleta A',
            'email' => 'atleta-a@example.com',
            'data_inscricao' => '2026-05-10',
        ]);
        $this->createEligibleUser($plan, [
            'nome_completo' => 'Atleta B',
            'email' => 'atleta-b@example.com',
            'data_inscricao' => '2026-05-03',
        ]);
        User::factory()->create([
            'nome_completo' => 'Sem Plano',
            'email' => 'sem-plano@example.com',
            'estado' => 'ativo',
            'data_inscricao' => '2026-05-01',
        ]);

        $response = $this->actingAs($admin)->postJson(route('financeiro.monthly-fees.generate'), [
            'generate_for_all' => true,
            'current_season' => false,
            'start_date' => '2026-05-01',
            'end_date' => '2026-06-01',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('summary.created_count', 4)
            ->assertJsonPath('summary.users_with_new_fees', 2);

        $this->assertSame(4, Invoice::query()->where('tipo', 'mensalidade')->count());
    }

    public function test_bulk_generation_does_not_skip_members_when_more_than_one_chunk_is_required(): void
    {
        $plan = $this->createMonthlyPlan();
        $lastAlphabeticalUser = $this->createEligibleUser($plan, [
            'nome_completo' => 'ZZZ Atleta Primeiro ID',
            'email' => 'zzz-primeiro-id@example.com',
            'data_inscricao' => '2026-05-01',
        ]);

        for ($index = 1; $index <= 100; $index++) {
            $this->createEligibleUser($plan, [
                'nome_completo' => sprintf('AAA Atleta %03d', $index),
                'email' => sprintf('aaa-atleta-%03d@example.com', $index),
                'data_inscricao' => '2026-05-01',
            ]);
        }

        $summary = app(MonthlyFeeGenerationService::class)->generateForAllEligibleUsers(
            Carbon::parse('2026-05-01'),
            Carbon::parse('2026-05-01'),
        );

        $this->assertSame(101, $summary['users_processed']);
        $this->assertSame(101, $summary['created_count']);
        $this->assertDatabaseHas('invoices', [
            'user_id' => $lastAlphabeticalUser->id,
            'mes' => '2026-05',
            'tipo' => 'mensalidade',
        ]);
    }

    public function test_member_without_registration_date_uses_requested_cycle_start(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'nome_completo' => 'Ana Luisa Sem Data Inscricao',
            'data_inscricao' => null,
        ]);

        $summary = app(MonthlyFeeGenerationService::class)->generateForUserWithSummary(
            $user,
            Carbon::parse('2026-05-01'),
            Carbon::parse('2026-06-01'),
        );

        $this->assertSame(2, $summary['created_count']);
        $this->assertSame(0, $summary['skipped_without_start']);
        $this->assertDatabaseHas('invoices', [
            'user_id' => $user->id,
            'mes' => '2026-05',
            'tipo' => 'mensalidade',
        ]);
        $this->assertDatabaseHas('invoices', [
            'user_id' => $user->id,
            'mes' => '2026-06',
            'tipo' => 'mensalidade',
        ]);
    }

    public function test_manual_endpoint_uses_configured_cycle_end_when_only_start_date_is_supplied(): void
    {
        $this->createClubSettings([
            'monthly_fee_start_month' => 9,
            'monthly_fee_end_month' => 7,
        ]);

        $admin = User::factory()->admin()->create();
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-10-01',
        ]);

        $this->actingAs($admin)->postJson(route('financeiro.monthly-fees.generate'), [
            'generate_for_all' => false,
            'user_id' => $user->id,
            'start_date' => '2026-10-01',
        ])->assertOk()
            ->assertJsonPath('summary.created_count', 10);

        $this->assertDatabaseHas('invoices', [
            'user_id' => $user->id,
            'mes' => '2027-07',
            'tipo' => 'mensalidade',
        ]);
        $this->assertDatabaseMissing('invoices', [
            'user_id' => $user->id,
            'mes' => '2027-08',
            'tipo' => 'mensalidade',
        ]);
    }

    public function test_it_does_not_duplicate_monthly_fees_for_the_same_period(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);
        $service = app(MonthlyFeeGenerationService::class);

        $firstRun = $service->generateForUser($user, Carbon::parse('2026-05-01'), Carbon::parse('2026-06-01'));
        $secondRun = $service->generateForUser($user, Carbon::parse('2026-05-01'), Carbon::parse('2026-06-01'));

        $this->assertCount(2, $firstRun);
        $this->assertCount(0, $secondRun);
        $this->assertSame(2, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
    }

    public function test_generation_uses_canonical_monthly_fee_over_legacy_without_warning(): void
    {
        Log::spy();

        $canonicalPlan = $this->createMonthlyPlan(40.00);

        $user = $this->createEligibleUser($canonicalPlan, [
            'data_inscricao' => '2026-05-01',
        ]);

        $invoice = app(MonthlyFeeGenerationService::class)
            ->generateForUser($user->fresh('dadosFinanceiros'), Carbon::parse('2026-05-01'), Carbon::parse('2026-05-01'))
            ->sole();

        $this->assertSame('40.00', $invoice->valor_total);

        Log::shouldNotHaveReceived('warning', [
            'Monthly fee generation used monthly fee legacy fallback.',
        ]);
    }

    public function test_new_monthly_fee_generation_records_monthly_fee_origin(): void
    {
        $plan = $this->createMonthlyPlan(40.00);
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);

        $invoice = app(MonthlyFeeGenerationService::class)
            ->generateForUser($user->fresh('dadosFinanceiros'), Carbon::parse('2026-05-01'), Carbon::parse('2026-05-01'))
            ->sole();

        $this->assertSame('monthly_fee', $invoice->fresh()->origem_tipo);
        $this->assertSame($plan->id, $invoice->fresh()->origem_id);
    }

    public function test_generation_ignores_legacy_monthly_fee_when_no_canonical_plan_exists(): void
    {
        Log::spy();

        $user = User::factory()->create([
            'nome_completo' => 'Fallback Monthly Fee',
            'email' => 'fallback-monthly-fee@example.com',
            'estado' => 'ativo',
            'data_inscricao' => '2026-05-01',
            'tipo_membro' => ['atleta'],
            'ativo_desportivo' => true,
        ]);
        $user->userTypes()->sync([$this->findUserTypeId('atleta')]);

        $result = app(MonthlyFeeGenerationService::class)
            ->generateForUser($user, Carbon::parse('2026-05-01'), Carbon::parse('2026-05-01'));

        $this->assertCount(0, $result);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_it_generates_using_financial_cycle_without_requiring_active_sporting_season(): void
    {
        $this->createClubSettings([
            'monthly_fee_start_month' => 9,
            'monthly_fee_end_month' => 7,
        ]);

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-09-05',
        ]);

        $summary = app(MonthlyFeeGenerationService::class)->generateConfiguredCycle([
            'today' => Carbon::parse('2026-09-10'),
        ]);

        $this->assertSame(11, $summary['created_count']);
        $this->assertDatabaseHas('invoices', [
            'user_id' => $user->id,
            'mes' => '2026-09',
            'tipo' => 'mensalidade',
        ]);
        $this->assertDatabaseHas('invoices', [
            'user_id' => $user->id,
            'mes' => '2027-07',
            'tipo' => 'mensalidade',
        ]);
    }

    public function test_future_monthly_fees_stay_hidden_and_current_month_is_visible(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);
        $service = app(MonthlyFeeGenerationService::class);

        $service->generateForUser($user, Carbon::parse('2026-05-01'), Carbon::parse('2026-07-01'), [
            'today' => Carbon::parse('2026-05-01'),
        ]);

        $mayInvoice = Invoice::query()->where('user_id', $user->id)->where('mes', '2026-05')->firstOrFail();
        $juneInvoice = Invoice::query()->where('user_id', $user->id)->where('mes', '2026-06')->firstOrFail();
        $julyInvoice = Invoice::query()->where('user_id', $user->id)->where('mes', '2026-07')->firstOrFail();

        $this->assertFalse((bool) $mayInvoice->oculta);
        $this->assertSame('pendente', $mayInvoice->estado_pagamento);
        $this->assertTrue((bool) $juneInvoice->oculta);
        $this->assertTrue((bool) $julyInvoice->oculta);
        $this->assertSame(1, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->where('oculta', false)->count());
    }

    public function test_due_future_fee_becomes_visible_when_period_arrives(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);
        $service = app(MonthlyFeeGenerationService::class);

        $service->generateForUser($user, Carbon::parse('2026-05-01'), Carbon::parse('2026-06-01'), [
            'today' => Carbon::parse('2026-05-01'),
        ]);

        $juneInvoice = Invoice::query()->where('user_id', $user->id)->where('mes', '2026-06')->firstOrFail();
        $this->assertTrue((bool) $juneInvoice->oculta);

        $service->activateDueInvoices(Carbon::parse('2026-06-01'));

        $this->assertFalse((bool) $juneInvoice->fresh()->oculta);
    }

    public function test_configured_due_day_keeps_current_month_hidden_until_it_becomes_due(): void
    {
        $this->createClubSettings([
            'monthly_fee_due_day' => 15,
        ]);

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);
        $service = app(MonthlyFeeGenerationService::class);

        $service->generateForUser($user, Carbon::parse('2026-05-01'), Carbon::parse('2026-05-01'), [
            'today' => Carbon::parse('2026-05-01'),
        ]);

        $invoice = Invoice::query()->where('user_id', $user->id)->where('mes', '2026-05')->firstOrFail();

        $this->assertSame('2026-05-15', $invoice->data_vencimento?->format('Y-m-d'));
        $this->assertTrue((bool) $invoice->oculta);

        $service->activateDueInvoices(Carbon::parse('2026-05-15'));

        $this->assertFalse((bool) $invoice->fresh()->oculta);
    }

    public function test_september_has_one_separate_registration_even_after_regeneration(): void
    {
        $user = $this->createEligibleUser($this->createMonthlyPlan(30));
        $service = app(MonthlyFeeGenerationService::class);
        $date = Carbon::parse('2026-09-30');
        $service->generateForUser($user, $date->copy()->startOfMonth(), $date, ['today' => $date]);
        $service->generateForUser($user, $date->copy()->startOfMonth(), $date, ['today' => $date]);
        $fee = Invoice::where('user_id', $user->id)->where('mes', '2026-09')->sole();
        $this->assertSame('30.00', $fee->valor_total);
        $this->assertCount(1, $fee->items);
        $registration = \App\Models\Movement::where('user_id', $user->id)->where('tipo', 'inscricao')->sole();
        $this->assertSame('20.00', $registration->valor_total);
        $this->assertSame('20.00', $registration->items->sole()->total_linha);
    }

    public function test_activation_preserves_an_existing_paid_registration(): void
    {
        $user = $this->createEligibleUser($this->createMonthlyPlan(30));
        $service = app(MonthlyFeeGenerationService::class);
        $start = Carbon::parse('2026-09-01');
        $fee = $service->generateForUser($user, $start, $start, ['today' => Carbon::parse('2026-08-15')])->sole();
        $this->assertTrue((bool) $fee->oculta);
        $this->assertDatabaseMissing('movements', ['user_id' => $user->id, 'tipo' => 'inscricao']);
        $paid = \App\Models\Movement::create([
            'user_id' => $user->id, 'classificacao' => 'receita', 'tipo' => 'inscricao',
            'data_emissao' => '2026-09-01', 'data_vencimento' => '2026-09-10',
            'valor_total' => 20, 'estado_pagamento' => 'pago',
        ]);
        $service->activateDueInvoices(Carbon::parse('2026-09-30'));
        $this->assertFalse((bool) $fee->fresh()->oculta);
        $this->assertSame($paid->id, \App\Models\Movement::where('user_id', $user->id)->sole()->id);
    }

    public function test_user_without_discount_generates_invoice_with_base_amount_only(): void
    {
        $plan = $this->createMonthlyPlan(30.00);
        $user = $this->createEligibleUser($plan);

        $invoice = app(MonthlyFeeGenerationService::class)
            ->generateForUser($user, Carbon::parse('2026-05-01'), Carbon::parse('2026-05-01'))
            ->sole();

        $this->assertSame('30.00', $invoice->valor_total);
        $this->assertCount(1, $invoice->items);
        $this->assertSame('Mensalidade Base', $invoice->items[0]->descricao);
        $this->assertSame('30.00', $invoice->items[0]->total_linha);
        $this->assertSame('Mensalidade maio 2026', $invoice->observacoes);
    }

    public function test_percentage_discount_generates_base_and_discount_lines(): void
    {
        $plan = $this->createMonthlyPlan(30.00);
        $user = $this->createEligibleUser($plan, financeOverrides: [
            'discount_type' => 'percent',
            'discount_value' => 10,
        ]);

        $invoice = app(MonthlyFeeGenerationService::class)
            ->generateForUser($user, Carbon::parse('2026-05-01'), Carbon::parse('2026-05-01'))
            ->sole();

        $this->assertSame('27.00', $invoice->valor_total);
        $this->assertSame('27.00', $invoice->valor_em_aberto);
        $this->assertCount(2, $invoice->items);
        $this->assertSame('Mensalidade Base', $invoice->items[0]->descricao);
        $this->assertSame('30.00', $invoice->items[0]->total_linha);
        $this->assertSame('Desconto/Correcao 10%', $invoice->items[1]->descricao);
        $this->assertSame('-3.00', $invoice->items[1]->valor_unitario);
        $this->assertSame('-3.00', $invoice->items[1]->total_linha);
    }

    public function test_fixed_discount_generates_negative_line_with_fixed_amount(): void
    {
        $plan = $this->createMonthlyPlan(30.00);
        $user = $this->createEligibleUser($plan, financeOverrides: [
            'discount_type' => 'fixed',
            'discount_value' => 5,
            'discount_reason' => 'Ajuste manual',
        ]);

        $invoice = app(MonthlyFeeGenerationService::class)
            ->generateForUser($user, Carbon::parse('2026-05-01'), Carbon::parse('2026-05-01'))
            ->sole();

        $this->assertSame('25.00', $invoice->valor_total);
        $this->assertCount(2, $invoice->items);
        $this->assertSame('Desconto/Correcao financeira', $invoice->items[1]->descricao);
        $this->assertSame('-5.00', $invoice->items[1]->total_linha);
    }

    public function test_discount_cannot_make_invoice_total_negative(): void
    {
        $plan = $this->createMonthlyPlan(30.00);
        $user = $this->createEligibleUser($plan, financeOverrides: [
            'discount_type' => 'fixed',
            'discount_value' => 50,
        ]);

        $invoice = app(MonthlyFeeGenerationService::class)
            ->generateForUser($user, Carbon::parse('2026-05-01'), Carbon::parse('2026-05-01'))
            ->sole();

        $this->assertSame('0.00', $invoice->valor_total);
        $this->assertSame('0.00', $invoice->valor_em_aberto);
        $this->assertCount(2, $invoice->items);
        $this->assertSame('-30.00', $invoice->items[1]->total_linha);
        $this->assertStringContainsString('Desconto/correcao limitada ao valor base da mensalidade', (string) $invoice->observacoes);
    }

    public function test_manual_endpoint_and_artisan_command_remain_idempotent_for_same_period(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);

        $this->actingAs($admin)->postJson(route('financeiro.monthly-fees.generate'), [
            'generate_for_all' => false,
            'user_id' => $user->id,
            'start_date' => '2026-05-01',
            'end_date' => '2026-06-01',
        ])->assertOk()->assertJsonPath('summary.created_count', 2);

        Artisan::call('finance:generate-monthly-fees', [
            '--start' => '2026-05-01',
            '--end' => '2026-06-01',
        ]);

        $this->assertStringContainsString('Mensalidades geradas: 0', Artisan::output());
        $this->assertSame(2, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
    }

    public function test_manual_endpoint_generates_only_unless_activate_due_is_explicit(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);
        $hiddenDue = $this->createHiddenMonthlyInvoice(User::factory()->create(), '2026-05', '2026-05-01');

        Carbon::setTestNow('2026-05-15');

        $this->actingAs($admin)->postJson(route('financeiro.monthly-fees.generate'), [
            'generate_for_all' => false,
            'user_id' => $user->id,
            'start_date' => '2026-05-01',
            'end_date' => '2026-05-01',
        ])->assertOk()
            ->assertJsonPath('summary.created_count', 1)
            ->assertJsonPath('summary.activated_count', 0);

        $this->assertTrue((bool) $hiddenDue->fresh()->oculta);

        $this->actingAs($admin)->postJson(route('financeiro.monthly-fees.generate'), [
            'generate_for_all' => false,
            'user_id' => $user->id,
            'start_date' => '2026-05-01',
            'end_date' => '2026-05-01',
            'activate_due' => true,
        ])->assertOk()
            ->assertJsonPath('summary.created_count', 0)
            ->assertJsonPath('summary.activated_count', 1);

        $this->assertFalse((bool) $hiddenDue->fresh()->oculta);
    }

    public function test_existing_paid_and_fiscalized_monthly_invoice_is_not_recalculated(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);

        $invoice = Invoice::create([
            'user_id' => $user->id,
            'data_fatura' => '2026-05-01',
            'mes' => '2026-05',
            'data_emissao' => '2026-05-01',
            'data_vencimento' => '2026-05-01',
            'valor_total' => 40,
            'valor_pago' => 40,
            'valor_em_aberto' => 0,
            'oculta' => false,
            'estado_pagamento' => 'pago',
            'tipo' => 'mensalidade',
            'origem_tipo' => 'manual',
        ]);

        FiscalDocumentRequest::create([
            'invoice_id' => $invoice->id,
            'provider' => FiscalDocumentRequest::PROVIDER_WINTOUCH,
            'document_type' => FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT,
            'status' => FiscalDocumentRequest::STATUS_ISSUED,
            'priority' => FiscalDocumentRequest::PRIORITY_NORMAL,
            'external_document_number' => 'RC 2026/1',
        ]);

        $summary = app(MonthlyFeeGenerationService::class)->generateForAllEligibleUsers(
            Carbon::parse('2026-05-01'),
            Carbon::parse('2026-05-01'),
        );

        $this->assertSame(0, $summary['created_count']);
        $this->assertSame(1, $summary['skipped_existing_count']);
        $this->assertSame(1, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
    }

    public function test_active_admin_without_eligible_member_type_does_not_generate_monthly_fee(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'perfil' => 'admin',
            'tipo_membro' => [],
            'ativo_desportivo' => false,
        ]);
        $user->userTypes()->sync([]);

        $summary = app(MonthlyFeeGenerationService::class)->generateForAllEligibleUsers(
            Carbon::parse('2026-05-01'),
            Carbon::parse('2026-05-01')
        );

        $this->assertSame(0, $summary['created_count']);
        $this->assertSame(0, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
    }

    public function test_active_generic_user_without_functional_type_does_not_generate_monthly_fee(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'tipo_membro' => [],
            'ativo_desportivo' => false,
        ]);
        $user->userTypes()->sync([]);

        $summary = app(MonthlyFeeGenerationService::class)->generateForAllEligibleUsers(
            Carbon::parse('2026-05-01'),
            Carbon::parse('2026-05-01')
        );

        $this->assertSame(0, $summary['created_count']);
        $this->assertSame(0, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
    }

    public function test_inactive_athlete_does_not_receive_new_monthly_fee(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'estado' => 'inativo',
            'tipo_membro' => ['atleta'],
            'ativo_desportivo' => true,
        ]);
        $user->userTypes()->sync([$this->findUserTypeId('atleta')]);

        $summary = app(MonthlyFeeGenerationService::class)->generateForAllEligibleUsers(
            Carbon::parse('2026-05-01'),
            Carbon::parse('2026-05-01')
        );

        $this->assertSame(0, $summary['created_count']);
        $this->assertSame(0, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
    }

    public function test_active_athlete_with_inactive_sports_does_not_receive_new_monthly_fee(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'estado' => 'ativo',
            'tipo_membro' => ['atleta'],
            'ativo_desportivo' => false,
        ]);
        $user->userTypes()->sync([$this->findUserTypeId('atleta')]);

        $summary = app(MonthlyFeeGenerationService::class)->generateForAllEligibleUsers(
            Carbon::parse('2026-05-01'),
            Carbon::parse('2026-05-01')
        );

        $this->assertSame(0, $summary['created_count']);
        $this->assertSame(1, $summary['skipped_ineligible_count']);
        $this->assertSame($user->id, $summary['skipped_users'][0]['user_id']);
        $this->assertSame('ineligible_member', $summary['skipped_users'][0]['reason']);
        $this->assertContains('inactive_sports_athlete', $summary['skipped_users'][0]['detail_reasons']);
        $this->assertSame(0, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
    }

    public function test_command_outputs_summary_and_scheduler_registers_financial_tasks(): void
    {
        $plan = $this->createMonthlyPlan();
        $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);

        Artisan::call('finance:generate-monthly-fees', [
            '--start' => '2026-05-01',
            '--end' => '2026-05-01',
        ]);

        $output = Artisan::output();

        $scheduledEvents = collect(app(Schedule::class)->events());
        $commands = $scheduledEvents->map(fn ($event) => (string) $event->command)->filter();

        $this->assertStringContainsString('Mensalidades geradas: 1', $output);
        $this->assertFalse($commands->contains(fn (string $command) => str_contains($command, 'finance:generate-monthly-fees')));
        $this->assertFalse($commands->contains(fn (string $command) => str_contains($command, 'finance:activate-due-monthly-fees')));

        config()->set('clubos.automations.monthly_fee_scheduler', true);
        require base_path('routes/console.php');

        $scheduledEvents = collect(app(Schedule::class)->events());
        $monthlyEvents = $scheduledEvents
            ->filter(fn ($event): bool => str_contains((string) $event->command, 'finance:generate-monthly-fees')
                || str_contains((string) $event->command, 'finance:activate-due-monthly-fees'))
            ->values();
        $commands = $monthlyEvents->map(fn ($event) => (string) $event->command);

        $this->assertCount(2, $monthlyEvents);
        $this->assertTrue($commands->contains(fn (string $command) => str_contains($command, 'finance:generate-monthly-fees')));
        $this->assertTrue($commands->contains(fn (string $command) => str_contains($command, 'finance:activate-due-monthly-fees')));
        $this->assertStringContainsString('finance:generate-monthly-fees', (string) $monthlyEvents[0]->command);
        $this->assertStringContainsString('finance:activate-due-monthly-fees', (string) $monthlyEvents[1]->command);
        $this->assertSame('10 0 * * *', $this->readScheduleEventProperty($monthlyEvents[0], 'expression'));
        $this->assertSame('20 0 * * *', $this->readScheduleEventProperty($monthlyEvents[1], 'expression'));
        $this->assertTrue((bool) $this->readScheduleEventProperty($monthlyEvents[0], 'withoutOverlapping'));
        $this->assertTrue((bool) $this->readScheduleEventProperty($monthlyEvents[1], 'withoutOverlapping'));
    }

    public function test_generate_command_does_not_create_invoices_without_club_settings(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);

        $exitCode = Artisan::call('finance:generate-monthly-fees');

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Mensalidades geradas: 0', Artisan::output());
        $this->assertSame(0, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
    }

    public function test_generate_command_does_not_create_invoices_when_generation_is_disabled(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);
        $this->createClubSettings([
            'monthly_fee_generation_enabled' => false,
        ]);

        $exitCode = Artisan::call('finance:generate-monthly-fees');

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Mensalidades geradas: 0', Artisan::output());
        $this->assertSame(0, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
    }

    public function test_generate_command_creates_expected_monthly_fees_when_generation_is_enabled(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-09-05',
        ]);
        $hiddenDue = $this->createHiddenMonthlyInvoice(User::factory()->create(), '2026-09', '2026-09-01');
        $this->createClubSettings([
            'monthly_fee_generation_enabled' => true,
            'monthly_fee_auto_activate_due' => true,
        ]);

        Carbon::setTestNow('2026-09-10');

        $exitCode = Artisan::call('finance:generate-monthly-fees');

        Carbon::setTestNow();

        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Mensalidades geradas: 11', $output);
        $this->assertStringContainsString('ativadas: 0', $output);
        $this->assertSame(11, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
        $this->assertTrue((bool) $hiddenDue->fresh()->oculta);
    }

    public function test_generate_command_with_explicit_period_can_override_disabled_automation(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);
        $hiddenDue = $this->createHiddenMonthlyInvoice(User::factory()->create(), '2026-05', '2026-05-01');
        $this->createClubSettings([
            'monthly_fee_generation_enabled' => false,
            'monthly_fee_auto_activate_due' => true,
        ]);

        Carbon::setTestNow('2026-05-15');

        $exitCode = Artisan::call('finance:generate-monthly-fees', [
            '--start' => '2026-05-01',
            '--end' => '2026-06-01',
        ]);

        Carbon::setTestNow();

        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Mensalidades geradas: 2', $output);
        $this->assertStringContainsString('ativadas: 0', $output);
        $this->assertSame(2, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
        $this->assertTrue((bool) $hiddenDue->fresh()->oculta);
    }

    public function test_GenerateMonthlyFeesCommand_force_ignores_only_generation_setting(): void
    {
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-09-01',
        ]);
        $hiddenDue = $this->createHiddenMonthlyInvoice(User::factory()->create(), '2026-09', '2026-09-01');
        $this->createClubSettings([
            'monthly_fee_generation_enabled' => false,
            'monthly_fee_auto_activate_due' => true,
        ]);

        Carbon::setTestNow('2026-09-10');

        $exitCode = Artisan::call('finance:generate-monthly-fees', [
            '--force' => true,
        ]);

        Carbon::setTestNow();

        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Mensalidades geradas: 11', $output);
        $this->assertStringContainsString('ativadas: 0', $output);
        $this->assertSame(11, Invoice::query()->where('user_id', $user->id)->where('tipo', 'mensalidade')->count());
        $this->assertTrue((bool) $hiddenDue->fresh()->oculta);
    }

    public function test_activate_command_returns_zero_without_club_settings(): void
    {
        $user = User::factory()->create();
        $invoice = $this->createHiddenMonthlyInvoice($user, '2026-05', '2026-05-01');

        $exitCode = Artisan::call('finance:activate-due-monthly-fees');

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Mensalidades ativadas: 0', Artisan::output());
        $this->assertTrue((bool) $invoice->fresh()->oculta);
    }

    public function test_activate_command_does_not_activate_hidden_invoices_when_auto_activation_is_disabled(): void
    {
        $user = User::factory()->create();
        $invoice = $this->createHiddenMonthlyInvoice($user, '2026-05', '2026-05-01');
        $this->createClubSettings([
            'monthly_fee_auto_activate_due' => false,
        ]);

        $exitCode = Artisan::call('finance:activate-due-monthly-fees');

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Mensalidades ativadas: 0', Artisan::output());
        $this->assertTrue((bool) $invoice->fresh()->oculta);
    }

    public function test_ActivateDueMonthlyFeesCommand_force_ignores_only_activation_setting_and_does_not_generate(): void
    {
        $plan = $this->createMonthlyPlan();
        $eligibleUser = $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);
        $hiddenDue = $this->createHiddenMonthlyInvoice(User::factory()->create(), '2026-05', '2026-05-01');
        $this->createClubSettings([
            'monthly_fee_generation_enabled' => true,
            'monthly_fee_auto_activate_due' => false,
        ]);

        Carbon::setTestNow('2026-05-15');

        $exitCode = Artisan::call('finance:activate-due-monthly-fees', [
            '--force' => true,
        ]);

        Carbon::setTestNow();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Mensalidades ativadas: 1', Artisan::output());
        $this->assertFalse((bool) $hiddenDue->fresh()->oculta);
        $this->assertSame(0, Invoice::query()
            ->where('user_id', $eligibleUser->id)
            ->where('tipo', 'mensalidade')
            ->count());
    }

    public function test_activate_command_activates_due_hidden_invoices_when_auto_activation_is_enabled(): void
    {
        $user = User::factory()->create();
        $invoice = $this->createHiddenMonthlyInvoice($user, '2026-05', '2026-05-01');
        $this->createClubSettings([
            'monthly_fee_auto_activate_due' => true,
        ]);

        $exitCode = Artisan::call('finance:activate-due-monthly-fees');

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Mensalidades ativadas: 1', Artisan::output());
        $this->assertFalse((bool) $invoice->fresh()->oculta);

        $exitCode = Artisan::call('finance:activate-due-monthly-fees');

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Mensalidades ativadas: 0', Artisan::output());
        $this->assertFalse((bool) $invoice->fresh()->oculta);
    }

    public function test_monthly_fee_generation_command_does_not_create_communication_artifacts(): void
    {
        $plan = $this->createMonthlyPlan();
        $this->createEligibleUser($plan, [
            'data_inscricao' => '2026-05-01',
        ]);
        $this->createClubSettings([
            'monthly_fee_generation_enabled' => true,
        ]);

        Artisan::call('finance:generate-monthly-fees');

        $this->assertSame(0, CommunicationCampaign::query()->count());
        $this->assertSame(0, CommunicationDelivery::query()->count());
        $this->assertSame(0, InAppAlert::query()->count());
    }

    public function test_monthly_fee_lifecycle_cancels_only_future_unpaid_invoices_after_sports_inactivation(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-07-01']);
        $july = $this->createMonthlyInvoiceForLifecycle($user, '2026-07', hidden: false);
        $august = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);
        $september = $this->createMonthlyInvoiceForLifecycle($user, '2026-09', hidden: true);

        $summary = app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileEligibilityTransition($user->fresh('userTypes'), true, false, Carbon::parse('2026-07-15'));

        $this->assertSame(2, $summary['cancelled_count']);
        $this->assertSame('pendente', $july->fresh()->estado_pagamento);
        $this->assertSame('cancelado', $august->fresh()->estado_pagamento);
        $this->assertSame('0.00', $august->fresh()->valor_em_aberto);
        $this->assertFalse((bool) $august->fresh()->oculta);
        $this->assertSame('cancelado', $september->fresh()->estado_pagamento);

        $breakdownIds = collect(app(CurrentAccountService::class)->summarize([
            'user_id' => $user->id,
        ])['breakdown']['invoices'])->pluck('id');

        $this->assertTrue($breakdownIds->contains($july->id));
        $this->assertFalse($breakdownIds->contains($august->id));
        $this->assertFalse($breakdownIds->contains($september->id));

        app(MonthlyFeeGenerationService::class)->activateDueInvoices(Carbon::parse('2026-09-01'));

        $this->assertSame('cancelado', $august->fresh()->estado_pagamento);
        $this->assertFalse((bool) $august->fresh()->oculta);
        $this->assertSame('cancelado', $september->fresh()->estado_pagamento);
    }

    public function test_monthly_fee_lifecycle_cancels_future_invoices_when_member_becomes_inactive(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan);
        $august = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);

        $user->forceFill(['estado' => 'inativo'])->save();

        app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileEligibilityTransition($user->fresh('userTypes'), true, false, Carbon::parse('2026-07-15'));

        $this->assertSame('cancelado', $august->fresh()->estado_pagamento);
    }

    public function test_monthly_fee_lifecycle_cancels_future_invoices_when_athlete_type_is_removed(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan);
        $august = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);

        $user->userTypes()->sync([]);
        $user->forceFill(['tipo_membro' => []])->save();

        app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileEligibilityTransition($user->fresh('userTypes'), true, false, Carbon::parse('2026-07-15'));

        $this->assertSame('cancelado', $august->fresh()->estado_pagamento);
    }

    public function test_monthly_fee_lifecycle_preserves_future_invoice_with_partial_or_full_payment_trail(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan);
        $partial = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true, overrides: [
            'estado_pagamento' => 'parcial',
            'valor_pago' => 10,
            'valor_em_aberto' => 30,
        ]);
        $paid = $this->createMonthlyInvoiceForLifecycle($user, '2026-09', hidden: true, overrides: [
            'estado_pagamento' => 'pago',
            'valor_pago' => 40,
            'valor_em_aberto' => 0,
        ]);

        $summary = app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileEligibilityTransition($user->fresh('userTypes'), true, false, Carbon::parse('2026-07-15'));

        $this->assertSame(0, $summary['cancelled_count']);
        $this->assertSame('parcial', $partial->fresh()->estado_pagamento);
        $this->assertSame('pago', $paid->fresh()->estado_pagamento);
    }

    public function test_monthly_fee_lifecycle_preserves_future_invoice_with_confirmed_payment_allocation(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan);
        $invoice = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);
        $payment = Payment::create([
            'user_id' => $user->id,
            'amount' => 10,
            'allocated_amount' => 10,
            'unallocated_amount' => 0,
            'payment_date' => '2026-07-20',
            'source' => Payment::SOURCE_MANUAL,
            'status' => 'confirmed',
        ]);
        PaymentAllocation::create([
            'payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'amount' => 10,
            'status' => PaymentAllocation::STATUS_CONFIRMED,
            'allocated_at' => now(),
        ]);

        app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileEligibilityTransition($user->fresh('userTypes'), true, false, Carbon::parse('2026-07-15'));

        $this->assertSame('pendente', $invoice->fresh()->estado_pagamento);
    }

    public function test_monthly_fee_lifecycle_preserves_future_invoice_with_external_fiscal_document(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan);
        $invoice = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);

        FiscalDocumentRequest::create([
            'invoice_id' => $invoice->id,
            'provider' => FiscalDocumentRequest::PROVIDER_WINTOUCH,
            'document_type' => FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT,
            'status' => FiscalDocumentRequest::STATUS_ISSUED,
            'priority' => FiscalDocumentRequest::PRIORITY_NORMAL,
            'external_document_number' => 'RC 2026/200',
        ]);

        app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileEligibilityTransition($user->fresh('userTypes'), true, false, Carbon::parse('2026-07-15'));

        $this->assertSame('pendente', $invoice->fresh()->estado_pagamento);
    }

    public function test_monthly_fee_lifecycle_preserves_previous_and_effective_month_debt(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan);
        $june = $this->createMonthlyInvoiceForLifecycle($user, '2026-06', hidden: false, overrides: [
            'estado_pagamento' => 'vencido',
        ]);
        $july = $this->createMonthlyInvoiceForLifecycle($user, '2026-07', hidden: false);
        $august = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);

        app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileEligibilityTransition($user->fresh('userTypes'), true, false, Carbon::parse('2026-07-15'));

        $this->assertSame('vencido', $june->fresh()->estado_pagamento);
        $this->assertSame('pendente', $july->fresh()->estado_pagamento);
        $this->assertSame('cancelado', $august->fresh()->estado_pagamento);
    }

    public function test_monthly_fee_lifecycle_is_idempotent(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan);
        $invoice = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);
        $service = app(MemberMonthlyFeeLifecycleService::class);

        $first = $service->reconcileEligibilityTransition($user->fresh('userTypes'), true, false, Carbon::parse('2026-07-15'));
        $second = $service->reconcileEligibilityTransition($user->fresh('userTypes'), true, false, Carbon::parse('2026-07-15'));

        $this->assertSame(1, $first['cancelled_count']);
        $this->assertSame(0, $second['cancelled_count']);
        $this->assertSame('cancelado', $invoice->fresh()->estado_pagamento);
    }

    public function test_monthly_fee_reactivation_does_not_reopen_cancelled_invoices_and_generation_can_create_future_active_invoice(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan);
        $cancelledAugust = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);

        app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileEligibilityTransition($user->fresh('userTypes'), true, false, Carbon::parse('2026-07-15'));

        $user->forceFill(['ativo_desportivo' => true, 'estado' => 'ativo'])->save();

        $summary = app(MonthlyFeeGenerationService::class)->generateForUserWithSummary(
            $user->fresh(['userTypes', 'dadosFinanceiros']),
            Carbon::parse('2026-08-01'),
            Carbon::parse('2026-08-01'),
            ['today' => Carbon::parse('2026-08-01')]
        );

        $this->assertSame('cancelado', $cancelledAugust->fresh()->estado_pagamento);
        $this->assertSame(1, $summary['created_count']);
        $this->assertSame(1, Invoice::query()
            ->where('user_id', $user->id)
            ->where('mes', '2026-08')
            ->where('tipo', 'mensalidade')
            ->where('estado_pagamento', '!=', 'cancelado')
            ->count());
    }

    public function test_member_update_reconciles_future_monthly_fees_when_sports_activity_is_disabled(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $admin = User::factory()->admin()->create();
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'nome_completo' => 'Atleta Lifecycle',
            'email' => 'atleta.lifecycle@example.test',
            'numero_socio' => 'LIFE-100',
            'sexo' => 'masculino',
        ]);
        $august = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);

        $this->actingAs($admin)
            ->from(route('membros.show', $user))
            ->put(route('membros.update', $user), [
                'nome_completo' => 'Atleta Lifecycle',
                'email_utilizador' => 'atleta.lifecycle@example.test',
                'numero_socio' => 'LIFE-100',
                'sexo' => 'masculino',
                'estado' => 'ativo',
                'perfil' => 'atleta',
                'tipo_membro' => ['atleta'],
                'user_types' => [$this->findUserTypeId('atleta')],
                'ativo_desportivo' => '0',
                'tipo_mensalidade' => $plan->id,
            ])
            ->assertRedirect(route('membros.show', ['member' => $user->id]));

        $this->assertFalse((bool) $user->fresh()->ativo_desportivo);
        $this->assertSame('cancelado', $august->fresh()->estado_pagamento);
    }

    public function test_member_update_rolls_back_eligibility_change_when_monthly_fee_lifecycle_fails(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $admin = User::factory()->admin()->create();
        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, [
            'nome_completo' => 'Atleta Rollback',
            'email' => 'atleta.rollback@example.test',
            'numero_socio' => 'ROLL-100',
            'sexo' => 'masculino',
            'estado' => 'ativo',
            'ativo_desportivo' => true,
        ]);
        $august = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);

        $lifecycle = \Mockery::mock(MemberMonthlyFeeLifecycleService::class);
        $lifecycle->shouldReceive('reconcileEligibilityTransition')
            ->once()
            ->andThrow(new RuntimeException('forced lifecycle failure'));
        $this->app->instance(MemberMonthlyFeeLifecycleService::class, $lifecycle);

        $this->actingAs($admin)
            ->from(route('membros.show', $user))
            ->put(route('membros.update', $user), [
                'nome_completo' => 'Atleta Rollback',
                'email_utilizador' => 'atleta.rollback@example.test',
                'numero_socio' => 'ROLL-100',
                'sexo' => 'masculino',
                'estado' => 'ativo',
                'perfil' => 'atleta',
                'tipo_membro' => ['atleta'],
                'user_types' => [$this->findUserTypeId('atleta')],
                'ativo_desportivo' => '0',
                'tipo_mensalidade' => $plan->id,
            ])
            ->assertRedirect(route('membros.show', ['member' => $user->id]))
            ->assertSessionHas('error');

        $user->refresh();
        $august->refresh();

        $this->assertSame('ativo', $user->estado);
        $this->assertTrue((bool) $user->ativo_desportivo);
        $this->assertSame('pendente', $august->estado_pagamento);
        $this->assertSame('40.00', (string) $august->valor_em_aberto);
        $this->assertTrue((bool) $august->oculta);
    }

    public function test_monthly_fee_terms_reconciliation_cancel_regenerates_future_plan_changes_only(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $planA = $this->createMonthlyPlan(30.00, 'Plano A');
        $planB = $this->createMonthlyPlan(40.00, 'Plano B');
        $user = $this->createEligibleUser($planA, ['data_inscricao' => '2026-07-01']);
        $july = $this->createMonthlyInvoiceForLifecycle($user, '2026-07', hidden: false, overrides: ['valor_total' => 30, 'valor_em_aberto' => 30]);
        $august = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true, overrides: ['valor_total' => 30, 'valor_em_aberto' => 30]);
        $september = $this->createMonthlyInvoiceForLifecycle($user, '2026-09', hidden: true, overrides: ['valor_total' => 30, 'valor_em_aberto' => 30]);

        $user->dadosFinanceiros->forceFill(['mensalidade_id' => $planB->id])->save();

        $summary = app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileFutureMonthlyTerms($user->fresh(['dadosFinanceiros', 'userTypes']), Carbon::parse('2026-07-15'));

        $this->assertSame(2, $summary['cancelled_count']);
        $this->assertSame(2, $summary['regenerated_count']);
        $this->assertSame('pendente', $july->fresh()->estado_pagamento);
        $this->assertSame('cancelado', $august->fresh()->estado_pagamento);
        $this->assertSame('cancelado', $september->fresh()->estado_pagamento);

        foreach (['2026-08', '2026-09'] as $month) {
            $active = Invoice::query()
                ->with('items')
                ->where('user_id', $user->id)
                ->where('mes', $month)
                ->where('tipo', 'mensalidade')
                ->where('estado_pagamento', '!=', 'cancelado')
                ->sole();

            $this->assertSame('40.00', $active->valor_total);
            $this->assertSame('Plano B', $active->items->first()->descricao);
            $this->assertSame('monthly_fee', $active->origem_tipo);
            $this->assertSame($planB->id, $active->origem_id);
        }
    }

    public function test_monthly_fee_terms_reconciliation_regenerates_discount_changes(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan(40.00, 'Plano Desconto');
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-07-01']);
        $august = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);

        $user->dadosFinanceiros->forceFill([
            'discount_type' => 'percent',
            'discount_value' => 25,
        ])->save();

        app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileFutureMonthlyTerms($user->fresh(['dadosFinanceiros', 'userTypes']), Carbon::parse('2026-07-15'));

        $active = Invoice::query()
            ->with('items')
            ->where('user_id', $user->id)
            ->where('mes', '2026-08')
            ->where('estado_pagamento', '!=', 'cancelado')
            ->sole();

        $this->assertSame('cancelado', $august->fresh()->estado_pagamento);
        $this->assertSame('30.00', $active->valor_total);
        $this->assertSame('Desconto/Correcao 25%', $active->items->last()->descricao);
        $this->assertSame('-10.00', $active->items->last()->total_linha);
    }

    public function test_monthly_fee_terms_snapshot_ignores_discount_reason_only_change(): void
    {
        $plan = $this->createMonthlyPlan(40.00);
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-07-01'], [
            'discount_type' => 'percent',
            'discount_value' => 10,
            'discount_reason' => 'Inicial',
        ]);
        $invoice = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);

        $user->dadosFinanceiros->forceFill(['discount_reason' => 'Nova nota interna'])->save();

        $this->assertSame('pendente', $invoice->fresh()->estado_pagamento);
        $this->assertSame(1, Invoice::query()->where('user_id', $user->id)->where('mes', '2026-08')->count());
    }

    public function test_monthly_fee_terms_reconciliation_regenerates_cost_center_distribution_changes(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan(100.00, 'Plano Centros');
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-07-01']);
        $centerA = $this->createCostCenter('Centro A');
        $centerB = $this->createCostCenter('Centro B');
        $this->attachCostCenter($user, $centerA, 1);
        $old = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true, overrides: [
            'valor_total' => 100,
            'valor_em_aberto' => 100,
        ]);

        DB::table('centro_custo_user')->where('user_id', $user->id)->delete();
        $this->attachCostCenter($user, $centerA, 3);
        $this->attachCostCenter($user, $centerB, 1);

        app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileFutureMonthlyTerms($user->fresh(['dadosFinanceiros', 'centrosCusto', 'userTypes']), Carbon::parse('2026-07-15'));

        $active = Invoice::query()
            ->with('items')
            ->where('user_id', $user->id)
            ->where('mes', '2026-08')
            ->where('estado_pagamento', '!=', 'cancelado')
            ->sole();

        $this->assertSame('cancelado', $old->fresh()->estado_pagamento);
        $this->assertSame('75.00', $active->items->firstWhere('centro_custo_id', $centerA->id)->total_linha);
        $this->assertSame('25.00', $active->items->firstWhere('centro_custo_id', $centerB->id)->total_linha);
    }

    public function test_monthly_fee_terms_reconciliation_preserves_protected_and_non_future_invoices(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-06-01']);
        $june = $this->createMonthlyInvoiceForLifecycle($user, '2026-06', hidden: false, overrides: ['estado_pagamento' => 'vencido']);
        $july = $this->createMonthlyInvoiceForLifecycle($user, '2026-07', hidden: false);
        $partial = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true, overrides: [
            'estado_pagamento' => 'parcial',
            'valor_pago' => 10,
            'valor_em_aberto' => 30,
        ]);
        $paid = $this->createMonthlyInvoiceForLifecycle($user, '2026-09', hidden: true, overrides: [
            'estado_pagamento' => 'pago',
            'valor_pago' => 40,
            'valor_em_aberto' => 0,
        ]);
        $withAllocation = $this->createMonthlyInvoiceForLifecycle($user, '2026-10', hidden: true);
        $payment = Payment::create([
            'user_id' => $user->id,
            'amount' => 5,
            'allocated_amount' => 5,
            'unallocated_amount' => 0,
            'payment_date' => '2026-07-20',
            'source' => Payment::SOURCE_MANUAL,
            'status' => 'confirmed',
        ]);
        PaymentAllocation::create([
            'payment_id' => $payment->id,
            'invoice_id' => $withAllocation->id,
            'amount' => 5,
            'status' => PaymentAllocation::STATUS_CONFIRMED,
            'allocated_at' => now(),
        ]);
        $withFiscal = $this->createMonthlyInvoiceForLifecycle($user, '2026-11', hidden: true);
        FiscalDocumentRequest::create([
            'invoice_id' => $withFiscal->id,
            'provider' => FiscalDocumentRequest::PROVIDER_WINTOUCH,
            'document_type' => FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT,
            'status' => FiscalDocumentRequest::STATUS_PENDING,
            'priority' => FiscalDocumentRequest::PRIORITY_NORMAL,
        ]);

        $summary = app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileFutureMonthlyTerms($user->fresh(['dadosFinanceiros', 'userTypes']), Carbon::parse('2026-07-15'));

        $this->assertSame(0, $summary['cancelled_count']);
        $this->assertSame('vencido', $june->fresh()->estado_pagamento);
        $this->assertSame('pendente', $july->fresh()->estado_pagamento);
        $this->assertSame('parcial', $partial->fresh()->estado_pagamento);
        $this->assertSame('pago', $paid->fresh()->estado_pagamento);
        $this->assertSame('pendente', $withAllocation->fresh()->estado_pagamento);
        $this->assertSame('pendente', $withFiscal->fresh()->estado_pagamento);
    }

    public function test_monthly_fee_terms_reconciliation_is_idempotent(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan(50.00);
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-07-01']);
        $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);
        $service = app(MemberMonthlyFeeLifecycleService::class);

        $first = $service->reconcileFutureMonthlyTerms($user->fresh(['dadosFinanceiros', 'userTypes']), Carbon::parse('2026-07-15'));
        $second = $service->reconcileFutureMonthlyTerms($user->fresh(['dadosFinanceiros', 'userTypes']), Carbon::parse('2026-07-15'));

        $this->assertSame(1, $first['cancelled_count']);
        $this->assertSame(1, $first['regenerated_count']);
        $this->assertSame(0, $second['cancelled_count']);
        $this->assertSame(0, $second['regenerated_count']);
        $this->assertSame(1, Invoice::query()
            ->where('user_id', $user->id)
            ->where('mes', '2026-08')
            ->where('estado_pagamento', '!=', 'cancelado')
            ->count());
    }

    public function test_monthly_fee_eligibility_loss_still_cancels_without_regenerating(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan);
        $august = $this->createMonthlyInvoiceForLifecycle($user, '2026-08', hidden: true);

        app(MemberMonthlyFeeLifecycleService::class)
            ->reconcileEligibilityTransition($user->fresh('userTypes'), true, false, Carbon::parse('2026-07-15'));

        $this->assertSame('cancelado', $august->fresh()->estado_pagamento);
        $this->assertSame(0, Invoice::query()
            ->where('user_id', $user->id)
            ->where('mes', '2026-08')
            ->where('estado_pagamento', '!=', 'cancelado')
            ->count());
    }

    public function test_monthly_fee_cycle_reconciliation_cancels_future_invoices_beyond_reduced_generation_window(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-07-01']);
        $oldSettings = $this->monthlyCycleSettings(['monthly_fee_generate_months_ahead' => 3]);
        $newSettings = $this->monthlyCycleSettings(['monthly_fee_generate_months_ahead' => 1]);

        app(MonthlyFeeGenerationService::class)->generateForUserWithSummary(
            $user,
            Carbon::parse('2026-08-01'),
            Carbon::parse('2026-10-01'),
            ['today' => Carbon::parse('2026-07-15'), 'settings' => $oldSettings, 'load_created_items' => true],
        );

        $summary = app(MonthlyFeeCycleLifecycleService::class)
            ->reconcileFutureInvoicesForSettingsChange($oldSettings, $newSettings, Carbon::parse('2026-07-15'));

        $this->assertSame(['generate_months_ahead'], $summary['changed_keys']);
        $this->assertSame(2, $summary['cancelled_count']);
        $this->assertSame(0, $summary['regenerated_count']);
        $this->assertSame('pendente', $this->activeMonthlyInvoice($user, '2026-08')->estado_pagamento);
        $this->assertNull($this->activeMonthlyInvoice($user, '2026-09'));
        $this->assertNull($this->activeMonthlyInvoice($user, '2026-10'));

        $again = app(MonthlyFeeGenerationService::class)->generateForUserWithSummary(
            $user,
            Carbon::parse('2026-08-01'),
            Carbon::parse('2026-08-01'),
            ['today' => Carbon::parse('2026-07-15'), 'settings' => $newSettings, 'load_created_items' => true],
        );

        $this->assertSame(0, $again['created_count']);
        $this->assertSame(1, Invoice::query()
            ->where('user_id', $user->id)
            ->where('mes', '2026-08')
            ->where('tipo', 'mensalidade')
            ->where('estado_pagamento', '!=', 'cancelado')
            ->count());
    }

    public function test_monthly_fee_cycle_reconciliation_regenerates_future_invoice_when_due_day_changes(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-07-01']);
        $oldSettings = $this->monthlyCycleSettings(['monthly_fee_due_day' => 1]);
        $newSettings = $this->monthlyCycleSettings(['monthly_fee_due_day' => 15]);

        app(MonthlyFeeGenerationService::class)->generateForUserWithSummary(
            $user,
            Carbon::parse('2026-08-01'),
            Carbon::parse('2026-08-01'),
            ['today' => Carbon::parse('2026-07-15'), 'settings' => $oldSettings, 'load_created_items' => true],
        );
        $old = $this->activeMonthlyInvoice($user, '2026-08');

        $summary = app(MonthlyFeeCycleLifecycleService::class)
            ->reconcileFutureInvoicesForSettingsChange($oldSettings, $newSettings, Carbon::parse('2026-07-15'));

        $active = $this->activeMonthlyInvoice($user, '2026-08');

        $this->assertSame(1, $summary['cancelled_count']);
        $this->assertSame(1, $summary['regenerated_count']);
        $this->assertSame('cancelado', $old->fresh()->estado_pagamento);
        $this->assertSame('2026-08-15', $active->data_vencimento->toDateString());
        $this->assertTrue((bool) $active->oculta);
    }

    public function test_monthly_fee_cycle_reconciliation_updates_hide_future_in_both_directions(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $first = $this->createEligibleUser($plan, ['data_inscricao' => '2026-07-01']);
        $hideSettings = $this->monthlyCycleSettings(['monthly_fee_hide_future' => true]);
        $visibleSettings = $this->monthlyCycleSettings(['monthly_fee_hide_future' => false]);

        app(MonthlyFeeGenerationService::class)->generateForUserWithSummary(
            $first,
            Carbon::parse('2026-08-01'),
            Carbon::parse('2026-08-01'),
            ['today' => Carbon::parse('2026-07-15'), 'settings' => $hideSettings, 'load_created_items' => true],
        );

        app(MonthlyFeeCycleLifecycleService::class)
            ->reconcileFutureInvoicesForSettingsChange($hideSettings, $visibleSettings, Carbon::parse('2026-07-15'));

        $this->assertFalse((bool) $this->activeMonthlyInvoice($first, '2026-08')->oculta);

        $second = $this->createEligibleUser($plan, ['data_inscricao' => '2026-07-01']);
        app(MonthlyFeeGenerationService::class)->generateForUserWithSummary(
            $second,
            Carbon::parse('2026-08-01'),
            Carbon::parse('2026-08-01'),
            ['today' => Carbon::parse('2026-07-15'), 'settings' => $visibleSettings, 'load_created_items' => true],
        );

        app(MonthlyFeeCycleLifecycleService::class)
            ->reconcileFutureInvoicesForSettingsChange($visibleSettings, $hideSettings, Carbon::parse('2026-07-15'));

        $this->assertTrue((bool) $this->activeMonthlyInvoice($second, '2026-08')->oculta);
    }

    public function test_monthly_fee_cycle_reconciliation_respects_registration_date_for_future_projection(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-09-10']);
        $oldSettings = $this->monthlyCycleSettings(['monthly_fee_respect_registration_date' => false]);
        $newSettings = $this->monthlyCycleSettings(['monthly_fee_respect_registration_date' => true]);

        app(MonthlyFeeGenerationService::class)->generateForUserWithSummary(
            $user,
            Carbon::parse('2026-08-01'),
            Carbon::parse('2026-09-01'),
            ['today' => Carbon::parse('2026-07-15'), 'settings' => $oldSettings, 'load_created_items' => true],
        );

        app(MonthlyFeeCycleLifecycleService::class)
            ->reconcileFutureInvoicesForSettingsChange($oldSettings, $newSettings, Carbon::parse('2026-07-15'));

        $this->assertNull($this->activeMonthlyInvoice($user, '2026-08'));
        $this->assertSame('pendente', $this->activeMonthlyInvoice($user, '2026-09')->estado_pagamento);
    }

    public function test_monthly_fee_cycle_reconciliation_preserves_current_past_and_financially_protected_invoices(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-06-01']);
        $oldSettings = $this->monthlyCycleSettings(['monthly_fee_end_month' => 12, 'monthly_fee_generate_months_ahead' => 5]);
        $newSettings = $this->monthlyCycleSettings(['monthly_fee_end_month' => 8, 'monthly_fee_generate_months_ahead' => 1]);

        app(MonthlyFeeGenerationService::class)->generateForUserWithSummary(
            $user,
            Carbon::parse('2026-06-01'),
            Carbon::parse('2026-12-01'),
            ['today' => Carbon::parse('2026-07-15'), 'settings' => $oldSettings, 'load_created_items' => true],
        );

        $june = $this->activeMonthlyInvoice($user, '2026-06');
        $july = $this->activeMonthlyInvoice($user, '2026-07');
        $september = $this->activeMonthlyInvoice($user, '2026-09');
        $october = $this->activeMonthlyInvoice($user, '2026-10');
        $november = $this->activeMonthlyInvoice($user, '2026-11');
        $december = $this->activeMonthlyInvoice($user, '2026-12');

        $september->forceFill(['estado_pagamento' => 'parcial', 'valor_pago' => 10, 'valor_em_aberto' => 30])->save();
        $october->forceFill(['estado_pagamento' => 'pago', 'valor_pago' => 40, 'valor_em_aberto' => 0])->save();
        $payment = Payment::create([
            'user_id' => $user->id,
            'amount' => 5,
            'allocated_amount' => 5,
            'unallocated_amount' => 0,
            'payment_date' => '2026-07-20',
            'source' => Payment::SOURCE_MANUAL,
            'status' => 'confirmed',
        ]);
        PaymentAllocation::create([
            'payment_id' => $payment->id,
            'invoice_id' => $november->id,
            'amount' => 5,
            'status' => PaymentAllocation::STATUS_CONFIRMED,
            'allocated_at' => now(),
        ]);
        FiscalDocumentRequest::create([
            'invoice_id' => $december->id,
            'provider' => FiscalDocumentRequest::PROVIDER_WINTOUCH,
            'document_type' => FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT,
            'status' => FiscalDocumentRequest::STATUS_PENDING,
            'priority' => FiscalDocumentRequest::PRIORITY_NORMAL,
        ]);

        app(MonthlyFeeCycleLifecycleService::class)
            ->reconcileFutureInvoicesForSettingsChange($oldSettings, $newSettings, Carbon::parse('2026-07-15'));

        $this->assertSame('vencido', $june->fresh()->estado_pagamento);
        $this->assertSame('vencido', $july->fresh()->estado_pagamento);
        $this->assertSame('parcial', $september->fresh()->estado_pagamento);
        $this->assertSame('pago', $october->fresh()->estado_pagamento);
        $this->assertSame('pendente', $november->fresh()->estado_pagamento);
        $this->assertSame('pendente', $december->fresh()->estado_pagamento);
    }

    public function test_monthly_fee_cycle_reconciliation_ignores_generation_and_auto_activation_flags(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-07-01']);
        $oldSettings = $this->monthlyCycleSettings([
            'monthly_fee_generation_enabled' => true,
            'monthly_fee_auto_activate_due' => true,
        ]);
        $newSettings = $this->monthlyCycleSettings([
            'monthly_fee_generation_enabled' => false,
            'monthly_fee_auto_activate_due' => false,
        ]);

        app(MonthlyFeeGenerationService::class)->generateForUserWithSummary(
            $user,
            Carbon::parse('2026-08-01'),
            Carbon::parse('2026-08-01'),
            ['today' => Carbon::parse('2026-07-15'), 'settings' => $oldSettings, 'load_created_items' => true],
        );
        $invoice = $this->activeMonthlyInvoice($user, '2026-08');

        $summary = app(MonthlyFeeCycleLifecycleService::class)
            ->reconcileFutureInvoicesForSettingsChange($oldSettings, $newSettings, Carbon::parse('2026-07-15'));

        $this->assertFalse($summary['changed']);
        $this->assertSame(0, $summary['cancelled_count']);
        $this->assertSame('pendente', $invoice->fresh()->estado_pagamento);
    }

    public function test_monthly_fee_cycle_reconciliation_is_idempotent_and_does_not_generate_for_extended_window(): void
    {
        Carbon::setTestNow('2026-07-15 10:00:00');

        $plan = $this->createMonthlyPlan();
        $user = $this->createEligibleUser($plan, ['data_inscricao' => '2026-07-01']);
        $oldSettings = $this->monthlyCycleSettings(['monthly_fee_due_day' => 1, 'monthly_fee_generate_months_ahead' => 1]);
        $newSettings = $this->monthlyCycleSettings(['monthly_fee_due_day' => 15, 'monthly_fee_generate_months_ahead' => 3]);

        app(MonthlyFeeGenerationService::class)->generateForUserWithSummary(
            $user,
            Carbon::parse('2026-08-01'),
            Carbon::parse('2026-08-01'),
            ['today' => Carbon::parse('2026-07-15'), 'settings' => $oldSettings, 'load_created_items' => true],
        );

        $service = app(MonthlyFeeCycleLifecycleService::class);
        $first = $service->reconcileFutureInvoicesForSettingsChange($oldSettings, $newSettings, Carbon::parse('2026-07-15'));
        $second = $service->reconcileFutureInvoicesForSettingsChange($oldSettings, $newSettings, Carbon::parse('2026-07-15'));

        $this->assertSame(1, $first['cancelled_count']);
        $this->assertSame(1, $first['regenerated_count']);
        $this->assertSame(0, $second['cancelled_count']);
        $this->assertSame(0, $second['regenerated_count']);
        $this->assertSame(1, Invoice::query()
            ->where('user_id', $user->id)
            ->where('mes', '2026-08')
            ->where('estado_pagamento', '!=', 'cancelado')
            ->count());
        $this->assertNull($this->activeMonthlyInvoice($user, '2026-09'));
        $this->assertNull($this->activeMonthlyInvoice($user, '2026-10'));
    }

    private function activeMonthlyInvoice(User $user, string $month): ?Invoice
    {
        return Invoice::query()
            ->with('items')
            ->where('user_id', $user->id)
            ->where('mes', $month)
            ->where('tipo', 'mensalidade')
            ->where('estado_pagamento', '!=', 'cancelado')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function monthlyCycleSettings(array $overrides = []): array
    {
        return array_merge([
            'monthly_fee_generation_enabled' => true,
            'monthly_fee_start_month' => 7,
            'monthly_fee_end_month' => 12,
            'monthly_fee_due_day' => 1,
            'monthly_fee_hide_future' => true,
            'monthly_fee_auto_activate_due' => true,
            'monthly_fee_respect_registration_date' => true,
            'monthly_fee_generate_months_ahead' => null,
            'monthly_fee_default_period_mode' => 'financial_cycle',
        ], $overrides);
    }

    private function createMonthlyPlan(float $amount = 40.00, string $designacao = 'Mensalidade Base'): MonthlyFee
    {
        return MonthlyFee::create([
            'designacao' => $designacao,
            'valor' => $amount,
            'ativo' => true,
        ]);
    }

    private function createEligibleUser(MonthlyFee $plan, array $overrides = [], array $financeOverrides = []): User
    {
        $user = User::factory()->create(array_merge([
            'nome_completo' => 'Utilizador Elegivel',
            'email' => 'eligible-' . uniqid() . '@example.com',
            'estado' => 'ativo',
            'data_inscricao' => '2026-05-01',
            'tipo_membro' => ['atleta'],
            'ativo_desportivo' => true,
        ], $overrides));

        DadosFinanceiros::create([
            'user_id' => $user->id,
            'mensalidade_id' => $plan->id,
        ] + $financeOverrides);

        if (($overrides['tipo_membro'][0] ?? null) === 'atleta') {
            $user->userTypes()->sync([$this->findUserTypeId('atleta')]);
        }

        return $user->fresh('dadosFinanceiros');
    }

    private function createUserTypeIfMissing(string $codigo, string $nome): void
    {
        if (UserType::query()->where('codigo', $codigo)->exists()) {
            return;
        }

        UserType::query()->create([
            'codigo' => $codigo,
            'nome' => $nome,
            'descricao' => $nome,
            'ativo' => true,
        ]);
    }

    private function findUserTypeId(string $codigo): string
    {
        return (string) UserType::query()->where('codigo', $codigo)->value('id');
    }

    private function readScheduleEventProperty(object $event, string $property): mixed
    {
        return (fn () => $this->{$property} ?? null)->call($event);
    }

    private function createClubSettings(array $overrides = []): ClubSetting
    {
        return ClubSetting::create(array_merge([
            'nome_clube' => 'Clube Teste',
            'sigla' => 'CT',
            'monthly_fee_generation_enabled' => true,
            'monthly_fee_start_month' => 9,
            'monthly_fee_end_month' => 7,
            'monthly_fee_due_day' => 1,
            'monthly_fee_hide_future' => true,
            'monthly_fee_auto_activate_due' => true,
            'monthly_fee_respect_registration_date' => true,
            'monthly_fee_generate_months_ahead' => null,
            'monthly_fee_default_period_mode' => 'financial_cycle',
        ], $overrides));
    }

    private function createHiddenMonthlyInvoice(User $user, string $month, string $dueDate): Invoice
    {
        return Invoice::create([
            'user_id' => $user->id,
            'data_fatura' => $month . '-01',
            'mes' => $month,
            'data_emissao' => $month . '-01',
            'data_vencimento' => $dueDate,
            'valor_total' => 40,
            'valor_pago' => 0,
            'valor_em_aberto' => 40,
            'oculta' => true,
            'estado_pagamento' => 'pendente',
            'tipo' => 'mensalidade',
            'origem_tipo' => 'manual',
        ]);
    }

    private function createMonthlyInvoiceForLifecycle(User $user, string $month, bool $hidden, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'user_id' => $user->id,
            'data_fatura' => $month . '-01',
            'mes' => $month,
            'data_emissao' => $month . '-01',
            'data_vencimento' => $month . '-01',
            'valor_total' => 40,
            'valor_pago' => 0,
            'valor_em_aberto' => 40,
            'oculta' => $hidden,
            'estado_pagamento' => 'pendente',
            'tipo' => 'mensalidade',
            'origem_tipo' => 'manual',
        ], $overrides));
    }

    private function createCostCenter(string $name): CostCenter
    {
        return CostCenter::query()->create([
            'nome' => $name,
            'codigo' => Str::slug($name) . '-' . Str::lower(Str::random(4)),
            'ativo' => true,
        ]);
    }

    private function attachCostCenter(User $user, CostCenter $center, float $weight): void
    {
        DB::table('centro_custo_user')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'centro_custo_id' => $center->id,
            'peso' => $weight,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
