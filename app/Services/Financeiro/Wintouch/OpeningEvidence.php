<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

final class OpeningEvidence
{
    // Conciliação, transição 25/26. Data e descrição normalizada -> linha, cêntimos, Registado, parcela.
    // Uma referência composta consome a parcela uma única vez.
    public const ROWS = [
        '3fe1fe9ba8f1bbefc99e8a825339e3426654ab8e1193ba4e67681662eb4677ec' => [1065, 6000, '', 0],
        'e8a1252929a1fba6e39ac567b75b420712c385ad4dfd10899217951434ebf277' => [1066, 5000, '', 0],
        '854a050de74521e2ce073b4e039b75715c77af90b27a276f507f2b84ad2e8261' => [1073, 2500, '1685', 2500],
        'df245df7d3554656a7a9486c6d376f91720107978abfcc6e92d42600cf278527' => [1075, 10000, '1680', 5000],
        '0ebaf816331ddfa7b4a4ed7936c31a2308b5a8e61644834c43a8917c2a6ed55b' => [1076, 6000, '1677+1678', 6000],
        '1afeffda20fe706418ed9955a580282bf12ea243ba87481202d141d3fb74803c' => [1084, 9000, '1688', 9000],
        '6f0d2b8fc71ccb46efd6a4a575bc826ea772edb72821a91bca952e089dab6cc9' => [1085, 3500, '1687', 3500],
        '8d8dcea22668cf2b94f7dd52c1a4c0c65db68fd6afdb66b58573e2d73f6d9eb8' => [1086, 8500, '1691', 3000],
        '0ba7faac1e8547589be5d087e39dd29b707294987eaf1ba3dd66e7bf3e0bdb2b' => [1091, 21000, '1690', 18000],
    ];

    public static function key(object $s): string
    {
        return hash('sha256', $s->data_movimento->toDateString().'|'.strtoupper(trim(preg_replace('/\s+/', ' ', (string) $s->descricao))));
    }

    // Folha 2526. Cada documento aponta para um titular. Não repartir referências conjuntas.
    private const ATHLETES = [
        1677 => '84067c923ed6ee7e530f364a192dba6335dd5137c9090e2bb2f02d99631e86b5',
        1678 => '26abdc0630fc61ab4aea5deef764a551a85408dd510375461c0264c19abe88d4',
        1680 => '3240153713d353a0db4c0d2a937945b051f270320db86ed9cc6dea65dab6f924',
        1685 => '0f6412580fd546ce8eab2ef09585256e4ccb49fb1d826f619c795fd2e884d30c',
        1687 => 'ae27b70f4bae4c432df555b859807562b437962f69e862fd63b8079c987c18e2',
        1688 => '4cf765b6e5c4b55deeea9b574e5a07c0bcb16d9fddbebeae9267750f4c3d3fb0',
        1691 => 'fb0b6b29cbfea1137a970c84c908c226c96db198133dd8372b0fee597bcc8514',
    ];

    public static function settled(\Illuminate\Support\Collection $statements): array
    {
        $matches = $statements->filter(fn ($row) => isset(self::ROWS[self::key($row)]));
        if ($matches->isEmpty()) {
            return [];
        }
        $entries = \App\Models\FinancialEntry::where('origem_tipo', 'opening_2526')
            ->whereIn('origem_id', $matches->pluck('id'))->where('estado', 'pago')
            ->with(['paymentAllocations' => fn ($q) => $q->where('status','confirmed'),
                'paymentAllocations.payment:id,bank_statement_id,status'])
            ->get()->groupBy('origem_id');
        if ($entries->isEmpty()) {
            return [];
        }
        $resolver = app(\App\Services\Members\MemberIdentityDisplayResolver::class);
        $names = \App\Models\User::with('dadosPessoais')->get()->map(fn ($user) => $resolver->displayName($user))
            ->groupBy(function ($name) {
                $words = preg_split('/\s+/', strtolower(trim(\Illuminate\Support\Str::ascii($name))));
                return hash('sha256', $words[0].' '.end($words));
            });
        $result = [];
        foreach ($matches as $row) {
            [, $expected, $refs, $part] = self::ROWS[self::key($row)];
            $group = $entries->get($row->id);
            if (!$group || $group->count() !== 1 || !$part || (int) round($row->valor * 100) !== $expected) {
                continue;
            }
            $applied = $group->first()->paymentAllocations
                ->filter(fn ($link) => $link->payment?->status === 'confirmed'
                    && $link->payment->bank_statement_id === $row->id)->sum('amount');
            if ((int) round($applied * 100) !== $part) {
                continue;
            }
            $details = [];
            foreach (explode('+', $refs) as $ref) {
                $people = $names->get(self::ATHLETES[$ref] ?? '', collect());
                $details[] = 'Wintouch '.$ref.($people->count() === 1 ? ' · '.$people->first() : ' · titular a confirmar');
            }
            $result[$row->id] = '2025/26 · '.number_format($part / 100, 2, ',', ' ').' € · '.implode(' / ', $details);
        }
        return $result;
    }

    public static function hints(iterable $bank, array $counts): array
    {
        $groups = [];
        $labels = [];
        foreach ($bank as $s) {
            // Saldo anterior ao primeiro débito do extrato (linha 243), em cêntimos.
            if ($s->data_movimento->toDateString() === '2026-09-01' && trim((string) $s->descricao) === 'Lançamento de acerto'
                && (int) round($s->valor * 100) !== 1160347) {
                $labels[$s->id][] = 'Saldo inicial divergente · O extrato implica 11 603,47 € antes do primeiro débito. Não distribuir como receita.';
            }
            $key = self::key($s);
            if (isset(self::ROWS[$key])) {
                $groups[$key][] = $s;
            }
        }
        foreach ($groups as $key => $entries) {
            [$line, $expected, $refs, $part] = self::ROWS[$key];
            $money = static fn ($value) => number_format($value / 100, 2, ',', ' ').' €';
            foreach ($entries as $s) {
                $prefix = 'Excel · Conciliação · linha '.$line.' · ';
                $actual = (int) round($s->valor * 100);
                if (count($entries) > 1) {
                    $labels[$s->id][] = $prefix.'Movimentos repetidos. Verificar a origem.';
                } elseif ($actual !== $expected) {
                    $labels[$s->id][] = $prefix.'Extrato original '.$money($expected).' · ClubOS '.$money($actual).' · Corrigir o valor antes de conciliar.';
                } elseif ($refs !== '') {
                    $labels[$s->id][] = $prefix.'Liquidação de 2025/26 · '.$money($part)
                        .' · Disponível no banco '.$money((int) round($s->valor_por_conciliar * 100));
                }
                if (count($entries) === 1 && in_array($line, [1065, 1066], true)) {
                    $labels[$s->id][] = $line === 1065
                        ? '2526 · AN30 · Saldo de 120,00 € para setembro e outubro. Inclui agosto e setembro (linhas 1050 e 1065). Não somar à transferência.'
                        : '2526 · AN74 · Crédito anterior de 35,00 € para setembro. Não somar à transferência.';
                }
            }
        }

        return $labels;
    }
}
