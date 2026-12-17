import { useState } from 'react';
import { Card } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';

const decisions = {
    review_required: 'Revisão necessária',
    insufficient_evidence: 'Evidência insuficiente',
    observed_without_disagreement: 'Sem divergência observada',
    failed: 'Execução falhada',
    unknown: 'Classificação desconhecida',
} as const;

type Decision = keyof typeof decisions;

export interface OfficeRun {
    id: string;
    decision: Decision;
    finished_at: string;
    sample_limit: number;
    external_calls: number;
    metrics: Partial<Record<string, number>>;
}

export interface OfficeOverview {
    available: boolean;
    agent: { key: string; label: string; mode: 'observation' };
    history_limit: number;
    runs: OfficeRun[];
    decision_queue?: {
        available: boolean;
        pending_count: number | null;
        items: {
            id: string;
            run_id: string;
            kind: Decision;
            status: 'pending' | 'acknowledged' | 'dismissed' | 'unknown';
            created_at: string;
            reviewed_at: string | null;
        }[];
    };
}

const queueStatus = {
    pending: 'Pendente',
    acknowledged: 'Encaminhada',
    dismissed: 'Arquivada',
    unknown: 'Estado desconhecido',
} as const;

const reviewText: Record<Decision, string> = {
    review_required: 'Conferir as divergências no Banco e respetivos documentos antes de decidir. Esta análise não identifica por si só a alocação correta.',
    insufficient_evidence: 'Recolher evidência ou ampliar a amostra antes de tirar conclusões.',
    observed_without_disagreement: 'Concordância com o histórico não certifica a validade das conciliações.',
    failed: 'Verificar a execução na consola antes de voltar a analisar.',
    unknown: 'Verificar a classificação na consola.',
};

const formatDate = (date: string) => {
    const value = new Date(date);
    return Number.isNaN(value.getTime()) ? 'Data indisponível' : value.toLocaleString('pt-PT');
};

const metricFields = [
    { key: 'sample', label: 'Movimentos na amostra' },
    { key: 'ranked', label: 'Comparáveis' },
    { key: 'exact', label: 'Distribuição concordante' },
    { key: 'ambiguous', label: 'Ambíguos' },
    { key: 'wrong_amount', label: 'Montante divergente' },
    { key: 'wrong_target', label: 'Destino divergente' },
    { key: 'no_prediction', label: 'Sem previsão anterior' },
    { key: 'unsupported', label: 'Fora do âmbito ou incompletos' },
    { key: 'exact_pct', label: 'Concordância nos comparáveis', percent: true },
] as const;

export function DigitalOfficePanel({ office, onRefresh, refreshing = false }: {
    office: OfficeOverview;
    onRefresh: () => void;
    refreshing?: boolean;
}) {
    const [filter, setFilter] = useState<Decision | 'all'>('all');
    const latest = office.runs[0];
    const visible = office.runs.filter(run => filter === 'all' || run.decision === filter);
    const reviewCount = office.runs.filter(run => run.decision === 'review_required').length;
    const evidenceCount = office.runs.filter(run => run.decision === 'insufficient_evidence').length;
    const failures = office.runs.filter(run => run.decision === 'failed' || run.decision === 'unknown').length;

    return <div className="space-y-4">
        <Card className="p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="text-base font-semibold">{office.agent.label}</h2>
                    <p className="mt-1 text-sm text-muted-foreground">Financeiro · Observação manual local</p>
                </div>
                <Button variant="outline" onClick={onRefresh} disabled={refreshing}>{refreshing ? 'A consultar…' : 'Atualizar histórico'}</Button>
            </div>
            <div className="mt-3 flex flex-wrap gap-2">
                <Badge variant="outline">Só leitura</Badge>
                <Badge variant="outline">Sem agendamento</Badge>
                <Badge variant="outline">Sem API externa</Badge>
            </div>
            <p className="mt-3 text-sm text-muted-foreground">O agente compara sugestões anteriores com distribuições registadas. Não confirma a correção dos pagamentos, não concilia e não emite documentos.</p>
        </Card>
        {office.decision_queue && <Card className="p-4 space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="font-semibold">Caixa de decisões</h2>
                {office.decision_queue.available && <Badge variant="outline">{office.decision_queue.pending_count} pendentes</Badge>}
            </div>
            <p className="text-sm text-muted-foreground">Tarefas de triagem por execução, não por movimento. Encaminhar ou arquivar uma tarefa não valida uma conciliação.</p>
            {!office.decision_queue.available ? <p role="status">Caixa indisponível. Confirme a migração.</p>
                : !office.decision_queue.items.length ? <p className="text-sm">Sem tarefas registadas.</p>
                : <ul className="divide-y">
                    {office.decision_queue.items.map(item => <li key={item.id} className="flex flex-wrap justify-between gap-2 py-3">
                        <div className="min-w-0">
                            <p className="text-sm font-medium">{decisions[item.kind]}</p>
                            <p className="text-xs text-muted-foreground">{formatDate(item.created_at)}{item.reviewed_at && ' · Triagem: ' + formatDate(item.reviewed_at)}</p>
                            <p className="text-xs text-muted-foreground break-all">Execução: {item.run_id}</p>
                            <p className="text-xs text-muted-foreground break-all">Tarefa: {item.id}</p>
                        </div>
                        <Badge variant="outline">{queueStatus[item.status]}</Badge>
                    </li>)}
                </ul>}
            <p className="text-xs text-muted-foreground">Até 20 tarefas, pendentes primeiro. A triagem é registada na consola; não há aprovação financeira pelo painel.</p>
        </Card>}
        {!office.available ? <Card className="p-4"><p role="status">Histórico indisponível. Confirme a migração do Gabinete Digital.</p></Card>
            : !latest ? <Card className="p-4"><h2 className="font-semibold">Ainda sem execuções</h2><p className="mt-2 text-sm text-muted-foreground">A primeira observação é iniciada por um operador autorizado na consola. Atualizar o histórico não executa o agente.</p></Card>
            : <>
                <Card className="p-4 space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="font-semibold">Última observação</h2>
                        <Badge variant="outline">{decisions[latest.decision]}</Badge>
                    </div>
                    <p className="text-xs text-muted-foreground">{formatDate(latest.finished_at)} · Limite: {latest.sample_limit} · Chamadas externas: {latest.external_calls}</p>
                    <div className="grid gap-2 grid-cols-2 sm:grid-cols-3 xl:grid-cols-5">
                        {metricFields.map(field => {
                            const value = latest.metrics[field.key];
                            return <div key={field.key} className="min-w-0 rounded-lg border p-3">
                                <p className="text-xs text-muted-foreground">{field.label}</p>
                                <p className="mt-1 text-lg font-semibold tabular-nums">{typeof value === 'number' ? value.toLocaleString('pt-PT') + ('percent' in field ? '%' : '') : '—'}</p>
                            </div>;
                        })}
                    </div>
                    <p className="text-sm">{reviewText[latest.decision]}</p>
                    {latest.decision === 'review_required' && <Button asChild variant="outline"><a href="/financeiro">Consultar Financeiro</a></Button>}
                </Card>
                <Card className="p-4 space-y-3">
                    <div>
                        <h2 className="font-semibold">Histórico de observações</h2>
                        <p className="text-xs text-muted-foreground">Últimas {office.history_limit} execuções, não representam tarefas pendentes nem movimentos distintos.</p>
                    </div>
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                        <div className="rounded border p-2 text-sm">Revisão necessária <strong className="block text-lg">{reviewCount}</strong></div>
                        <div className="rounded border p-2 text-sm">Evidência insuficiente <strong className="block text-lg">{evidenceCount}</strong></div>
                        <div className="rounded border p-2 text-sm">Falhas / desconhecidas <strong className="block text-lg">{failures}</strong></div>
                    </div>
                    <label className="block text-sm" htmlFor="digital-office-filter">Filtrar histórico</label>
                    <select id="digital-office-filter" className="w-full max-w-sm rounded-md border bg-background p-2 text-sm" value={filter}
                        onChange={event => setFilter(event.target.value as Decision | 'all')}>
                        <option value="all">Todas as classificações</option>
                        {Object.entries(decisions).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                    </select>
                    {!visible.length && <p className="text-sm text-muted-foreground">Sem execuções nesta seleção.</p>}
                    <ul className="divide-y">
                        {visible.map(run => <li key={run.id} className="py-3 flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p className="text-sm font-medium">{formatDate(run.finished_at)}</p>
                                <p className="text-xs text-muted-foreground">Amostra: {run.metrics.sample ?? '—'} · Comparáveis: {run.metrics.ranked ?? '—'} · Chamadas externas: {run.external_calls}</p>
                            </div>
                            <Badge variant="outline" className="max-w-full whitespace-normal text-left">{decisions[run.decision]}</Badge>
                        </li>)}
                    </ul>
                </Card>
            </>}
    </div>;
}
