import { fireEvent, render, screen } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import { router } from '@inertiajs/react';

vi.mock('@inertiajs/react', () => ({ router: { post: vi.fn() } }));
import { DigitalOfficePanel, type OfficeOverview } from './DigitalOfficePanel';

const base: OfficeOverview = {
    available: true,
    agent: { key: 'finance.reconciliation-observation', label: 'Observação da conciliação bancária', mode: 'observation' },
    history_limit: 20,
    runs: [],
};

it('distingue ausência de evidência de uma execução e atualiza só o histórico', () => {
    const refresh = vi.fn();
    render(<DigitalOfficePanel office={base} onRefresh={refresh} />);
    expect(screen.getByText('Ainda sem execuções')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Atualizar histórico' }));
    expect(refresh).toHaveBeenCalledTimes(1);
});

it('mostra divergências reais e filtra observações sem as transformar em tarefas', () => {
    render(<DigitalOfficePanel office={{ ...base, runs: [
        { id: 'a', decision: 'review_required', finished_at: '2026-12-17T12:00:00Z', sample_limit: 250, external_calls: 0, metrics: { sample: 8, wrong_amount: 2 } },
        { id: 'b', decision: 'insufficient_evidence', finished_at: '2026-12-16T12:00:00Z', sample_limit: 250, external_calls: 0, metrics: { sample: 1 } },
    ] }} onRefresh={vi.fn()} />);
    expect(screen.getByText('Montante divergente')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Consultar Financeiro' })).toBeTruthy();
    fireEvent.change(screen.getByLabelText('Filtrar histórico'), { target: { value: 'failed' } });
    expect(screen.getByText('Sem execuções nesta seleção.')).toBeTruthy();
});


it('mostra tarefas persistidas, distintas das classificações do histórico', () => {
    render(<DigitalOfficePanel office={{ ...base, decision_queue: {
        available: true, pending_count: 7, items: [
            { id: 'task-a', run_id: 'run-a', kind: 'review_required', status: 'pending', created_at: '2026-12-17T12:00:00Z', reviewed_at: null },
        ],
    } }} onRefresh={vi.fn()} />);
    expect(screen.getByText('Caixa de decisões')).toBeTruthy();
    expect(screen.getByText('7 pendentes')).toBeTruthy();
    expect(screen.getByText('Pendente')).toBeTruthy();
    expect(screen.getByText('Tarefa: task-a')).toBeTruthy();
    expect(screen.queryByRole('button', { name: /aprovar/i })).toBeNull();
});


it('exige um motivo e envia apenas a tarefa, o resultado e o motivo', () => {
    render(<DigitalOfficePanel office={{ ...base, decision_queue: {
        available: true, pending_count: 1, items: [
            { id: 'task-b', run_id: 'run-b', kind: 'review_required', status: 'pending', created_at: '2026-12-17T12:00:00Z', reviewed_at: null },
        ],
    } }} onRefresh={vi.fn()} />);
    const button = screen.getByRole('button', { name: 'Registar triagem' }) as HTMLButtonElement;
    expect(button.disabled).toBe(true);
    fireEvent.change(screen.getByLabelText('Motivo da triagem'), { target: { value: 'investigation_required' } });
    expect(button.disabled).toBe(false);
    fireEvent.click(button);
    expect(router.post).toHaveBeenCalledWith('/dashboard/gabinete-digital/triagem', {
        id: 'task-b', resolution: 'acknowledged', reason: 'investigation_required',
    }, expect.any(Object));
});


it('executa somente a observação manual definida pelo servidor', () => {
    render(<DigitalOfficePanel office={{ ...base, agent: {
        ...base.agent, execution: { manual_web_limit: 25, manual_console_limit: 1000, business_writes: false, external_calls: false, scheduled: false },
    }, decision_queue: { available: true, pending_count: 0, items: [] } }} onRefresh={vi.fn()} />);
    const button = screen.getByRole('button', { name: 'Executar observação' });
    fireEvent.click(button);
    expect(router.post).toHaveBeenCalledWith('/dashboard/gabinete-digital/observar', {}, expect.any(Object));
});


it('distingue orçamento desativado e reservas de custo registado', () => {
    render(<DigitalOfficePanel office={{ ...base, budget: {
        available: true, period: '2026-12', currency: 'EUR', reservations_enabled: false,
        limit_micros: 0, spent_micros: 0, reserved_micros: 0, prior_pending_micros: 0,
        remaining_micros: 0, overrun: false,
    } }} onRefresh={vi.fn()} />);
    expect(screen.getByText('Orçamento de IA')).toBeTruthy();
    expect(screen.getByText('Reservas desativadas')).toBeTruthy();
    expect(screen.getByText('Custo registado')).toBeTruthy();
    expect(screen.getByText('Disponível para reservar')).toBeTruthy();
});


it('executa somente o cenário fictício escolhido e distingue simulações do histórico real', () => {
    render(<DigitalOfficePanel office={{ ...base, simulation: {
        available: true, scenarios: { divergences: 'Divergências na amostra' }, provider: 'simulated-v1', items: [],
    } }} onRefresh={vi.fn()} />);
    expect(screen.getByText('Simulação local')).toBeTruthy();
    expect(screen.getByText('Ainda sem simulações.')).toBeTruthy();
    const button = screen.getByRole('button', { name: 'Executar simulação' }) as HTMLButtonElement;
    expect(button.disabled).toBe(true);
    fireEvent.change(screen.getByLabelText('Cenário de teste'), { target: { value: 'divergences' } });
    fireEvent.click(button);
    expect(router.post).toHaveBeenCalledWith('/dashboard/gabinete-digital/simular', { scenario: 'divergences' }, expect.any(Object));
});


it('bloqueia a ativação até existir observação manual e permite opt-in explícito', () => {
    const schedule = {
        available: true, enabled: false, effective: false, can_enable: false,
        block_reason: 'manual_observation_required' as const, time: '06:30', timezone: 'Europe/Lisbon', limit: 25, updated_at: null,
    };
    const { rerender } = render(<DigitalOfficePanel office={{ ...base, schedule }} onRefresh={vi.fn()} />);
    const button = screen.getByRole('button', { name: 'Ativar agendamento' }) as HTMLButtonElement;
    expect(button.disabled).toBe(true);
    rerender(<DigitalOfficePanel office={{ ...base, schedule: { ...schedule, can_enable: true, block_reason: null } }} onRefresh={vi.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Ativar agendamento' }));
    expect(router.post).toHaveBeenCalledWith('/dashboard/gabinete-digital/agendamento', { enabled: true }, expect.any(Object));
});


it('apresenta o agente fiscal registado e envia exclusivamente a sua chave', () => {
    render(<DigitalOfficePanel office={{ ...base, decision_queue: { available: true, pending_count: 0, items: [] },
        additional_agents: [{ agent: {
            key: 'fiscal.document-observation', label: 'Observação de documentos fiscais', mode: 'observation',
            execution: { manual_web_limit: 25, manual_console_limit: 100, business_writes: false, external_calls: false, scheduled: false },
            metric_labels: { pending: 'Pedidos pendentes' },
        }, runs: [{
            id: 'fiscal-run', decision: 'review_required', sample_limit: 25,
            external_calls: 0, finished_at: '2026-12-17T12:00:00Z', metrics: { pending: 3 },
        }] }],
    }} onRefresh={vi.fn()} />);
    expect(screen.getByText('Pedidos pendentes')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Executar Observação de documentos fiscais' }));
    expect(router.post).toHaveBeenCalledWith('/dashboard/gabinete-digital/observar', {
        selected_agent: 'fiscal.document-observation',
    }, expect.any(Object));
});

it('distingue a amostra de Tesouraria e seleciona apenas o agente autorizado', () => {
    render(<DigitalOfficePanel office={{ ...base, decision_queue: { available: true, pending_count: 0, items: [] }, additional_agents: [{ agent: {
        key: 'treasury.current-account-observation', label: 'Observação de Tesouraria', mode: 'observation',
        description: 'Valores da amostra, não totais do clube.',
        sample_label: 'contas de utilizadores',
        execution: { manual_web_limit: 10, manual_console_limit: 50, business_writes: false, external_calls: false, scheduled: false },
        metric_labels: { debt_accounts: 'Contas com saldo devedor' },
    }, runs: [{
        id: 'treasury-run', decision: 'review_required', sample_limit: 10,
        external_calls: 0, finished_at: '2026-12-17T12:00:00Z', metrics: { debt_accounts: 2 },
    }] }] }} onRefresh={vi.fn()} />);
    expect(screen.getByText('Até 10 contas de utilizadores')).toBeTruthy();
    expect(screen.getByText('Valores da amostra, não totais do clube.')).toBeTruthy();
    expect(screen.getByText('Contas com saldo devedor')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Executar Observação de Tesouraria' }));
    expect(router.post).toHaveBeenCalledWith('/dashboard/gabinete-digital/observar', {
        selected_agent: 'treasury.current-account-observation',
    }, expect.any(Object));
});

it('não permite executar Tesouraria quando a caixa de decisões está indisponível', () => {
    render(<DigitalOfficePanel office={{ ...base, decision_queue: { available: false, pending_count: null, items: [] },
        additional_agents: [{ agent: {
            key: 'treasury.current-account-observation', label: 'Observação de Tesouraria', mode: 'observation',
            execution: { manual_web_limit: 10, manual_console_limit: 50, business_writes: false, external_calls: false, scheduled: false },
            sample_label: 'contas de utilizadores',
        }, runs: [] }],
    }} onRefresh={vi.fn()} />);
    expect(screen.getByText('Observação de Tesouraria')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Executar Observação de Tesouraria' })).toBeNull();
});

it('apresenta a Secretaria, encaminha para Membros e executa apenas a chave registada', () => {
    render(<DigitalOfficePanel office={{ ...base, decision_queue: { available: true, pending_count: 0, items: [] },
        additional_agents: [{ agent: {
            key: 'secretary.member-document-observation', label: 'Observação de Secretaria', mode: 'observation',
            execution: { manual_web_limit: 25, manual_console_limit: 100, business_writes: false, external_calls: false, scheduled: false },
            sample_label: 'membros ativos', metric_labels: { review_athletes: 'Atletas com sinal para revisão' },
        }, runs: [{
            id: 'secretary-run', decision: 'review_required', sample_limit: 25,
            external_calls: 0, finished_at: '2026-12-17T12:00:00Z', metrics: { review_athletes: 3 },
        }] }],
    }} onRefresh={vi.fn()} />);
    expect(screen.getByText('Até 25 membros ativos')).toBeTruthy();
    expect(screen.getByText('Atletas com sinal para revisão')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Consultar Membros' }).getAttribute('href')).toBe('/membros');
    fireEvent.click(screen.getByRole('button', { name: 'Executar Observação de Secretaria' }));
    expect(router.post).toHaveBeenCalledWith('/dashboard/gabinete-digital/observar', {
        selected_agent: 'secretary.member-document-observation',
    }, expect.any(Object));
});

it('apresenta a observação de Comunicação e encaminha para o módulo sem enviar', () => {
    render(<DigitalOfficePanel office={{ ...base, decision_queue: { available: true, pending_count: 0, items: [] },
        additional_agents: [{ agent: {
            key: 'communication.delivery-observation', label: 'Observação de Comunicação', mode: 'observation',
            execution: { manual_web_limit: 25, manual_console_limit: 100, business_writes: false, external_calls: false, scheduled: false },
            sample_label: 'registos de entrega', metric_labels: { exhausted: 'Tentativas esgotadas' },
        }, runs: [{
            id: 'communication-run', decision: 'review_required', sample_limit: 25,
            external_calls: 0, finished_at: '2026-12-17T12:00:00Z', metrics: { exhausted: 1 },
        }] }],
    }} onRefresh={vi.fn()} />);
    expect(screen.getByText('Até 25 registos de entrega')).toBeTruthy();
    expect(screen.getByText('Tentativas esgotadas')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Consultar Comunicação' }).getAttribute('href')).toBe('/comunicacao');
    fireEvent.click(screen.getByRole('button', { name: 'Executar Observação de Comunicação' }));
    expect(router.post).toHaveBeenCalledWith('/dashboard/gabinete-digital/observar', {
        selected_agent: 'communication.delivery-observation',
    }, expect.any(Object));
});
