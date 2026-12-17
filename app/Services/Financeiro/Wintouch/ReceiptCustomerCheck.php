<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use App\Models\FiscalDocumentRequest;
use App\Services\Members\MemberFiscalDataResolver;
use Illuminate\Support\Str;
use Throwable;

/**
 * Read-only fiscal identity check. A successful result is not authorization
 * to issue: future issuance must repeat the check server-side immediately.
 */
final class ReceiptCustomerCheck
{
    public function __construct(private readonly MemberFiscalDataResolver $members) {}

    public function check(FiscalDocumentRequest $request, ?WintouchReadClient $client = null): array
    {
        $member = $request->user;
        $data = $member ? $this->members->resolve($member) : [];
        $local = [
            'name' => $data['nome'] ?? null,
            'nif' => $data['nif'] ?? null,
        ];
        $snapshot = ['name' => $request->customer_name, 'nif' => $request->customer_tax_number];
        $result = fn (string $status, string $message, array $matches = []): array => [
            'status' => $status, 'message' => $message,
            'identity_matches' => $status === 'matched',
            'clubos' => $local, 'request' => $snapshot, 'wintouch' => $matches,
            'checked_at' => now()->toIso8601String(),
        ];

        $nif = self::taxId($local['nif']);
        $name = self::name($local['name']);
        if (! $member || ! $nif || $name === '') {
            return $result('missing_local_data', 'Falta nome ou NIF fiscal individual válido na ficha do atleta.');
        }
        if ($request->invoice && (string) $request->invoice->user_id !== (string) $member->id) {
            return $result('local_mismatch', 'O titular do pedido não corresponde ao titular da operação.');
        }
        if ($nif !== self::taxId($snapshot['nif']) || $name !== self::name($snapshot['name'])) {
            return $result('local_mismatch', 'Os dados fiscais guardados no pedido diferem da ficha atual do atleta. Rever antes de emitir.');
        }

        $client ??= new WintouchReadClient();
        $seen = [];
        $matches = [];
        $sameName = [];
        $deadline = microtime(true) + 8;
        try {
            $enterprise = $client->enterpriseId();
            // Always read the current catalog. A cached or partial catalog
            // cannot prove uniqueness of a customer.
            for ($offset = 0; $offset < 2000; $offset += 100) {
                if (microtime(true) > $deadline || $client->enterpriseId() !== $enterprise) {
                    break;
                }
                $rows = $client->page('entities', 100, $offset);
                foreach ($rows as $row) {
                    $id = strtolower($row['ID']);
                    if (isset($seen[$id]) || ! in_array($row['IsClient'] ?? null, [true, false, 1, 0], true)) {
                        return $result('incomplete', 'A lista de entidades não pôde ser validada integralmente.');
                    }
                    $seen[$id] = true;
                    if (! $row['IsClient']) {
                        continue;
                    }
                    $remote = [
                        'code' => self::scalar($row['Code'] ?? null),
                        'name' => self::scalar($row['Name'] ?? null),
                        'nif' => self::scalar($row['VATNumber'] ?? null),
                    ];
                    if (self::taxId($remote['nif']) === $nif) {
                        $matches[] = $remote;
                        if (count($matches) > 1) {
                            return $result('ambiguous', 'Existem vários clientes com o mesmo NIF. Rever na Wintouch.', $matches);
                        }
                    } elseif (self::name($remote['name']) === $name && count($sameName) < 5) {
                        $sameName[] = $remote;
                    }
                }
                if (count($rows) < 100) {
                    if ($client->enterpriseId() !== $enterprise) {
                        break;
                    }
                    if ($matches === []) {
                        return $result($sameName ? 'tax_mismatch' : 'not_found',
                            $sameName ? 'Existe nome correspondente, mas o NIF não coincide.' : 'Não foi encontrado um cliente com este NIF na Wintouch.',
                            $sameName);
                    }
                    if (self::name($matches[0]['name']) !== $name) {
                        return $result('name_mismatch', 'O NIF coincide, mas o nome do cliente é diferente.', $matches);
                    }

                    return $result('matched', 'Nome e NIF coincidem com um único cliente Wintouch.', $matches);
                }
            }
        } catch (Throwable) {
            return $result('unavailable', 'Não foi possível concluir a consulta de clientes na Wintouch.');
        }

        return $result('incomplete', 'Consulta incompleta. Não é possível confirmar o cliente em segurança.');
    }

    private static function taxId(?string $value): ?string
    {
        $nif = preg_replace('/^PT/i', '', trim((string) $value));

        return preg_match('/^[1-9]\d{8}$/D', $nif) && $nif !== '999999990' ? $nif : null;
    }

    private static function name(?string $value): string
    {
        return Str::lower(preg_replace('/\s+/', ' ', trim(Str::ascii((string) $value))));
    }

    private static function scalar(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? trim((string) $value) : null;
    }
}
