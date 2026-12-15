<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class WintouchReadClient
{
    public function __construct(#[\SensitiveParameter] private readonly ?array $override = null) {}

    public function enterpriseId(): ?string
    {
        return ($this->override ?? WintouchSettings::configuration())['enterprise'] ?? null;
    }

    public const RESOURCES = ['entities', 'products', 'document_types', 'document_series', 'product_documents', 'settlement_documents'];

    /** @return list<array<string,mixed>> */
    public function page(string $resource, int $limit = 25, int $skip = 0): array
    {
        return $this->read($resource, $limit, $skip, null);
    }

    public function document(string $id): array
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Identificador inválido.');
        }

        return $this->read('product_documents', 1, 0, $id);
    }

    private function read(string $resource, int $limit, int $skip, ?string $document): array
    {
        $config = $this->override ?? WintouchSettings::configuration();
        if (($config['enabled'] ?? false) !== true) {
            throw new RuntimeException('Consulta Wintouch desativada.');
        }

        if (! in_array($resource, ['enterprises', ...self::RESOURCES], true)
            || $limit < 1 || $limit > 100 || $skip < 0) {
            throw new RuntimeException('Recurso ou paginação inválidos.');
        }

        $token = $config['token'] ?? null;
        $scheme = $config['scheme'] ?? null;
        $version = $config['version'] ?? null;
        if (! is_string($token) || ! preg_match('/^[!-~]+$/D', $token)
            || ! in_array($scheme, ['Bearer', 'ApiKey'], true)
            || ! in_array($version, ['1', 'v1'], true)) {
            throw new RuntimeException('Verifique a versão e a autenticação Wintouch.');
        }

        $headers = [];
        if ($resource !== 'enterprises') {
            $id = $config['enterprise'] ?? null;
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new RuntimeException('Identificador de empresa inválido.');
            }
            $headers['x-current-enterprise'] = $id;
        }

        try {
            $response = Http::acceptJson()->asJson()->withToken($token, $scheme)
                ->withHeaders($headers)->withoutRedirecting()->connectTimeout(4)->timeout(12)
                ->get("https://gateway.wintouchcloud.com/api/{$version}/{$resource}".($document ? "/".$document : ""), $document ? [
                    'embed' => 'Product_Document_Details.Product,Payments',
                ] : compact('limit', 'skip'));
        } catch (Throwable) {
            throw new RuntimeException('Não foi possível contactar o Wintouch.');
        }

        if (! $response->ok()) {
            throw new RuntimeException('Consulta Wintouch recusada. HTTP '.$response->status());
        }

        $rows = json_decode($response->body());
        if ($document) {
            if (! is_object($rows) || strtolower((string) ($rows->ID ?? '')) !== strtolower($document)) {
                throw new RuntimeException('O documento devolvido não corresponde ao pedido.');
            }

            return json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        }

        if (! is_array($rows) || count($rows) > $limit) {
            throw new RuntimeException('Formato ou dimensão inesperados na resposta Wintouch.');
        }

        foreach ($rows as $row) {
            if (! is_object($row) || ! is_string($row->ID ?? null) || ! Str::isUuid($row->ID)) {
                throw new RuntimeException('Registo Wintouch sem identificador válido.');
            }
        }

        return json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
    }
}
