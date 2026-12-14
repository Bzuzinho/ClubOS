<?php

declare(strict_types=1);

namespace Tests\Feature\Configuracoes;

use App\Models\User;
use App\Services\Financeiro\Wintouch\WintouchReadClient;
use App\Services\Financeiro\Wintouch\WintouchSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WintouchSyncTest extends TestCase
{
    use RefreshDatabase;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $this->url = route('configuracoes.wintouch.sync');
        DB::table('wintouch_settings')->insert([
            'id' => 1, 'enterprise_id' => Str::uuid(), 'enterprise_code' => '003',
            'encrypted_key' => Crypt::encryptString('test-key'), 'version' => 'v1',
            'updated_by' => $user->getKey(), 'updated_at' => now(),
        ]);
    }

    public function test_all_resources_use_get_and_repeated_runs_replace_only_the_completed_index(): void
    {
        $row = ['ID' => (string) Str::uuid(), 'Name' => 'TestName', 'IsClient' => true, 'DocumentTypeID' => (string) Str::uuid(), 'Notes' => 'private'];
        Http::fake(fn () => Http::response([$row]));
        foreach (WintouchReadClient::RESOURCES as $resource) {
            for ($n = 0; $n < 2; $n++) {
                $this->postJson($this->url, compact('resource') + ['offset' => 0])->assertOk()
                    ->assertJson(['done' => true, 'stored' => 1])->assertDontSee('TestName');
            }
        }
        foreach (Http::recorded() as [$request]) {
            self::assertSame('GET', $request->method());
        }
        self::assertCount(6, WintouchSettings::status()['sync']);
        $this->assertDatabaseCount('wintouch_sync_rows', 6);
        $this->assertDatabaseCount('wintouch_sync_runs', 6);
        foreach (DB::table('wintouch_sync_rows')->pluck('encrypted_data') as $value) {
            self::assertStringNotContainsString('TestName', $value);
            self::assertStringNotContainsString('private', Crypt::decryptString($value));
        }
    }

    public function test_repeated_page_preserves_the_previous_complete_read_and_foreign_cursor_is_rejected(): void
    {
        $page = array_map(fn ($i) => ['ID' => (string) Str::uuid(), 'IsClient' => $i !== 1, 'Name' => 'Sample'], range(1, 50));
        Http::fakeSequence()->push([$page[1]])->push($page)->push($page)->push('private', 403)->push([]);
        $data = ['resource' => 'entities', 'offset' => 0];
        $this->postJson($this->url, $data)->assertOk();
        $result = $this->postJson($this->url, $data)->assertOk()->assertJson(['done' => false, 'stored' => 49])->json();
        $next = ['run' => $result['run'], 'resource' => 'entities', 'offset' => 50];
        $this->postJson($this->url, ['resource' => 'products'] + $next)->assertStatus(409);
        $this->postJson($this->url, $next)->assertStatus(502);
        $this->postJson($this->url, $next)->assertStatus(502)->assertDontSee('private');
        self::assertSame(1, WintouchSettings::status()['sync']['entities']->stored);
        $this->postJson($this->url, $next)->assertOk()->assertJson(['done' => true, 'stored' => 49]);
        $this->postJson($this->url, $next)->assertStatus(409);
        $this->assertDatabaseCount('wintouch_sync_rows', 49);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'entities?limit=50&skip=50'));
    }

    public function test_denies_unknown_resources_disabled_connection_and_non_admin(): void
    {
        Http::fake();
        $data = ['resource' => 'entities', 'offset' => 0];
        $this->postJson($this->url, ['resource' => 'other'] + $data)->assertStatus(422);
        DB::table('wintouch_settings')->update(['encrypted_key' => null]);
        $this->postJson($this->url, $data)->assertStatus(409);
        $this->actingAs(User::factory()->create(['perfil' => 'atleta']))->postJson($this->url, $data)->assertForbidden();
        Http::assertNothingSent();
    }
}
