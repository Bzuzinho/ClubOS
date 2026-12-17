<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use InvalidArgumentException;

// Registration is code-defined. No arbitrary class names, SQL or dispatch supplied by a user/model.
final class ObservationCatalogue
{
    public static function keys(): array
    {
        return [FinanceObservationAgent::KEY, FiscalObservationAgent::KEY, TreasuryObservationAgent::KEY, SecretaryObservationAgent::KEY, CommunicationObservationAgent::KEY];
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
            SecretaryObservationAgent::KEY => [
                'label' => 'Observação de Secretaria',
                'description' => 'Amostra de membros ativos por ordem de ID; analisa os atletas desportivamente ativos, estados documentais e datas registadas. Um sinal não certifica validade, obrigações ou aptidão médica. Não abre anexos, altera registos ou envia avisos.',
                'sample_label' => 'membros ativos',
                'web_limit' => 25,
                'console_limit' => 100,
                'lock' => 'digital-office:secretary-observation',
                'metrics' => [
                    'sample' => 'Membros ativos na amostra', 'sample_truncated' => 'Amostra parcial (1 = sim)',
                    'active_athletes' => 'Atletas ativos analisados',
                    'registration_file_unrecorded' => 'Ficha sem ficheiro na configuração',
                    'rgpd_unvalidated' => 'RGPD sem validação registada', 'federation_unvalidated' => 'Federação sem validação registada',
                    'medical_date_unrecorded' => 'Atestado sem data válida registada',
                    'medical_date_past' => 'Data de validade registada ultrapassada',
                    'medical_date_next_30_days' => 'Data de validade registada até 30 dias',
                    'review_athletes' => 'Atletas com sinal para revisão',
                ],
            ],
            CommunicationObservationAgent::KEY => [
                'label' => 'Observação de Comunicação',
                'description' => 'Verifica registos recentes de entrega por destinatário através da auditoria existente: falhas esgotadas, processamento parado e referências do fornecedor em falta. Não representa toda a fila, nem prova receção humana. Não envia, reenvia, publica ou cria campanhas.',
                'sample_label' => 'registos de entrega',
                'web_limit' => 25,
                'console_limit' => 100,
                'lock' => 'digital-office:communication-observation',
                'metrics' => [
                    'sample' => 'Registos de entrega na amostra', 'sample_truncated' => 'Amostra parcial (1 = sim)',
                    'pending' => 'Pendentes', 'processing' => 'Com marca de processamento', 'sent' => 'Registados como enviados',
                    'delivered' => 'Registados como entregues', 'read' => 'Registados como lidos', 'failed' => 'Falhados',
                    'retry_due' => 'Novas tentativas devidas', 'retry_waiting' => 'Novas tentativas futuras',
                    'exhausted' => 'Tentativas esgotadas', 'stale_processing' => 'Processamento parado na auditoria',
                    'missing_provider' => 'Sucessos sem fornecedor (geridos)', 'missing_provider_reference' => 'Sucessos sem referência (geridos)',
                ],
            ],
            default => throw new InvalidArgumentException('Agente desconhecido.'),
        };
    }
}
