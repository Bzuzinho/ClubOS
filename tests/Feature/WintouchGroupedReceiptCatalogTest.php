<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Financeiro\Wintouch\GroupedReceiptCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class WintouchGroupedReceiptCatalogTest extends TestCase
{
    use RefreshDatabase;

    private string $enterprise;
    private array $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->enterprise = (string) Str::uuid();
        config(['services.wintouch' => ['enabled' => true, 'token' => 'fake-token', 'scheme' => 'Bearer', 'enterprise' => $this->enterprise, 'version' => 'v1']]);
        $row = fn (array $fields) => ['ID' => (string) Str::uuid()] + $fields;
        $type = $row(['Code' => 'FATREC', 'IsEnabled' => true]);
        $this->catalog = [
            'enterprises' => [['ID' => $this->enterprise]],
            'products' => [
                $row(['Name' => ' Mensalidade ', 'Code' => 'M']),
                $row(['Name' => 'INSCRIÇÃO', 'Code' => 'I']),
                $row(['Name' => 'Donativo', 'Code' => 'D']),
                $row(['Name' => 'Donativo antigo', 'Code' => 'DA']),
            ],
            'document_types' => [$type],
            'document_series' => [
                $row(['DocumentTypeID' => $type['ID'], 'SerieID' => '2026']),
                $row(['DocumentTypeID' => (string) Str::uuid(), 'SerieID' => '2026']),
            ],
        ];
    }

    private function fakeCatalog(): void
    {
        Http::fake(function ($request) {
            $resource = basename(parse_url($request->url(), PHP_URL_PATH));

            return Http::response(array_slice($this->catalog[$resource], (int) $request['skip'], (int) $request['limit']));
        });
    }

    public function test_resolves_only_unique_exact_articles_and_explicit_series_without_writes(): void
    {
        $this->fakeCatalog();
        $mapping = app(GroupedReceiptCatalog::class)->resolve('FATREC', '2026');
        self::assertSame([
            'Mensalidade' => $this->catalog['products'][0]['ID'],
            'Inscrição' => $this->catalog['products'][1]['ID'],
            'Donativo' => $this->catalog['products'][2]['ID'],
        ], $mapping['products']);
        self::assertSame($this->catalog['document_types'][0]['ID'], $mapping['document_type_id']);
        self::assertSame($this->catalog['document_series'][0]['ID'], $mapping['document_series_id']);
        $this->artisan('finance:wintouch-check --grouped --document-code=FATREC --series-code=2026')
            ->expectsOutputToContain('Não autoriza emissão')
            ->doesntExpectOutputToContain('fake-token')->assertSuccessful();
        Http::assertSentCount(7);
        foreach (Http::recorded() as [$request]) {
            self::assertSame('GET', $request->method());
        }
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('fiscal_document_requests', 0);
    }

    public function test_rejects_duplicate_article_on_later_page(): void
    {
        while (count($this->catalog['products']) < 100) {
            $this->catalog['products'][] = ['ID' => (string) Str::uuid(), 'Name' => 'Outro', 'Code' => 'O'];
        }
        $this->catalog['products'][] = ['ID' => (string) Str::uuid(), 'Name' => 'DONATIVO', 'Code' => 'D2'];
        $this->fakeCatalog();
        $this->artisan('finance:wintouch-check --grouped --document-code=FATREC --series-code=2026')
            ->expectsOutputToContain('Donativo')->assertFailed();
        Http::assertSentCount(3);
    }

    public function test_missing_article_never_falls_back_to_similar_name(): void
    {
        unset($this->catalog['products'][2]);
        $this->catalog['products'] = array_values($this->catalog['products']);
        $this->fakeCatalog();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Donativo');
        app(GroupedReceiptCatalog::class)->resolve('FATREC', '2026');
    }

    public function test_disabled_type_and_unrelated_series_are_rejected(): void
    {
        $this->fakeCatalog();
        $this->catalog['document_types'][0]['IsEnabled'] = false;
        $this->artisan('finance:wintouch-check --grouped --document-code=FATREC --series-code=2026')
            ->expectsOutputToContain('Tipo fiscal')->assertFailed();
        $this->catalog['document_types'][0]['IsEnabled'] = true;
        array_shift($this->catalog['document_series']);
        $this->artisan('finance:wintouch-check --grouped --document-code=FATREC --series-code=2026')
            ->expectsOutputToContain('Série ausente')->assertFailed();
    }

    public function test_repeated_page_cannot_prove_catalog_uniqueness(): void
    {
        $rows = array_map(fn ($i) => ['ID' => (string) Str::uuid(), 'Name' => 'Outro '.$i], range(1, 100));
        Http::fake(fn () => Http::response($rows));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('registos repetidos');
        app(GroupedReceiptCatalog::class)->resolve('FATREC', '2026');
    }

    public function test_series_must_be_explicit_and_receipt_type_supported(): void
    {
        Http::fake();
        foreach ([['FR', ''], ['FT', '2026']] as [$type, $series]) {
            try {
                app(GroupedReceiptCatalog::class)->resolve($type, $series);
                self::fail('Tipo ou série não validados');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('série explícita', $error->getMessage());
            }
        }
        Http::assertNothingSent();
    }
}
