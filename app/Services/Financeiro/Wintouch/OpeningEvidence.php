<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

final class OpeningEvidence
{
    // Conciliação, transição 25/26. Data e descrição normalizada -> linha, cêntimos, Registado, parcela.
    // Exclusivamente para consulta. Uma referência composta consome a parcela uma única vez.
    private const ROWS = [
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
            $key = hash('sha256', $s->data_movimento->toDateString().'|'.strtoupper(trim(preg_replace('/\s+/', ' ', (string) $s->descricao))));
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
                    $missing = array_filter(explode('+', $refs), fn ($n) => ($counts[$n] ?? 0) !== 1);
                    $labels[$s->id][] = $prefix.'2025/26 · Doc. '.$refs.' · Parcela registada '.$money($part)
                        .' · Por identificar '.$money($actual - $part)
                        .($missing ? ' · Verificar referência na Wintouch' : ' · Referência no índice Wintouch');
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
