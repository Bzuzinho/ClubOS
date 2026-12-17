<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use InvalidArgumentException;

// Registration is code-defined. No arbitrary class names, SQL or dispatch supplied by a user/model.
final class ObservationCatalogue
{
    public static function keys(): array
    {
        return [FinanceObservationAgent::KEY, FiscalObservationAgent::KEY, TreasuryObservationAgent::KEY];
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
                'description' => 'Analisa os pedidos fiscais mais recentes através da auditoria existente. Não contacta a Wintouch, não emite documentos e não certifica a validade fiscal. Duplicações fora da amostra podem não ser detetadas.',
                'sample_label' => 'pedidos',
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
            TreasuryObservationAgent::KEY => [
                'label' => 'Observação de Tesouraria',
                'description' => 'Analisa contas de utilizadores por ordem de ID, através da conta corrente canónica. Valores da amostra, não totais do clube ou da família. Assinala saldo devedor com montante classificado como vencido para revisão, sem cobrar nem enviar avisos.',
                'sample_label' => 'contas de utilizadores',
                'web_limit' => 10,
                'console_limit' => 50,
                'lock' => 'digital-office:treasury-observation',
                'metrics' => [
                    'sample' => 'Contas analisadas', 'sample_truncated' => 'Amostra parcial (1 = sim)',
                    'debt_accounts' => 'Contas com saldo devedor', 'credit_accounts' => 'Contas com saldo credor',
                    'balanced_accounts' => 'Contas com saldo zero', 'overdue_review_accounts' => 'Contas para rever',
                    'open_invoices' => 'Faturas em aberto', 'open_movements' => 'Movimentos em aberto',
                    'future_hidden_excluded' => 'Faturas futuras ou ocultas excluídas',
                    'gross_debt_eur' => 'Bruto em aberto (€)', 'available_credit_eur' => 'Créditos disponíveis (€)',
                    'manual_adjustment_eur' => 'Ajustes manuais (€)', 'net_balance_eur' => 'Saldo líquido (€, positivo = devedor)',
                    'classified_overdue_eur' => 'Classificado como vencido (€)',
                ],
            ],
            default => throw new InvalidArgumentException('Agente desconhecido.'),
        };
    }
}
