<?php

namespace Tests\Feature\Financeiro;

use App\Models\DadosPessoais;
use App\Models\FiscalDocumentRequest;
use App\Models\User;
use App\Services\Financeiro\Wintouch\ReceiptCustomerCheck;
use App\Services\Financeiro\Wintouch\WintouchReadClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReceiptCustomerCheckTest extends TestCase
{
    private function request(string $nif = '123456789', string $snapshotNif = '123456789'): FiscalDocumentRequest
    {
        $member = new User(['name' => 'Nome login']);
        $member->setRelation('dadosPessoais', new DadosPessoais(['nome_completo' => 'João da Silva', 'nif' => $nif]));
        $request = new FiscalDocumentRequest(['customer_name' => 'João da Silva', 'customer_tax_number' => $snapshotNif]);
        $request->setRelation('user', $member);
        $request->setRelation('invoice', null);

        return $request;
    }

    private function client(): WintouchReadClient
    {
        return new WintouchReadClient([
            'enabled' => true, 'token' => 'fake', 'scheme' => 'ApiKey',
            'enterprise' => (string) Str::uuid(), 'version' => 'v1',
        ]);
    }

    private function entity(string $nif = '123456789', string $name = 'JOAO DA SILVA', bool $client = true): array
    {
        return ['ID' => (string) Str::uuid(), 'Code' => 'C012', 'Name' => $name, 'VATNumber' => $nif, 'IsClient' => $client];
    }

    public function test_unique_name_and_nif_match_after_complete_live_read(): void
    {
        Http::preventStrayRequests()->fake(['https://gateway.wintouchcloud.com/api/v1/entities*' => Http::response([$this->entity('PT123456789')])]);
        $result = app(ReceiptCustomerCheck::class)->check($this->request(), $this->client());

        $this->assertTrue($result['identity_matches']);
        $this->assertSame('matched', $result['status']);
        $this->assertSame('C012', $result['wintouch'][0]['code']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET');
    }

    public function test_duplicate_nif_on_second_page_blocks_even_if_one_name_matches(): void
    {
        $rows = [$this->entity()];
        for ($i = 0; $i < 99; $i++) {
            $rows[] = $this->entity('234567890', 'Outro');
        }
        Http::preventStrayRequests()->fake([
            'https://gateway.wintouchcloud.com/api/v1/entities*' => Http::sequence()->push($rows)->push([$this->entity('123456789', 'Outro')]),
        ]);

        $result = app(ReceiptCustomerCheck::class)->check($this->request(), $this->client());

        $this->assertFalse($result['identity_matches']);
        $this->assertSame('ambiguous', $result['status']);
        Http::assertSentCount(2);
    }

    public function test_same_nif_different_name_and_same_name_different_nif_are_not_matches(): void
    {
        Http::preventStrayRequests()->fake([
            'https://gateway.wintouchcloud.com/api/v1/entities*' => Http::sequence()
                ->push([$this->entity('123456789', 'Outra pessoa')])
                ->push([$this->entity('234567890')])
                ->push([$this->entity('123456789', 'JOAO DA SILVA', false)]),
        ]);
        $service = app(ReceiptCustomerCheck::class);
        $this->assertSame('name_mismatch', $service->check($this->request(), $this->client())['status']);
        $this->assertSame('tax_mismatch', $service->check($this->request(), $this->client())['status']);
        $this->assertSame('not_found', $service->check($this->request(), $this->client())['status']);
    }

    public function test_absent_generic_or_changed_local_nif_stops_before_external_lookup(): void
    {
        Http::preventStrayRequests()->fake();
        $service = app(ReceiptCustomerCheck::class);
        $this->assertSame('missing_local_data', $service->check($this->request('999999990'), $this->client())['status']);
        $this->assertSame('local_mismatch', $service->check($this->request('123456789', '234567890'), $this->client())['status']);
        Http::assertNothingSent();
    }

    public function test_api_failure_after_candidate_never_confirms_identity(): void
    {
        $rows = [$this->entity()];
        for ($i = 0; $i < 99; $i++) {
            $rows[] = $this->entity('234567890', 'Outro');
        }
        Http::preventStrayRequests()->fake([
            'https://gateway.wintouchcloud.com/api/v1/entities*' => Http::sequence()->push($rows)->push([], 503),
        ]);

        $result = app(ReceiptCustomerCheck::class)->check($this->request(), $this->client());
        $this->assertFalse($result['identity_matches']);
        $this->assertSame('unavailable', $result['status']);
    }
}
