<?php

namespace Tests\Feature\Eventos;

use App\Models\Event;
use App\Models\EventType;
use App\Models\User;
use App\Services\Eventos\EventComponentCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventComponentsTest extends TestCase
{
    use RefreshDatabase;

    private array $event = ['titulo' => 'Masters', 'data_inicio' => '2027-11-28', 'tipo' => 'prova', 'publicos_alvo' => ['todos'], 'estado' => 'agendado'];

    public function test_task_history_is_private_and_scoped_to_the_event(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->post('/eventos', $this->event + ['componentes' => ['bar']])->assertSessionHasNoErrors();
        $event = Event::firstOrFail();
        $url = "/eventos/$event->id/tarefas";
        $task = $this->postJson($url, ['component' => 'bar', 'title' => 'Verificar stock'])->assertOk()->json('0.id');
        $this->postJson($url, ['id' => $task, 'done' => true])->assertOk();
        $this->post('/eventos', $this->event + ['componentes' => ['bar']])->assertSessionHasNoErrors();
        $other = Event::where('id', '!=', $event->id)->firstOrFail();
        $this->postJson("/eventos/$other->id/tarefas", ['id' => $task, 'done' => false])->assertNotFound();
        $this->put("/eventos/$event->id", $this->event + ['componentes' => []])->assertSessionHasNoErrors();
        $this->postJson($url, ['id' => $task, 'done' => false])->assertStatus(422);
        $this->assertNotNull($this->getJson($url)->assertOk()->json('0.completed_at'));
        $this->actingAs(User::factory()->athlete()->create())->getJson($url)->assertForbidden();
    }

    public function test_fee_requires_both_areas_and_removal_requires_confirmation(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->post('/eventos', $this->event + ['taxa_inscricao' => 5, 'componentes' => ['inscricoes']])->assertSessionHasErrors('componentes');
        $this->post('/eventos', $this->event)->assertSessionHasNoErrors();
        $event = Event::firstOrFail();
        $this->assertContains('financeiro', $event->componentes);
        $this->put("/eventos/$event->id", $this->event + ['componentes' => []])->assertSessionHasErrors('componentes');
        $this->put("/eventos/$event->id", $this->event + ['componentes' => [], 'confirmar_desativacao_financeiro' => true])->assertSessionHasNoErrors();
        $this->assertSame([], $event->fresh()->componentes);
    }

    public function test_templates_do_not_rewrite_events(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $url = '/configuracoes/eventos/modelos';
        $this->put($url, ['action' => 'create', 'name' => 'Masters', 'components' => ['clubes']])->assertSessionHasNoErrors();
        $type = EventType::firstOrCreate(['nome' => 'Prova'], ['ativo' => true, 'cor' => '#ffffff']);
        $this->put($url, ['action' => 'assign', 'name' => 'Masters', 'type' => $type->id])->assertSessionHasNoErrors();
        $this->post('/eventos', $this->event)->assertSessionHasNoErrors();
        $this->put($url, ['action' => 'edit', 'name' => 'Masters', 'components' => ['bar']])->assertSessionHasNoErrors();
        $this->assertSame(['clubes'], Event::firstOrFail()->componentes);
        $this->assertSame(['bar'], EventComponentCatalog::initial('prova'));
        $this->put($url, ['action' => 'delete', 'name' => 'Masters'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('event_component_defaults',0);
    }
}
