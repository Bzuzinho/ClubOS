<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Read-only mapping of the club's receipt articles to the current catalog.
 * This is not a fiscal authorization or proof of remote idempotency.
 */
final class GroupedReceiptCatalog
{
    private const ARTICLES = ['Mensalidade', 'Inscrição', 'Donativo'];

    public function __construct(private readonly WintouchReadClient $client) {}

    /** @return array{products: array<string, string>, document_type_id: string, document_series_id: string} */
    public function resolve(string $documentCode, string $seriesCode): array
    {
        $documentCode = strtoupper(trim($documentCode));
        $seriesCode = trim($seriesCode);
        // Only the product-document receipt codes already recognized by ClubOS.
        if (! in_array($documentCode, ['FR', 'FATREC'], true) || $seriesCode === '') {
            throw new RuntimeException('Indique um tipo de fatura-recibo e uma série explícita.');
        }

        $enterprise = $this->client->enterpriseId();
        if (! is_string($enterprise) || ! Str::isUuid($enterprise)) {
            throw new RuntimeException('Empresa Wintouch não configurada.');
        }

        $products = $this->completeCatalog('products', $enterprise);
        if (array_filter($products, fn ($row) => $this->name($row['Name'] ?? null) === '')) {
            throw new RuntimeException('Catálogo de artigos com nomes incompletos.');
        }
        $mapping = [];
        foreach (self::ARTICLES as $article) {
            $matches = array_values(array_filter($products, fn ($row) => $this->name($row['Name'] ?? null) === $this->name($article)));
            if (count($matches) !== 1 || ! is_string($matches[0]['Code'] ?? null) || trim($matches[0]['Code']) === ''
                || (array_key_exists('IsEnabled', $matches[0]) && ! in_array($matches[0]['IsEnabled'], [true, 1], true))) {
                throw new RuntimeException('Artigo ausente, incompleto ou ambíguo: '.$article.'.');
            }
            $mapping[$article] = $matches[0]['ID'];
        }
        $types = $this->completeCatalog('document_types', $enterprise);
        if (array_filter($types, fn ($row) => $this->name($row['Code'] ?? null) === '')) {
            throw new RuntimeException('Catálogo de tipos fiscais com códigos incompletos.');
        }
        $matches = array_values(array_filter($types, fn ($row) => $this->name($row['Code'] ?? null) === Str::lower($documentCode)));
        if (count($matches) !== 1 || ! in_array($matches[0]['IsEnabled'] ?? null, [true, 1], true)) {
            throw new RuntimeException('Tipo fiscal ausente, ambíguo ou não confirmado como ativo.');
        }
        $typeId = $matches[0]['ID'];

        $series = $this->completeCatalog('document_series', $enterprise);
        if (array_filter($series, fn ($row) => ! is_string($row['DocumentTypeID'] ?? null)
            || ! Str::isUuid($row['DocumentTypeID']) || ! is_string($row['SerieID'] ?? null) || trim($row['SerieID']) === '')) {
            throw new RuntimeException('Catálogo de séries com referências incompletas.');
        }
        $matches = array_values(array_filter($series, fn ($row) =>
            is_string($row['DocumentTypeID'] ?? null) && strtolower($row['DocumentTypeID']) === strtolower($typeId)
            && is_string($row['SerieID'] ?? null) && trim($row['SerieID']) === $seriesCode));
        if (count($matches) !== 1 || (array_key_exists('IsEnabled', $matches[0]) && ! in_array($matches[0]['IsEnabled'], [true, 1], true))) {
            throw new RuntimeException('Série ausente, ambígua, inativa ou incompatível com o tipo fiscal.');
        }

        return ['products' => $mapping, 'document_type_id' => $typeId, 'document_series_id' => $matches[0]['ID']];
    }

    private function completeCatalog(string $resource, string $enterprise): array
    {
        $result = [];
        for ($offset = 0; $offset < 2000; $offset += 100) {
            if ($this->client->enterpriseId() !== $enterprise) {
                break;
            }
            $page = $this->client->page($resource, 100, $offset);
            foreach ($page as $row) {
                $id = strtolower($row['ID']);
                if (isset($result[$id])) {
                    throw new RuntimeException('Catálogo Wintouch com registos repetidos. Verificação interrompida.');
                }
                $result[$id] = $row;
            }
            if (count($page) < 100 && $this->client->enterpriseId() === $enterprise) {
                return array_values($result);
            }
        }

        throw new RuntimeException('Catálogo Wintouch incompleto ou empresa alterada.');
    }

    private function name(mixed $value): string
    {
        return is_string($value) ? Str::lower(Str::ascii(trim($value))) : '';
    }
}
