<?php

namespace Tests\Feature\Dashboard;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\BankStatement;
use App\Models\FiscalDocumentRequest;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GroupedFiscalReviewDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_occurrence_per_payment_with_exact_fiscal_request_and_live_resolution(): void
    {
        $admin = User::factory()->admin()->create();
        $athlete = User::factory()->athlete()->create(['nome_completo' => 'Atleta de teste']);
        $this->inertiaGetAs($admin, '/dashboard?mode=admin')
            ->assertOk()->assertJsonPath('props.fiscalReviews.total', 0);

        $payment = $this->payment($athlete, 1);
        $requests = collect([30, 20])->map(function ($amount) use ($athlete, $payment) {
            $invoice = Invoice::query()->create([
                'user_id' => $athlete->id, 'mes' => 'Maio 2026',
                'data_fatura' => '2026-05-01', 'data_emissao' => '2026-05-01',
                'data_vencimento' => '2026-05-07', 'valor_total' => $amount,
                'estado_pagamento' => 'pago', 'tipo' => 'mensalidade', 'oculta' => false,
            ]);
            PaymentAllocation::query()->create([
                'payment_id' => $payment->id, 'invoice_id' => $invoice->id,
                'amount' => $amount, 'status' => PaymentAllocation::STATUS_CONFIRMED,
            ]);

            // The invoice observer already synchronizes its fiscal request.
            // Reuse it instead of inserting a second request for the same obligation.
            $request = FiscalDocumentRequest::query()
                ->where('invoice_id', $invoice->id)
                ->where('provider', FiscalDocumentRequest::PROVIDER_WINTOUCH)
                ->where('document_type', FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT)
                ->sole();
            $request->update([
                'bank_statement_id' => $payment->bank_statement_id,
                'status' => FiscalDocumentRequest::STATUS_PENDING,
                'paid_at' => '2026-05-05',
            ]);

            return $request;
        });
        $this->assertSame(2, FiscalDocumentRequest::query()->whereIn('invoice_id', $requests->pluck('invoice_id'))->count());
        $first = $requests->sortBy('id')->first();
        $url = route('financeiro.index', ['tab' => 'emissao-fiscal', 'fiscal_request' => $first->id]);
        $this->inertiaGetAs($admin, '/dashboard?mode=admin')
            ->assertOk()
            ->assertJsonPath('props.fiscalReviews.total', 1)
            ->assertJsonCount(1, 'props.fiscalReviews.items')
            ->assertJsonPath('props.fiscalReviews.items.0.entity', 'Atleta de teste')
            ->assertJsonPath('props.fiscalReviews.items.0.amount_cents', 5500)
            ->assertJsonPath('props.fiscalReviews.items.0.title', 'Composição fiscal alterada')
            ->assertJsonPath('props.fiscalReviews.items.0.url', $url)
            ->assertDontSee('private-test-sentinel');

        $this->inertiaGetAs($admin, $url)->assertOk()
            ->assertJsonPath('props.focusedFiscalRequestId', $first->id)
            ->assertJsonPath('props.focusedFiscalRequest.id', $first->id);

        // The workflow owns the state. Once it resolves the review, the Dashboard has no stale copy.
        $payment->update(['metadata' => ['grouped_fiscal_issue' => ['state' => 'completed']]]);
        $this->inertiaGetAs($admin, '/dashboard?mode=admin')
            ->assertOk()->assertJsonPath('props.fiscalReviews.total', 0);
    }

    public function test_pagination_bank_fallback_and_exclusion_of_non_terminal_states(): void
    {
        $admin = User::factory()->admin()->create();
        $athlete = User::factory()->athlete()->create();
        foreach (range(1, 6) as $index) {
            $this->payment($athlete, $index);
        }
        $this->payment($athlete, 7)->update(['metadata' => ['grouped_fiscal_issue' => ['state' => 'retrying']]]);
        $this->payment($athlete, 8)->update(['metadata' => ['receipt_import_item_id' => 'already-archived', 'grouped_fiscal_issue' => ['state' => 'needs_review']]]);

        $this->inertiaGetAs($admin, '/dashboard?mode=admin')->assertOk()
            ->assertJsonPath('props.fiscalReviews.total', 6)
            ->assertJsonCount(5, 'props.fiscalReviews.items');
        $response = $this->inertiaGetAs($admin, '/dashboard?mode=admin&fiscal_review_page=2')->assertOk()
            ->assertJsonPath('props.fiscalReviews.total', 6)
            ->assertJsonCount(1, 'props.fiscalReviews.items')
            ->assertJsonPath('props.fiscalReviews.next_url', null);
        $this->assertStringContainsString('bank_statement_id=', $response->json('props.fiscalReviews.items.0.url'));
        $this->assertStringContainsString('bank_date=2026-05-05', $response->json('props.fiscalReviews.items.0.url'));
    }

    public function test_admin_portal_without_financial_authority_does_not_expose_values(): void
    {
        $athlete = User::factory()->athlete()->create();
        $this->payment($athlete, 1);
        $staff = User::factory()->create(['perfil' => 'user', 'tipo_membro' => ['socio']]);
        $type = UserType::query()->create(['codigo' => 'review-lookalike', 'nome' => 'Administrador', 'ativo' => true]);
        $staff->userTypes()->attach($type->id);
        $this->inertiaGetAs($staff, '/dashboard?mode=admin')->assertOk()
            ->assertJsonPath('props.fiscalReviews', null)
            ->assertJsonPath('props.stats.monthlyRevenue', null);
        $this->inertiaGetAs($staff, route('financeiro.index', [
            'tab' => 'emissao-fiscal', 'fiscal_request' => (string) \Illuminate\Support\Str::uuid(),
        ]))->assertForbidden();
    }

    private function payment(User $athlete, int $index): Payment
    {
        $bank = BankStatement::query()->create([
            'conta' => 'test-account', 'data_movimento' => '2026-05-05',
            'descricao' => 'Transferência de teste '.$index, 'referencia' => 'test-'.$index,
            'valor' => 55, 'conciliado' => true, 'valor_conciliado' => 55,
            'valor_por_conciliar' => 0, 'conciliacao_status' => 'reconciled',
        ]);

        return Payment::query()->create([
            'user_id' => $athlete->id, 'bank_statement_id' => $bank->id,
            'amount' => 55, 'allocated_amount' => 50, 'unallocated_amount' => 5,
            'payment_date' => '2026-05-05', 'source' => Payment::SOURCE_BANK_STATEMENT,
            'status' => Payment::STATUS_CONFIRMED,
            'metadata' => ['grouped_fiscal_issue' => [
                'state' => 'needs_review', 'reason' => 'approval_changed_before_submission',
                'attempts' => 0, 'private_data' => 'private-test-sentinel',
            ]],
        ]);
    }

    private function inertiaGetAs(User $user, string $uri)
    {
        $inertiaVersion = app(HandleInertiaRequests::class)->version(request());

        return $this->actingAs($user)->withHeaders([
            'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Version' => (string) $inertiaVersion,
        ])->get($uri);
    }
}
