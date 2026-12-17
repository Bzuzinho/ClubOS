<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Contract exercise only. Not registered as a fiscal provider. */
final class ReceiptIssueTrial
{
    public function issue(Factory $http, array $document, string $enterprise, int $cents): array
    {
        if (! app()->runningUnitTests() || ! $http->preventingStrayRequests()) {
            throw new RuntimeException('Emissão disponível apenas nos testes isolados.');
        }
        if ($cents <= 0 || empty($document['ProductDocumentDetails']) || empty($document['Payments'])
            || collect($document['Payments'])->sum(fn ($row) => (int) round($row['Amount'] * 100)) !== $cents) {
            throw new RuntimeException('Pagamento incompatível.');
        }
        $api = fn () => $http->acceptJson()->withoutRedirecting()->timeout(15)
            ->withToken('test-only', 'ApiKey')->withHeaders(['x-current-enterprise' => $enterprise]);
        $url = 'https://gateway.wintouchcloud.com/api/v1/product_documents';
        $response = $api()->post($url, $document);
        $id = $response->json('ID');
        if ($response->status() !== 201 || ! Str::isUuid($id)) {
            throw new RuntimeException('Emissão por confirmar. Não repetir.');
        }
        $saved = $api()->get($url.'/'.$id, ['embed' => 'Payments'])->throw()->json();
        foreach (['EntityID', 'DocumentTypeID', 'DocumentSerieID'] as $field) {
            if (empty($document[$field]) || ($saved[$field] ?? null) !== $document[$field]) {
                throw new RuntimeException('Documento divergente.');
            }
        }
        if (($saved['ID'] ?? null) !== $id || empty($saved['DocumentNumber']) || !empty($saved['DeletedDate'])
            || !empty($saved['IsCancelled']) || collect($saved['Payments'] ?? [])->sum(fn ($p) => (int) round($p['Amount'] * 100)) !== $cents) {
            throw new RuntimeException('Documento não confirmado.');
        }
        $link = $api()->post($url.'/reprint', [
            'DocumentID' => $id, 'IsStandard1ModelFirstPrintCopyChecked' => true, 'SendEmail' => false,
        ])->throw()->json();
        if (! is_string($link) || ! str_starts_with($link, 'https://app.wintouchcloud.com/Download/DownloadFile?')) {
            throw new RuntimeException('Origem do PDF não validada.');
        }
        $pdf = $http->withoutRedirecting()->timeout(15)->get($link)->throw()->body();
        $path = "private/receipt-trials/$id.pdf.enc";
        if (! str_starts_with($pdf, '%PDF-') || ! str_ends_with(trim($pdf), '%%EOF')
            || ! Storage::disk('local')->put($path, Crypt::encryptString($pdf))) {
            throw new RuntimeException('Falha ao arquivar o PDF.');
        }

        return ['id' => $id, 'number' => $saved['DocumentNumber'], 'path' => $path];
    }
}
