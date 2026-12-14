<?php

declare(strict_types=1);

namespace Tests\Feature\Configuracoes;

use App\Models\User;
use App\Services\Financeiro\Wintouch\WintouchReadClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class WintouchSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'bdbd11f8-029f-4d94-8b48-a24d37096616';

    private function payload(string $token): array
    {
        return ['action' => 'connect', 'password' => $token, 'version' => 'v1', 'code' => '0009'];
    }

    public function test_admin_rotates_key_only_after_verification_and_disconnects(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $url = route('configuracoes.wintouch.update');
        $companies = [['Code' => '0009', 'ID' => self::ID]];
        Http::preventStrayRequests();
        Http::fakeSequence()->push($companies)->push('sensitive', 403)->push([])->push([...$companies, ...$companies])->push($companies)->push([]);
        $this->putJson($url, $this->payload('old-secret'))->assertOk()
            ->assertExactJson(['sync' => [], 'active' => true, 'code' => '0009', 'version' => 'v1']);
        $cipher = DB::table('wintouch_settings')->value('encrypted_key');
        self::assertStringNotContainsString('old-secret', $cipher);
        for ($i = 0; $i < 3; $i++) {
            $this->putJson($url, $this->payload('invalid-secret'))->assertStatus(422)
                ->assertDontSee('invalid-secret')->assertDontSee('sensitive');
            self::assertSame($cipher, DB::table('wintouch_settings')->value('encrypted_key'));
        }
        $this->putJson($url, $this->payload('new-secret'))->assertOk();
        $this->get(route('configuracoes'))->assertOk()->assertDontSee('new-secret')->assertDontSee('encrypted_key');
        self::assertSame([], (new WintouchReadClient)->page('entities'));
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'ApiKey new-secret') && $r->hasHeader('x-current-enterprise', self::ID));
        config(['services.wintouch.enabled' => true]);
        $this->putJson($url, ['action' => 'disconnect'])->assertOk()->assertJsonPath('active', false);
        $this->assertDatabaseHas('wintouch_settings', ['encrypted_key' => null, 'enterprise_id' => null]);
        $this->artisan('finance:wintouch-check')->assertFailed();
        Http::assertSentCount(6);
    }

    public function test_non_admin_cannot_change_secret(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create(['perfil' => 'atleta']))
            ->putJson(route('configuracoes.wintouch.update'), $this->payload('fake'))->assertForbidden();
        Http::assertNothingSent();
        $this->assertDatabaseCount('wintouch_settings', 0);
    }
}
