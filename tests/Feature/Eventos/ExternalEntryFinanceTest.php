<?php

namespace Tests\Feature\Eventos;

use App\Models\Event;
use App\Models\FinancialEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExternalEntryFinanceTest extends TestCase
{
    use RefreshDatabase;

    private string $url;

    private string $finance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create());
        $this->post('/eventos', ['titulo' => 'Masters', 'data_inicio' => '2027-11-28', 'tipo' => 'prova', 'publicos_alvo' => ['todos'], 'estado' => 'agendado', 'componentes' => ['clubes', 'inscricoes', 'financeiro'],
            'taxa_inscricao' => '2.10', 'custo_inscricao_por_prova' => '0.25', 'custo_inscricao_por_salto' => '0.15', 'custo_inscricao_estafeta' => '4.90'])->assertSessionHasNoErrors();
        $this->url = '/eventos/'.Event::firstOrFail()->id;
        $this->finance = $this->url.'/financeiro-externo';
    }

    private function add(string $name, string $kind = 'athlete', ?string $club = null): array
    {
        $list = $this->postJson($this->url.'/externos', ['name' => $name, 'kind' => $kind, 'action' => 'register', 'club_id' => $club])->assertOk()->json('entries');

        return collect($list)->firstWhere('name', $name);
    }

    public function test_team_and_individual_are_distinct_and_relays_count_once(): void
    {
        $club = $this->add('ABC', 'club');
        $a = $this->add('Ana', 'athlete', $club['party_id']);
        $b = $this->add('Bea', 'athlete', $club['party_id']);
        $solo = $this->add('Rita');
        $this->getJson($this->finance)->assertOk()->assertJsonCount(2, 'rows')->assertJsonPath('rows.0.incomplete', true);
        foreach ([$a, $b, $solo] as $entry) {
            $this->postJson($this->finance, ['action' => 'counts', 'entry' => $entry['id'], 'races' => 2, 'starts' => 1])->assertNoContent();
        }
        $this->postJson($this->finance, ['action' => 'counts', 'entry' => $club['id'], 'relays' => 1])->assertNoContent();
        $this->getJson($this->finance)->assertJsonPath('rows.0.expected', 1040)->assertJsonPath('rows.0.incomplete', false)->assertJsonPath('rows.1.expected', 275);
        $this->postJson($this->finance, ['action' => 'counts', 'entry' => $club['id'], 'relays' => -1])->assertUnprocessable();
        $this->actingAs(User::factory()->athlete()->create())->getJson($this->finance)->assertForbidden();
    }

    public function test_partial_receipt_cannot_be_double_counted_and_reversal_is_live(): void
    {
        $a = $this->add('Ana');
        $b = $this->add('Bea');
        $payment = FinancialEntry::create(['tipo' => 'receita', 'data' => '2026-12-01', 'valor' => '5.30', 'valor_pago' => '1.05', 'estado' => 'parcial', 'descricao' => 'Masters']);
        $link = ['action' => 'link', 'entry' => $a['id'], 'payment' => $payment->id];
        $this->getJson($this->finance.'?search=Masters')->assertOk()->assertJsonPath('candidates.0.amount', 105);
        $this->postJson($this->finance, $link)->assertNoContent();
        $this->postJson($this->finance, ['entry' => $b['id']] + $link)->assertConflict();
        $this->postJson($this->url.'/externos', ['action' => 'cancel', 'party_id' => $a['party_id'], 'kind' => 'athlete'])->assertUnprocessable();
        $this->getJson($this->finance)->assertJsonPath('rows.0.paid', 105)->assertJsonPath('rows.0.documents', 0);
        $payment->update(['estado' => 'pago', 'valor_pago' => '5.30']);
        $this->getJson($this->finance)->assertJsonPath('rows.0.paid', 530);
        $payment->update(['estado' => 'cancelado']);
        $id = $this->getJson($this->finance)->assertJsonPath('rows.0.paid', 0)->assertJsonPath('rows.0.receipts.0.receipt', null)->json('rows.0.receipts.0.link');
        $this->postJson($this->finance, ['action' => 'unlink', 'entry' => $a['id'], 'link' => $id])->assertNoContent();
        $this->assertDatabaseCount('financial_entries',1);
        $this->postJson($this->finance,$link)->assertNotFound();
    }
}
