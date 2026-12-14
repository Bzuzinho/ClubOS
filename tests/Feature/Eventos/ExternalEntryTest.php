<?php

namespace Tests\Feature\Eventos;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExternalEntryTest extends TestCase
{
    use RefreshDatabase;

    private function edition(): string
    {
        $this->post('/eventos', ['titulo' => 'Masters', 'data_inicio' => '2027-11-28', 'tipo' => 'prova', 'publicos_alvo' => ['todos'], 'estado' => 'agendado', 'componentes' => ['clubes', 'inscricoes', 'patrocinios']])->assertSessionHasNoErrors();

        return '/eventos/'.Event::orderByDesc('created_at')->firstOrFail()->id;
    }

    public function test_individual_can_also_represent_a_club_in_another_edition(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $first = $this->edition().'/externos';
        $individual = ['kind' => 'athlete', 'action' => 'register', 'name' => 'Ana'];
        $id = $this->postJson($first, $individual)->assertOk()->assertJsonPath('entries.0.club_id', null)->json('entries.0.party_id');
        $this->postJson($first, $individual)->assertUnprocessable();
        $this->travel(2)->seconds();
        $second = $this->edition().'/externos';
        $club = $this->postJson($second, ['kind' => 'club', 'action' => 'register', 'name' => 'CNA'])->assertOk()->json('entries.0.party_id');
        $athlete = ['kind' => 'athlete', 'party_id' => $id, 'club_id' => $club];
        $this->postJson($first, $athlete + ['action' => 'transfer'])->assertUnprocessable();
        $this->postJson($second, $athlete + ['action' => 'register'])->assertOk()->assertJsonPath('entries.0.club_id', $club);
        $this->postJson($second, ['kind' => 'club', 'party_id' => $club, 'action' => 'cancel'])->assertUnprocessable();
        $this->getJson($first)->assertJsonPath('entries.0.club_id', null);
        $this->postJson($second, ['kind' => 'athlete', 'party_id' => $id, 'action' => 'transfer'])->assertOk()->assertJsonPath('entries.0.club_id', null);
        $this->postJson($second, ['kind' => 'club', 'party_id' => $club, 'action' => 'cancel'])->assertOk();
        $this->assertDatabaseCount('users', 1);
        $this->actingAs(User::factory()->athlete()->create())->getJson($first)->assertForbidden();
    }

    public function test_local_document_link_is_scoped_unique_and_reversible(): void
    {
        $actor = User::factory()->admin()->create();
        $this->actingAs($actor);
        $url = $this->edition();
        $entry = $this->postJson($url.'/externos', ['kind' => 'athlete', 'action' => 'register', 'name' => 'Eva'])->assertOk()->json('entries.0');
        $enterprise = (string) Str::uuid();
        $run = (string) Str::uuid();
        $doc = (string) Str::uuid();
        DB::table('wintouch_settings')->insert(['id' => 1, 'encrypted_key' => 'unused', 'enterprise_id' => $enterprise, 'version' => 'v1', 'updated_by' => $actor->id, 'updated_at' => now()]);
        DB::table('wintouch_sync_runs')->insert(['id' => $run, 'enterprise_id' => $enterprise, 'resource' => 'product_documents', 'started_by' => $actor->id, 'completed_at' => now()]);
        DB::table('wintouch_sync_rows')->insert(['run_id' => $run, 'remote_id' => $doc, 'encrypted_data' => Crypt::encryptString('{"DocumentNumber":43}')]);
        $docs = $url.'/documentos-externos';
        $this->getJson($docs.'?number=43')->assertOk()->assertJsonPath('documents.0.id', $doc);
        $link = ['resource' => 'product_documents', 'remote_id' => $doc, 'target' => $entry['id'], 'category' => 'inscricao'];
        $this->postJson($docs, $link)->assertNoContent();
        $this->postJson($docs, $link)->assertConflict();
        $this->postJson($url.'/externos', ['action' => 'cancel', 'party_id' => $entry['party_id'], 'kind' => 'athlete'])->assertUnprocessable();
        $this->postJson($docs, ['unlink' => $this->getJson($docs)->json('documents.0.link.id')])->assertNoContent();
        $sponsor = (string) Str::uuid();
        DB::table('sponsors')->insert(['id' => $sponsor, 'nome' => 'Empresa', 'data_inicio' => '2026-01-01']);
        $this->postJson($docs, array_merge($link, ['category' => 'donativo', 'target' => $sponsor]))->assertNoContent();
        $this->getJson($docs)->assertJsonPath('documents.0.link.sponsor_id', $sponsor)->assertJsonPath('documents.0.link.entry_id', null);
        $this->assertDatabaseCount('wintouch_sync_rows', 1);
        $this->actingAs(User::factory()->athlete()->create())->getJson($docs)->assertForbidden();
    }
}
