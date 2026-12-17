<?php

namespace Tests\Feature\Financeiro;

use App\Models\FiscalDocumentRequest;
use App\Models\User;
use App\Services\Financeiro\Wintouch\ReceiptTrial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReceiptTrialTest extends TestCase
{
    use RefreshDatabase;

    public function test_priority_and_missing_addresses(): void
    {
        $service = new ReceiptTrial();
        $athlete = new User(['email' => 'atleta@bscn.pt']);
        $guardian = new User(['email' => 'adulto@bscn.pt']);
        $family = new User(['email' => 'familia@bscn.pt']);
        $athlete->setRelation('encarregados', collect([$guardian]));
        $athlete->setRelation('families', collect([['ativo' => true, 'responsavel' => $family]]));
        $this->assertSame('atleta@bscn.pt', $service->recipient($athlete)[1]);
        $athlete->email = 'member+fake@local.test';
        $this->assertSame('adulto@bscn.pt', $service->recipient($athlete)[1]);
        $guardian->email = '';
        $this->assertSame('familia@bscn.pt', $service->recipient($athlete)[1]);
        $family->email = 'bad';
        $this->assertNull($service->recipient($athlete)[1]);
    }

    public function test_only_reads_and_delivers_sample_to_operator(): void
    {
        config(['services.wintouch' => ['enabled' => true, 'token' => 'fake', 'scheme' => 'ApiKey',
            'enterprise' => (string) Str::uuid(), 'version' => 'v1'],
            'mail.mailers.smtp' => ['transport' => 'array']]);
        Http::fake(['*' => Http::response([['ID' => (string) Str::uuid()]])]);
        $item = new FiscalDocumentRequest(['provider' => 'wintouch', 'document_type' => 'receipt',
            'status' => 'pending', 'amount' => 25, 'paid_at' => now()]);
        $item->setRelation('user', new User(['email' => 'atleta@bscn.pt']));
        $operator = new User(['email' => 'operador@bscn.pt']);
        $operator->id = (string) Str::uuid();
        $service = new ReceiptTrial();
        $mail = Mail::mailer('smtp')->getSymfonyTransport();
        $preview = $service->run($item, $operator, false);
        $this->assertTrue($preview['connected']);
        $this->assertFalse($preview['customer_check']['identity_matches']);
        $this->assertCount(0, $mail->messages());
        $result = $service->run($item, $operator, true);
        $this->assertCount(1, $mail->messages());
        $message = $mail->messages()->first()->getOriginalMessage();
        $this->assertCount(1, $message->getTo());
        $this->assertSame($operator->email, $message->getTo()[0]->getAddress());
        $pdf = base64_decode($result['pdf']);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('SEM VALOR FISCAL', $pdf);
        $this->assertSame($pdf, $message->getAttachments()[0]->getBody());
        $this->assertSame('pending', $item->status);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_issue_confirm_and_archive_with_isolated_http(): void
    {
        $disk = \Illuminate\Support\Facades\Storage::fake('local');
        $id = (string) Str::uuid();
        $url = 'https://gateway.wintouchcloud.com/api/v1/product_documents';
        $link = 'https://app.wintouchcloud.com/Download/DownloadFile?fileName=test.pdf';
        $pdf = (new ReceiptTrial())->sample(25);
        $document = ['EntityID' => (string) Str::uuid(), 'DocumentTypeID' => (string) Str::uuid(),
            'DocumentSerieID' => (string) Str::uuid(), 'Payments' => [['Amount' => 25, 'PaymentMethodID' => (string) Str::uuid()]],
            'ProductDocumentDetails' => [['ProductID' => (string) Str::uuid(), 'UnitPriceWithVAT' => 25,
                'ProductDocumentDetailsDimensions' => [['Quantity' => 1]]]]];
        $http = new \Illuminate\Http\Client\Factory();
        $http->preventStrayRequests()->fake([
            $url => Http::response(['ID' => $id], 201),
            $url.'/'.$id.'*' => Http::response($document + ['ID' => $id, 'DocumentNumber' => 123]),
            $url.'/reprint' => Http::response(json_encode($link)),
            $link => Http::response($pdf),
        ]);
        $result = (new \App\Services\Financeiro\Wintouch\ReceiptIssueTrial())->issue($http, $document, (string) Str::uuid(), 2500);
        $this->assertSame(123, $result['number']);
        $this->assertSame($pdf, \Illuminate\Support\Facades\Crypt::decryptString($disk->get($result['path'])));
        $http->assertSentCount(4);
        $http->assertSent(fn ($request) => $request->url() === $url.'/reprint' && $request['SendEmail'] === false);
    }
}
