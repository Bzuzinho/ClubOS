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
        $athlete->setRelation('families', collect([['responsavel' => $family]]));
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
}
