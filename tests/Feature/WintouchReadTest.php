<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Financeiro\Wintouch\WintouchReadClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class WintouchReadTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'bdbd11f8-029f-4d94-8b48-a24d37096616';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.wintouch' => ['enabled' => true, 'token' => 'fake-token', 'scheme' => 'Bearer', 'enterprise' => self::ID, 'version' => 'v1']]);
    }

    public function test_disabled_and_invalid_config_never_send(): void
    {
        Http::fake();
        $config = config('services.wintouch');
        foreach (['enabled' => false, 'version' => '../', 'token' => "bad\r\nheader", 'scheme' => 'Basic', 'enterprise' => '0653'] as $key => $value) {
            config(['services.wintouch' => [$key => $value] + $config]);
            try {
                (new WintouchReadClient)->page('entities');
                self::fail('Configuração inválida aceite');
            } catch (RuntimeException $error) {
                self::assertStringNotContainsString('fake-token', $error->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_commercial_check_is_get_only_and_private(): void
    {
        Http::fake(fn () => Http::response([['ID' => self::ID, 'Name' => 'PrivateName']]));
        $this->artisan('finance:wintouch-check --commercial')->doesntExpectOutputToContain('PrivateName')->doesntExpectOutputToContain('fake-token')->assertSuccessful();
        Http::assertSentCount(7);
        foreach (Http::recorded() as $i => [$request]) {
            $resource = ['enterprises', 'entities', 'products', 'document_types', 'document_series', 'product_documents', 'settlement_documents'][$i];
            self::assertSame('GET', $request->method());
            self::assertSame('https://gateway.wintouchcloud.com/api/v1/'.$resource.'?limit='.($i ? 1 : 100).'&skip=0', $request->url());
            self::assertTrue($request->hasHeader('Authorization', 'Bearer fake-token'));
            self::assertSame($i ? [self::ID] : [], $request->header('x-current-enterprise'));
        }
    }

    public function test_unavailable_company_blocks_all_commercial_reads(): void
    {
        Http::fake(fn () => Http::response([]));
        $this->artisan('finance:wintouch-check --commercial')->assertFailed();
        Http::assertSentCount(1);
    }

    public function test_paging_and_explicit_api_key(): void
    {
        config(['services.wintouch.scheme' => 'ApiKey', 'services.wintouch.version' => '1']);
        Http::fake(fn () => Http::response([['ID' => self::ID]]));
        self::assertSame([['ID' => self::ID]], (new WintouchReadClient)->page('entities', 5, 10));
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'ApiKey fake-token') && str_ends_with($r->url(), '/api/1/entities?limit=5&skip=10'));
    }

    public function test_rejects_unexpected_responses_and_does_not_follow_redirects(): void
    {
        Http::fakeSequence()->push('private', 302, ['Location' => 'https://example.org'])->push('private', 403)->push('{}')->push([['Name' => 'private']])->push('invalid');
        for ($i = 0; $i < 5; $i++) {
            $this->artisan('finance:wintouch-check')->doesntExpectOutputToContain('private')->assertFailed();
        }
        Http::assertSentCount(5);
    }

    public function test_rejects_unlisted_routes_and_invalid_pages(): void
    {
        Http::fake();
        foreach ([['product_documents/reprint', 1, 0], ['entities', 0, 0], ['entities', 101, 0], ['products', 1, -1]] as $args) {
            try {
                (new WintouchReadClient)->page(...$args);
                self::fail('Pedido inválido aceite');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('inválidos', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }
}
