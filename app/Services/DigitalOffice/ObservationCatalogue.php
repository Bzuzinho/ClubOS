<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use InvalidArgumentException;

// Registration is code-defined. No arbitrary class names, SQL or dispatch supplied by a user/model.
final class ObservationCatalogue
{
    public static function keys(): array
    {
        return [FinanceObservationAgent::KEY, FiscalObservationAgent::KEY];
    }

    public static function definition(string $key): array
    {
        return match ($key) {
            FinanceObservationAgent::KEY => [
                'label' => 'Observação da conciliação bancária',
                'web_limit' => AgentExecutionPolicy::WEB_LIMIT,
                'console_limit' => AgentExecutionPolicy::CONSOLE_LIMIT,
                'lock' => 'financeiro:observar-conciliacao',
                'metrics' => [
                    'sample' => 'Movimentos na amostra', 'unsupported' => 'Fora do âmbito ou incompletos',
                    'no_prediction' => 'Sem previsão anterior', 'ambiguous' => 'Ambíguos', 'exact' => 'Distribuição concordante',
                    'wrong_amount' => 'Montante divergente', 'wrong_target' => 'Destino divergente', 'ranked' => 'Comparáveis',
                    'exact_pct' => 'Concordância nos comparáveis', 'target_pct' => 'Concordância do destino',
                ],
            ],
            FiscalObservationAgent::KEY => [
                'label' => 'Observação de documentos fiscais',
                'web_limit' => 25,
                'console_limit' => 100,
                'lock' => 'digital-office:fiscal-observation',
                'metrics' => [
                    'sample' => 'Pedidos fiscais na amostra', 'pending' => 'Pedidos pendentes', 'issued' => 'Emitidos',
                    'critical' => 'Ocorrências críticas', 'warning' => 'Avisos', 'actionable' => 'Ocorrências para análise',
                    'ready_for_review' => 'Pendentes elegíveis na auditoria', 'stale_pending' => 'Pendentes antigos',
                    'amount_mismatch' => 'Divergências de montante', 'duplicate_requests' => 'Duplicações de pedidos',
                    'duplicate_documents' => 'Duplicações de documentos',
                ],
            ],
            default => throw new InvalidArgumentException('Agente desconhecido.'),
        };
    }
}
