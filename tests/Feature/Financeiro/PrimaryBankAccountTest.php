<?php

namespace Tests\Feature\Financeiro;

use App\Models\BankStatement;
use App\Models\CostCenter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrimaryBankAccountTest extends TestCase
{
    use RefreshDatabase;

    private function row(array $overrides = []): array
    {
        $center = CostCenter::query()->firstOrCreate(['codigo' => 'CC-PRIMARY'], [
            'nome' => 'Centro Banco', 'tipo' => 'departamento', 'ativo' => true,
        ]);
        return array_merge([
            'conta' => null, 'data_movimento' => '2026-09-10',
            'descricao' => 'Transferencia de teste', 'valor' => 30,
            'centro_custo_id' => $center->id,
        ], $overrides);
    }

    public function test_default_account_is_used_for_missing_manual_and_imported_rows_but_not_explicit_accounts(): void
    {
        config(['banking.primary_statement_account' => 'bscn-principal']);
        $admin = User::factory()->admin()->create();
        $row = $this->row();
        $this->actingAs($admin)->postJson(route('financeiro.extratos.store'), $row)->assertOk();
        $this->assertDatabaseHas('bank_statements', ['descricao' => $row['descricao'], 'conta' => 'bscn-principal']);

        $this->actingAs($admin)->postJson(route('financeiro.extratos.bulk'), ['extratos' => [
            $this->row(['descricao' => 'Bulk sem conta', 'conta' => '']),
            $this->row(['descricao' => 'Bulk outra conta', 'conta' => 'outra-conta']),
        ]])->assertOk();
        $this->assertDatabaseHas('bank_statements', ['descricao' => 'Bulk sem conta', 'conta' => 'bscn-principal']);
        $this->assertDatabaseHas('bank_statements', ['descricao' => 'Bulk outra conta', 'conta' => 'outra-conta']);
        $this->actingAs($admin)->postJson(route('financeiro.extratos.store'), array_merge($row, ['conta' => 'bscn-principal']))->assertStatus(422);
    }

    public function test_assignment_is_dry_run_by_default_and_preserves_every_other_column(): void
    {
        config(['banking.primary_statement_account' => 'bscn-principal']);
        $statement = BankStatement::create($this->row([
            'saldo' => 50, 'conciliado' => true, 'valor_conciliado' => 30,
            'valor_por_conciliar' => 0, 'conciliacao_status' => 'reconciled',
        ]));
        $original = $statement->fresh()->getAttributes();

        $this->artisan('finance:assign-primary-bank-account')->assertSuccessful();
        $this->assertNull($statement->fresh()->conta);
        $this->artisan('finance:assign-primary-bank-account', ['--apply' => true])->assertSuccessful();
        $this->assertSame(array_merge($original, ['conta' => 'bscn-principal']), $statement->fresh()->getAttributes());
        $this->artisan('finance:assign-primary-bank-account', ['--apply' => true])->expectsOutput('Movimentos atualizados: 0')->assertSuccessful();
    }

    public function test_assignment_refuses_when_another_account_is_present(): void
    {
        config(['banking.primary_statement_account' => 'bscn-principal']);
        $missing = BankStatement::create($this->row());
        BankStatement::create($this->row(['conta' => 'outra-conta', 'descricao' => 'Outra origem']));

        $this->artisan('finance:assign-primary-bank-account', ['--apply' => true])->assertFailed();
        $this->assertNull($missing->fresh()->conta);
    }
}
