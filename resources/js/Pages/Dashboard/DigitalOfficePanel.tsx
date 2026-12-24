import { useState } from 'react';
import { router } from '@inertiajs/react';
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
    trigger_channel?: 'console' | 'web_authenticated' | 'scheduled' | null;
    metrics: Partial<Record<string, number>>;
}

interface OfficeAgent {
    key: string;
    label: string;
    mode: 'observation';
    execution?: { manual_web_limit: number; manual_console_limit: number; business_writes: boolean; external_calls: boolean; scheduled: boolean };
    metric_labels?: Record<string, string>;
    description?: string | null;
    sample_label?: string | null;
}

type PaymentEvidenceItem = { id: string; received_at: string; subject: string | null; status: string; reason: string | null; amount_cents: number | null; proof_date?: string | null; proof_reference?: string | null; bank_review?: { id?: string; proposals?: { id: string; target: string | null; allocated_cents: number; unallocated_cents: number; explanation: string | null }[]; date: string; description: string; amount_cents: number; available_cents: number; confirmed_payer_target: string | null; payer_ambiguous: boolean } | null };

export interface OfficeOverview {
    available: boolean;
    payment_evidence?: { available: boolean; enabled: boolean; total: number | null; waiting_statement: number | null; bank_candidates: number | null; reconciled: number | null; open_count?: number | null; work_page?: number; work_last_page?: number; auto_reconcile_enabled: boolean; auto_known_payer_enabled?: boolean; items: PaymentEvidenceItem[]; work_items?: PaymentEvidenceItem[] };
    agent: OfficeAgent;
    additional_agents?: { agent: OfficeAgent; runs: OfficeRun[] }[];
    budget?: {
        available: boolean;
        period: string;
        currency: 'EUR';
        reservations_enabled: boolean;
        limit_micros: number;
        spent_micros: number | null;
        reserved_micros: number | null;
        prior_pending_micros: number | null;
        overrun: boolean | null;
        remaining_micros: number | null;
    };
    simulation?: {
        available: boolean;
        scenarios: Record<string, string>;
        provider: string;
        items: {
            id: string;
            scenario: string;
            decision: Decision;
            provider_version: string;
            tariff_version: string;
            sample: number;
            comparable: number;
            disagreements: number;
            input_tokens: number;
            output_tokens: number;
            maximum_micros: number;
            hypothetical_micros: number;
            created_at: string;
        }[];
    };
    schedule?: {
        available: boolean;
        enabled: boolean;
        effective: boolean;
        can_enable: boolean;
        block_reason: 'unavailable' | 'emergency_stop' | 'legacy_schedule' | 'manual_observation_required' | null;
        time: string;
        timezone: string;
        limit: number;
        updated_at: string | null;
    };
    history_limit: number;
    runs: OfficeRun[];
    decision_queue?: {
        available: boolean;
        pending_count: number | null;
        items: {
            id: string;
            run_id: string;
            agent_key?: string;
            agent_label?: string;
            kind: Decision;
            status: 'pending' | 'acknowledged' | 'dismissed' | 'unknown';
            created_at: string;
            reviewed_at: string | null;
            review_reason?: string | null;
            review_channel?: 'console_declared' | 'web_authenticated' | null;
        }[];
    };
}

const euros = (micros: number | null) => micros === null ? '—' :
    new Intl.NumberFormat('pt-PT', { style: 'currency', currency: 'EUR', minimumFractionDigits: 2, maximumFractionDigits: 6 }).format(micros / 1_000_000);

function BudgetPanel({ budget }: { budget: NonNullable<OfficeOverview['budget']> }) {
    return <Card className="p-4 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="font-semibold">Orçamento de IA</h2>
            <Badge variant="outline">{budget.reservations_enabled ? 'Reservas permitidas' : 'Reservas desativadas'}</Badge>
        </div>
        <p className="text-sm text-muted-foreground">Período: {budget.period} · EUR · Nenhum fornecedor externo ligado.</p>
        {!budget.available ? <p role="status">Histórico orçamental indisponível. Confirme a migração.</p> : <>
            <div className="grid gap-2 grid-cols-2 sm:grid-cols-4">
                {[
                    ['Limite mensal', budget.limit_micros],
                    ['Custo registado', budget.spent_micros],
                    ['Reservado', budget.reserved_micros],
                    ['Disponível para reservar', budget.remaining_micros],
                ].map(([label, amount]) => <div key={String(label)} className="min-w-0 rounded-lg border p-3">
                    <p className="text-xs text-muted-foreground">{label}</p>
                    <p className="mt-1 text-lg font-semibold tabular-nums">{euros(amount as number | null)}</p>
                </div>)}
            </div>
            {budget.overrun && <p role="alert" className="text-sm text-destructive">Custo superior à reserva. Novas reservas bloqueadas neste período.</p>}
            {budget.prior_pending_micros !== null && budget.prior_pending_micros > 0 && <p role="alert" className="text-sm text-destructive">Existem reservas anteriores por finalizar: {euros(budget.prior_pending_micros)}. Novas reservas bloqueadas.</p>}
        </>}
        <p className="text-xs text-muted-foreground">Valores deste registo interno, não de uma fatura do fornecedor. A observação local não consome orçamento de IA.</p>
    </Card>;
}

function SimulationPanel({ simulation }: { simulation: NonNullable<OfficeOverview['simulation']> }) {
    const [scenario, setScenario] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    return <Card className="p-4 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="font-semibold">Laboratório de IA</h2>
            <Badge variant="outline">Simulação local</Badge>
        </div>
        <p className="text-sm text-muted-foreground">Cenários, tokens e tarifas fictícios. Não usa dados reais, não cria tarefas operacionais e não consome orçamento.</p>
        {!simulation.available ? <p role="status">Histórico de simulações indisponível. Confirme a migração.</p> : <>
            <form className="space-y-2" onSubmit={event => {
                event.preventDefault();
                if (!scenario || busy) return;
                setBusy(true);
                setError('');
                router.post('/dashboard/gabinete-digital/simular', { scenario }, {
                    preserveScroll: true,
                    onError: errors => setError(errors.simulation ?? 'Simulação não concluída. Consulte o histórico.'),
                    onFinish: () => setBusy(false),
                });
            }}>
                <label htmlFor="ai-scenario" className="block text-sm">Cenário de teste</label>
                <div className="flex flex-wrap gap-2">
                    <select id="ai-scenario" value={scenario} onChange={event => setScenario(event.target.value)} disabled={busy}
                        className="min-w-0 max-w-full rounded-md border bg-background p-2 text-sm" required>
                        <option value="">Selecionar cenário</option>
                        {Object.entries(simulation.scenarios).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                    </select>
                    <Button type="submit" disabled={!scenario || busy}>{busy ? 'A simular…' : 'Executar simulação'}</Button>
                </div>
                {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
            </form>
            {!simulation.items.length ? <p className="text-sm">Ainda sem simulações.</p> : <ul className="divide-y">
                {simulation.items.map(item => <li key={item.id} className="py-3 space-y-1">
                    <div className="flex flex-wrap gap-2 justify-between items-center">
                        <p className="font-medium text-sm">{simulation.scenarios[item.scenario] ?? 'Cenário desconhecido'}</p>
                        <Badge variant="outline">{decisions[item.decision]}</Badge>
                    </div>
                    <p className="text-xs text-muted-foreground">{formatDate(item.created_at)} · {item.provider_version} · {item.tariff_version}</p>
                    <p className="text-xs">Amostra fictícia: {item.sample} · Comparáveis: {item.comparable} · Divergências: {item.disagreements}</p>
                    <p className="text-xs">Tokens fictícios: {item.input_tokens} entrada / {item.output_tokens} saída</p>
                    <p className="text-xs">Máximo simulado: {euros(item.maximum_micros)} · Custo hipotético: {euros(item.hypothetical_micros)}</p>
                </li>)}
            </ul>}
        </>}
    </Card>;
}

const scheduleBlocks = {
    unavailable: 'Confirme a migração do agendamento.',
    emergency_stop: 'Bloqueio de emergência ativo no servidor.',
    legacy_schedule: 'O agendamento financeiro anterior está ativo; não podem coexistir.',
    manual_observation_required: 'Conclua primeiro uma observação manual e confirme o resultado.',
} as const;

function SchedulePanel({ schedule }: { schedule: NonNullable<OfficeOverview['schedule']> }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    return <Card className="p-4 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="font-semibold">Agendamento da observação</h2>
            <Badge variant="outline">{schedule.effective ? 'Ativo' : schedule.enabled ? 'Bloqueado' : 'Desativado'}</Badge>
        </div>
        <p className="text-sm">Diariamente às {schedule.time} ({schedule.timezone}), até {schedule.limit} movimentos. Só análise local: não concilia nem emite documentos.</p>
        {schedule.block_reason && <p className="text-sm text-muted-foreground" role="status">{scheduleBlocks[schedule.block_reason]}</p>}
        {schedule.available && <Button type="button" variant={schedule.enabled ? 'outline' : 'default'}
            disabled={busy || (!schedule.enabled && !schedule.can_enable)} onClick={() => {
                if (busy) return;
                setBusy(true);
                setError('');
                router.post('/dashboard/gabinete-digital/agendamento', { enabled: !schedule.enabled }, {
                    preserveScroll: true,
                    onError: errors => setError(errors.schedule ?? 'Não foi possível alterar o agendamento.'),
                    onFinish: () => setBusy(false),
                });
            }}>{busy ? 'A guardar…' : schedule.enabled ? 'Desativar agendamento' : 'Ativar agendamento'}</Button>}
        {schedule.updated_at && <p className="text-xs text-muted-foreground">Última alteração: {formatDate(schedule.updated_at)}</p>}
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    </Card>;
}

const queueStatus = {
    pending: 'Pendente',
    acknowledged: 'Encaminhada',
    dismissed: 'Arquivada',
    unknown: 'Estado desconhecido',
} as const;

const triageOptions = {
    investigation_required: { label: 'Encaminhar — investigação necessária', resolution: 'acknowledged' },
    evidence_requested: { label: 'Encaminhar — recolher evidência', resolution: 'acknowledged' },
    technical_followup: { label: 'Encaminhar — seguimento técnico', resolution: 'acknowledged' },
    duplicate_observation: { label: 'Arquivar — observação duplicada', resolution: 'dismissed' },
    outdated_observation: { label: 'Arquivar — observação desatualizada', resolution: 'dismissed' },
} as const;

type TriageReason = keyof typeof triageOptions;

function DecisionTriage({ id }: { id: string }) {
    const [reason, setReason] = useState<TriageReason | ''>('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    return <form className="w-full space-y-2" onSubmit={event => {
        event.preventDefault();
        if (!reason || busy) return;
        setBusy(true);
        setError('');
        router.post('/dashboard/gabinete-digital/triagem', { id, reason, resolution: triageOptions[reason].resolution }, {
            preserveScroll: true,
            onError: errors => setError(errors.decision ?? 'Não foi possível registar a triagem. Atualize a lista e tente novamente.'),
            onFinish: () => setBusy(false),
        });
    }}>
        <label htmlFor={'triage-' + id} className="block text-xs font-medium">Motivo da triagem</label>
        <div className="flex flex-wrap items-center gap-2">
            <select id={'triage-' + id} value={reason} onChange={event => setReason(event.target.value as TriageReason | '')}
                disabled={busy} className="min-w-0 max-w-full rounded-md border bg-background p-2 text-sm" required>
                <option value="">Selecionar motivo</option>
                {Object.entries(triageOptions).map(([key, option]) => <option key={key} value={key}>{option.label}</option>)}
            </select>
            <Button type="submit" variant="outline" disabled={!reason || busy}>{busy ? 'A registar…' : 'Registar triagem'}</Button>
        </div>
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    </form>;
}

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

function AdditionalAgentPanel({ agent, runs, available }: { agent: OfficeAgent; runs: OfficeRun[]; available: boolean }) {
    const [running, setRunning] = useState(false);
    const [error, setError] = useState('');
    const latest = runs[0];
    return <Card className="p-4 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="font-semibold">{agent.label}</h2>
            <Badge variant="outline">Manual · Só leitura</Badge>
        </div>
        <p className="text-sm text-muted-foreground">{agent.description ?? 'Observação local, sem alteração de dados de negócio.'}</p>
        {available && agent.execution && <div className="flex flex-wrap items-center gap-2">
            <Button type="button" aria-label={'Executar ' + agent.label} disabled={running} onClick={() => {
                if (running) return;
                setRunning(true);
                setError('');
                router.post('/dashboard/gabinete-digital/observar', { selected_agent: agent.key }, {
                    preserveScroll: true,
                    onError: errors => setError(errors.observation ?? 'Observação não concluída. Consulte o histórico.'),
                    onFinish: () => setRunning(false),
                });
            }}>{running ? 'A observar…' : 'Executar observação'}</Button>
            <span className="text-xs text-muted-foreground">Até {agent.execution.manual_web_limit} {agent.sample_label ?? 'registos'}</span>
        </div>}
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
        {!latest ? <p className="text-sm text-muted-foreground">Sem observações deste agente.</p> : <>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-sm font-semibold">Último resultado da observação</h3>
                <Badge variant="outline">{decisions[latest.decision]}</Badge>
            </div>
            <p className="text-xs text-muted-foreground">{formatDate(latest.finished_at)} · Chamadas externas: {latest.external_calls}</p>
            <div className="grid gap-2 grid-cols-2 sm:grid-cols-3 xl:grid-cols-5">
                {Object.entries(agent.metric_labels ?? {}).map(([key, label]) => <div key={key} className="min-w-0 rounded-lg border p-3">
                    <p className="text-xs text-muted-foreground">{label}</p>
                    <p className="mt-1 text-lg font-semibold tabular-nums">{typeof latest.metrics[key] === 'number' ? new Intl.NumberFormat('pt-PT', { maximumFractionDigits: 2 }).format(Number(latest.metrics[key])) : '—'}</p>
                </div>)}
            </div>
            {latest.decision === 'review_required' && <Button asChild variant="outline"><a href="/financeiro">Consultar Financeiro</a></Button>}
            {runs.length > 1 && <details className="text-sm">
                <summary>Histórico deste agente ({runs.length})</summary>
                <ul className="divide-y">
                    {runs.map(run => <li key={run.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span className="text-xs">{formatDate(run.finished_at)} · Amostra: {run.metrics.sample ?? '—'}</span>
                        <Badge variant="outline">{decisions[run.decision]}</Badge>
                    </li>)}
                </ul>
            </details>}
        </>}
    </Card>;
}

function TechnicalOfficePanel({ office, refreshing = false }: {
    office: OfficeOverview;
    refreshing?: boolean;
}) {
    const [running, setRunning] = useState(false);
    const [runError, setRunError] = useState('');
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
            </div>
            {office.available && office.decision_queue?.available && office.agent.execution && <div className="mt-4 space-y-2 rounded-md border p-3">
                <p className="text-sm">Executar uma observação local de até {office.agent.execution.manual_web_limit} movimentos. Nenhum pagamento, recibo ou stock será alterado.</p>
                <Button type="button" disabled={running || refreshing} onClick={() => {
                    if (running) return;
                    setRunning(true);
                    setRunError('');
                    router.post('/dashboard/gabinete-digital/observar', {}, {
                        preserveScroll: true,
                        onError: errors => setRunError(errors.observation ?? 'Observação não concluída. Consulte o histórico.'),
                        onFinish: () => setRunning(false),
                    });
                }}>{running ? 'A observar…' : 'Executar observação'}</Button>
                {runError && <p role="alert" className="text-sm text-destructive">{runError}</p>}
            </div>}
            <div className="mt-3 flex flex-wrap gap-2">
                <Badge variant="outline">Agente só de leitura</Badge>
                <Badge variant="outline">{office.schedule?.effective ? 'Agendamento ativo' : 'Sem agendamento'}</Badge>
                <Badge variant="outline">Sem API externa</Badge>
            </div>
            <p className="mt-3 text-sm text-muted-foreground">O agente compara sugestões anteriores com distribuições registadas. Não confirma a correção dos pagamentos, não concilia e não emite documentos.</p>
        </Card>
        {office.additional_agents?.map(item => <AdditionalAgentPanel key={item.agent.key} agent={item.agent} runs={item.runs}
            available={office.available && office.decision_queue?.available === true} />)}
        {office.schedule && <SchedulePanel schedule={office.schedule} />}
        {office.budget && <BudgetPanel budget={office.budget} />}
        {office.simulation && <SimulationPanel simulation={office.simulation} />}
        {office.decision_queue && <Card className="p-4 space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="font-semibold">Caixa de decisões</h2>
                {office.decision_queue.available && <Badge variant="outline">{office.decision_queue.pending_count} pendentes</Badge>}
            </div>
            <p className="text-sm text-muted-foreground">Tarefas de triagem por execução, não por movimento. Encaminhar ou arquivar uma tarefa não valida uma conciliação ou documento fiscal.</p>
            {!office.decision_queue.available ? <p role="status">Caixa indisponível. Confirme a migração.</p>
                : !office.decision_queue.items.length ? <p className="text-sm">Sem tarefas registadas.</p>
                : <ul className="divide-y">
                    {office.decision_queue.items.map(item => <li key={item.id} className="flex flex-wrap justify-between gap-2 py-3">
                        <div className="min-w-0">
                            <p className="text-sm font-medium">{decisions[item.kind]}</p>
                            {item.agent_label && <p className="text-xs text-muted-foreground">{item.agent_label}</p>}
                            <p className="text-xs text-muted-foreground">{formatDate(item.created_at)}{item.reviewed_at && ' · Triagem: ' + formatDate(item.reviewed_at)}</p>
                            <p className="text-xs text-muted-foreground break-all">Execução: {item.run_id}</p>
                            <p className="text-xs text-muted-foreground break-all">Tarefa: {item.id}</p>
                            {item.reviewed_at && <p className="text-xs text-muted-foreground">
                                {item.review_reason && triageOptions[item.review_reason as TriageReason]?.label || 'Motivo indisponível'} · {item.review_channel === 'web_authenticated' ? 'Sessão autenticada' : 'Consola / histórico'}
                            </p>}
                        </div>
                        <Badge variant="outline">{queueStatus[item.status]}</Badge>
                        {item.status === 'pending' && <DecisionTriage id={item.id} />}
                    </li>)}
                </ul>}
            <p className="text-xs text-muted-foreground">Até 20 tarefas, pendentes primeiro. A triagem regista a decisão do administrador autenticado; não aprova nem executa operações financeiras.</p>
        </Card>}
        {!office.available ? <Card className="p-4"><p role="status">Histórico indisponível. Confirme a migração do Gabinete Digital.</p></Card>
            : !latest ? <Card className="p-4"><h2 className="font-semibold">Ainda sem execuções</h2><p className="mt-2 text-sm text-muted-foreground">Inicie uma observação manual como administrador. Atualizar o histórico não executa o agente.</p></Card>
            : <>
                <Card className="p-4 space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="font-semibold">Última observação</h2>
                        <Badge variant="outline">{decisions[latest.decision]}</Badge>
                    </div>
                    <p className="text-xs text-muted-foreground">{formatDate(latest.finished_at)} · {latest.trigger_channel === 'web_authenticated' ? 'Sessão autenticada' : latest.trigger_channel === 'console' ? 'Consola' : latest.trigger_channel === 'scheduled' ? 'Agendamento' : 'Origem histórica'} · Limite: {latest.sample_limit} · Chamadas externas: {latest.external_calls}</p>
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

const statuses: Record<string, string> = { review_extraction: 'Comprovativo por interpretar', waiting_statement: 'A aguardar extrato', bank_candidate: 'Candidato bancário localizado', review_bank: 'Rever correspondência bancária', review_allocation: 'Validar alocação', reconciled: 'Conciliado' };
const reasons: Record<string, string> = { unsupported_proof_format: 'Formato por interpretar', attachment_size_limit: 'Mensagem acima do limite', import_statement: 'Importar extrato', exact_bank_candidate: 'Correspondência exata de data, valor e descritivo', exact_window_bank_candidate: 'Referência e valor coincidem; movimento dentro da janela bancária', window_bank_match_ambiguous: 'Existe outra transferência ou outro comprovativo possível na janela bancária', window_invoice_date_requires_review: 'A mensalidade tem data posterior à data mais antiga do pagamento', duplicate_claim: 'Possível comprovativo repetido', already_or_partially_allocated: 'Movimento já alocado total ou parcialmente', ambiguous_bank_rows: 'Vários movimentos correspondentes', bank_not_matched: 'Sem correspondência exata', same_date_amount_review: 'Data e valor coincidem; confirmar ordenante e destino', window_amount_review: 'Movimento localizado dentro da janela de pesquisa; validar correspondência', existing_payment_linked: 'Comprovativo associado a pagamento já conciliado', existing_payment_needs_review: 'Pagamento associado alterado — validar conciliação', scheduled_not_payment: 'Transferência agendada — não confirma pagamento', document_unrecognized_or_conflicting: 'Documento não reconhecido ou divergente', multiple_attachments: 'Vários anexos por rever', text_format_or_beneficiary_mismatch: 'Texto ou beneficiário não reconhecido', invalid_evidence: 'Dados insuficientes', explicit_invoice_reference_required: 'Referência única de mensalidade necessária', bank_changed_or_previously_allocated: 'Movimento alterado ou já alocado', invoice_not_unique_or_not_open: 'Mensalidade não única ou não disponível', document_extraction_requires_review: 'Confirmar o comprovativo documental antes de conciliar', document_bank_match_ambiguous: 'Existe outra transferência ou outro comprovativo possível — confirmar correspondência', document_invoice_date_requires_review: 'Confirmar a mensalidade relativamente à data do pagamento', canonical_validation_failed: 'Validação financeira impediu a operação', canonical_payment_confirmed: 'Pagamento registado no fluxo canónico', known_payer_payment_confirmed: 'Pagamento de ordenante conhecido conciliado', payment_reversed_manual_review: 'Conciliação revertida — validar manualmente' };

const money = (cents: number | null) => cents === null ? 'Valor por interpretar' :
    new Intl.NumberFormat('pt-PT', { style: 'currency', currency: 'EUR' }).format(cents / 100);

function EvidenceCase({ item }: { item: PaymentEvidenceItem }) {
    const bank = item.bank_review;
    const action = item.status === 'review_extraction' ? 'Consultar o comprovativo no email do clube'
        : item.status === 'waiting_statement' ? 'Aguardar a importação do extrato'
        : item.status === 'reconciled' ? null
        : bank?.id ? 'Conferir a associação e distribuição no Banco'
        : 'Conferir o extrato e o comprovativo no Financeiro';

    return <li className="space-y-3 px-4 py-4 sm:px-5">
        <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="min-w-0 flex-1">
                <p className="text-sm font-semibold break-words">{item.subject ?? 'Sem assunto'}</p>
                <p className="mt-1 text-xs text-muted-foreground">{formatDate(item.received_at)}</p>
            </div>
            <div className="shrink-0 text-right">
                <p className="text-sm font-semibold tabular-nums">{money(item.amount_cents)}</p>
                <Badge variant={item.status === 'reconciled' ? 'secondary' : 'outline'} className="mt-1 whitespace-normal text-right">{statuses[item.status] ?? 'Rever'}</Badge>
            </div>
        </div>
        <p className="text-sm text-muted-foreground">{reasons[item.reason ?? ''] ?? 'Rever evidência'}</p>
        {bank?.confirmed_payer_target && !bank.payer_ambiguous && <p className="text-sm">Ordenante associado a <strong>{bank.confirmed_payer_target}</strong></p>}
        {bank?.payer_ambiguous && <p className="text-sm font-medium text-amber-700 dark:text-amber-400">Ordenante associado a vários titulares.</p>}
        {(bank || item.proof_date || item.proof_reference) && <details className="rounded-md border bg-muted/20 px-3 py-2 text-sm">
            <summary className="cursor-pointer font-medium">Ver análise e propostas</summary>
            <div className="mt-2 space-y-3">
                {item.proof_date && <p className="break-words">Comprovativo: {item.proof_date} · {item.proof_reference ?? 'Sem descritivo'}</p>}
                {bank && <>
                    <div className="space-y-1">
                        <p className="font-medium">Movimento bancário candidato</p>
                        <p className="break-words">{bank.date} · {bank.description} · {money(bank.amount_cents)}</p>
                        <p>Por conciliar: {money(bank.available_cents)}</p>
                        {!bank.confirmed_payer_target && !bank.payer_ambiguous && <p>Ordenante sem associação confirmada única.</p>}
                    </div>
                    {!!bank.proposals?.length && <div className="space-y-2 border-t pt-2">
                        <p className="font-medium">Propostas existentes do Financeiro</p>
                        {bank.proposals.map(proposal => <div key={proposal.id} className="rounded border bg-background p-3">
                            <p className="font-medium">{proposal.target ?? 'Titular por confirmar'}</p>
                            <p>Distribuição proposta: {money(proposal.allocated_cents)} · Por distribuir: {money(proposal.unallocated_cents)}</p>
                            {proposal.explanation && <p className="mt-1 break-words text-muted-foreground">{proposal.explanation}</p>}
                        </div>)}
                    </div>}
                </>}
            </div>
        </details>}
        {action && <div className="flex flex-wrap items-center justify-between gap-2">
            <p className="text-sm font-medium">{action}</p>
            {item.status !== 'review_extraction' && item.status !== 'waiting_statement' && bank?.id &&
                <Button asChild size="sm"><a href={'/financeiro?tab=banco&bank_statement_id=' + encodeURIComponent(bank.id)}>Abrir movimento no Banco</a></Button>}
            {item.status !== 'review_extraction' && item.status !== 'waiting_statement' && !bank?.id &&
                <Button asChild variant="outline" size="sm"><a href="/financeiro?tab=banco">Abrir Banco</a></Button>}
        </div>}
    </li>;
}

type WorkspaceView = 'work' | 'activity' | 'technical';

export function DigitalOfficePanel({ office, onRefresh, refreshing = false }: {
    office: OfficeOverview;
    onRefresh: () => void;
    refreshing?: boolean;
}) {
    const [view, setView] = useState<WorkspaceView>('work');
    const evidence = office.payment_evidence;
    const work = evidence?.work_items ?? [];
    const open = evidence?.open_count ?? null;
    const waiting = evidence?.waiting_statement ?? null;
    const page = evidence?.work_page ?? 1;
    const lastPage = evidence?.work_last_page ?? 1;

    function changePage(next: number) {
        router.get('/dashboard', { mode: 'admin', section: 'gabinete-digital', evidence_page: next }, {
            only: ['office'], preserveState: true, preserveScroll: true, replace: true,
        });
    }

    return <div className="mx-auto w-full max-w-6xl space-y-5 pb-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 className="text-xl font-semibold tracking-tight">Trabalho do clube</h2>
                <p className="mt-1 text-sm text-muted-foreground">Acompanhar pagamentos e tratar exceções.</p>
            </div>
            <Button variant="outline" size="sm" onClick={onRefresh} disabled={refreshing}>{refreshing ? 'A consultar…' : 'Atualizar'}</Button>
        </div>
        <nav aria-label="Vistas do Gabinete Digital" className="flex flex-wrap items-center gap-1 border-b pb-2">
            {([['work', 'Por tratar'], ['activity', 'Atividade'], ['technical', 'Configuração e diagnóstico']] as const).map(([key, label]) =>
                <Button key={key} type="button" size="sm" variant={view === key ? 'default' : 'ghost'}
                    aria-pressed={view === key} onClick={() => setView(key)}>{label}</Button>)}
        </nav>

        {view === 'work' && <>
            <div className="grid gap-3 sm:grid-cols-3">
                {([
                    ['Comprovativos por tratar', open, 'text-foreground'],
                    ['A aguardar extrato', waiting, 'text-amber-700 dark:text-amber-400'],
                    ['Comprovativos conciliados', evidence?.reconciled ?? null, 'text-emerald-700 dark:text-emerald-400'],
                ] as const).map(([label, count, color]) => <Card key={label} className="p-4 sm:p-5">
                    <p className="text-sm text-muted-foreground">{label}</p>
                    <p className={'mt-2 text-3xl font-semibold tabular-nums ' + color}>{count ?? '—'}</p>
                </Card>)}
            </div>
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
                <span>{evidence?.enabled ? 'Receção Gmail autorizada' : 'Receção Gmail desativada'}</span>
                <span>·</span><span>{evidence?.auto_reconcile_enabled ? 'Conciliação automática restrita autorizada' : 'Conciliação automática desativada'}</span>
                <span>·</span><span>Emissão fiscal automática indisponível</span>
            </div>
            {waiting !== null && waiting > 0 && <Card className="flex flex-wrap items-center justify-between gap-3 border-amber-200 bg-amber-50/60 p-4 dark:bg-amber-950/20 dark:border-amber-900">
                <div>
                    <p className="font-semibold">Importar extrato bancário</p>
                    <p className="mt-1 text-sm text-muted-foreground">{waiting} comprovativo(s) a aguardar o extrato. Serão reavaliados no próximo ciclo se a receção estiver ativa.</p>
                </div>
                <Button asChild variant="outline" size="sm"><a href="/financeiro?tab=banco">Ir ao Banco</a></Button>
            </Card>}
            <Card className="overflow-hidden">
                <div className="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-4 sm:px-5">
                    <div>
                        <h3 className="font-semibold">Comprovativos por tratar</h3>
                        <p className="mt-1 text-xs text-muted-foreground">Casos ainda não concluídos, do mais antigo para o mais recente.</p>
                    </div>
                    {open !== null && <Badge variant="outline">{open} por tratar</Badge>}
                </div>
                {!evidence?.available ? <p role="status" className="p-5 text-sm text-muted-foreground">Lista de comprovativos indisponível.</p>
                    : !work.length ? <p className="p-5 text-sm text-muted-foreground">{open === 0 ? 'Nenhum comprovativo por tratar.' : 'Não há casos nesta página. Atualize a lista.'}</p>
                    : <ul className="divide-y">{work.map(item => <EvidenceCase key={item.id} item={item} />)}</ul>}
                {lastPage > 1 && <div className="flex flex-wrap items-center justify-between gap-2 border-t px-4 py-3">
                    <Button type="button" size="sm" variant="outline" disabled={page <= 1} onClick={() => changePage(page - 1)}>Anterior</Button>
                    <span className="text-sm text-muted-foreground">Página {page} de {lastPage}</span>
                    <Button type="button" size="sm" variant="outline" disabled={page >= lastPage} onClick={() => changePage(page + 1)}>Seguinte</Button>
                </div>}
            </Card>
            <div className="grid gap-3 sm:grid-cols-2">
                <Card className="flex flex-wrap items-center justify-between gap-3 p-4">
                    <div><h3 className="font-semibold">Conciliação bancária</h3><p className="text-xs text-muted-foreground mt-1">Gerir extratos e propostas existentes.</p></div>
                    <Button asChild variant="outline" size="sm"><a href="/financeiro?tab=banco">Abrir Banco</a></Button>
                </Card>
                <Card className="flex flex-wrap items-center justify-between gap-3 p-4">
                    <div><h3 className="font-semibold">Recibos e documentos fiscais</h3><p className="text-xs text-muted-foreground mt-1">Consultar a fila fiscal existente.</p></div>
                    <Button asChild variant="outline" size="sm"><a href="/financeiro?tab=emissao-fiscal">Abrir Emissão Fiscal</a></Button>
                </Card>
            </div>
        </>}

        {view === 'activity' && <Card className="overflow-hidden">
            <div className="border-b px-4 py-4 sm:px-5">
                <h3 className="font-semibold">Últimos comprovativos recebidos</h3>
                <p className="mt-1 text-xs text-muted-foreground">Até 20 mensagens recentes, incluindo concluídas e em espera. Conciliado não significa recibo emitido.</p>
            </div>
            {!evidence?.available ? <p role="status" className="p-5">Atividade indisponível.</p>
                : !evidence.items.length ? <p className="p-5 text-sm text-muted-foreground">Ainda não foram recebidos comprovativos pelo ClubOS.</p>
                : <ul className="divide-y">{evidence.items.map(item => <EvidenceCase key={item.id} item={item} />)}</ul>}
        </Card>}

        {view === 'technical' && <>
            <p className="text-sm text-muted-foreground">Controlos dos agentes de observação e histórico técnico. Esta triagem não substitui a decisão financeira.</p>
            <TechnicalOfficePanel office={office} refreshing={refreshing} />
        </>}
    </div>;
}
