<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SeasonHistory
{
    public static function load(string $enterprise): ?array
    {
        $value = DB::table('wintouch_season_history')->where('enterprise_id', $enterprise)->value('encrypted_data');

        return $value ? json_decode(Crypt::decryptString($value), true, flags: JSON_THROW_ON_ERROR) : null;
    }

    // A transfer can cover several receipts and a receipt can span several transfers.
    public static function group(array $data): array
    {
        $receipts = [];
        foreach ($data['lines'] as $line) {
            if (!$line['receipt']) {
                continue;
            }
            $number = $line['receipt'];
            $receipts[$number] ??= ['total' => 0, 'lines' => [], 'complete' => true];
            $receipts[$number]['lines'][] = $line;
            $receipts[$number]['total'] += $line['paid'] ?? 0;
            if ($line['paid'] <= 0 || $line['paid'] !== $line['due']) {
                $receipts[$number]['complete'] = false;
            }
        }
        $groups = [];
        $unread = [];
        foreach ($data['payments'] as $p) {
            if (!preg_match('/^\d+(?:\s*[+,]\s*\d+)*$/D', $p['refs']) || $p['amount'] <= 0) {
                $unread[] = $p['row'];
                continue;
            }
            $ids = array_fill_keys(preg_split('/\s*[+,]\s*/', $p['refs']), true);
            $payments = [$p];
            foreach ($groups as $key => $group) {
                if (array_intersect_key($ids, $group['ids'])) {
                    $ids += $group['ids'];
                    array_push($payments, ...$group['payments']);
                    unset($groups[$key]);
                }
            }
            $groups[] = compact('ids', 'payments');
        }
        foreach ($groups as $group) {
            $ids = $group['ids'];
            $members = array_intersect_key($receipts, $ids);
            $total = array_sum(array_column($group['payments'], 'amount'));
            $balanced = count($members) === count($ids) && !in_array(false, array_column($members, 'complete'), true)
                && $total === array_sum(array_column($members, 'total'));
            foreach (array_keys($members) as $number) {
                $receipts[$number]['group'] = ['numbers' => array_keys($ids), 'bank' => $total, 'balanced' => $balanced,
                    'rows' => array_column($group['payments'], 'row')];
            }
        }

        return ['receipts' => $receipts, 'carry' => $data['carry'], 'unread' => $unread,
            'missing' => array_values(array_filter($data['lines'], fn ($l) => !$l['receipt']))];
    }

    public static function check(array $entry, array $doc, bool $unique): array
    {
        $normalize = static fn ($value) => strtolower(preg_replace('/[^a-zA-Z0-9]/', '', Str::ascii((string) $value)));
        $names = array_unique(array_map($normalize, array_column($entry['lines'], 'name')));
        $reason = match (true) {
            !$unique => 'Número repetido entre documentos ou séries',
            !$doc['date'] || $doc['cancelled'] => 'Verificar data ou anulação',
            !$doc['detailAt'] || $doc['detailAt'] < now()->subMinutes(30)->timestamp => 'Atualizar detalhe Wintouch',
            !$doc['paymentCents'] || $entry['total'] !== $doc['paymentCents'] => 'Conferir valor com a Wintouch',
            count($names) !== 1 || !$names[0] || $names[0] !== $normalize($doc['client']) || count($doc['owners']) !== 1 => 'Conferir titular e NIF',
            !($entry['group']['balanced'] ?? false) => 'Conferir distribuição no extrato histórico',
            $doc['blocked'] => 'Conferir linhas incompletas na Wintouch',
            default => null,
        };

        return ['reason' => $reason, 'total' => $entry['total'], 'months' => array_column($entry['lines'], 'month'),
            'group' => $entry['group'] ?? null];
    }
}
