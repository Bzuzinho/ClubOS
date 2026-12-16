import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import axios from 'axios';
import { FinancePeriodContext, financePeriod } from './FinancePeriod';
import { WintouchObservation } from './WintouchObservation';

vi.mock('axios', () => ({ default: { post: vi.fn(), isAxiosError: () => false } }));
afterEach(() => {
  vi.unstubAllGlobals();
  vi.clearAllMocks();
});

const row = { id: 'one', type: 'FATREC', number: '1681', date: '2026-09-11', client: 'Titular A', cents: 9000,
  lines: ['Mensalidade setembro 2026'], matches: [{ id: 'bank', date: '2026-09-14', cents: 9000, description: 'TRF DE TITULAR A' }],
  fees: [{ name: 'Atleta A', month: '2026-09', cents: 9000, status: 'pendente' }] };

it('obtém o detalhe automaticamente, separa as exceções e aguarda autorização para liquidar', async () => {
  let reads = 0;
  const request = vi.fn(async () => ({
    ok: true, json: async () => ({
      run: 'sync', refresh: reads++ ? [] : ['one'], fingerprint: 'hash',
      rows: [{ ...row, reason: null, plan: { bank: 'bank', amount: 9000 } },
        { ...row, id: 'two', number: '1682', client: 'Titular B', reason: 'Confirmar titular pelo NIF', matches: [], fees: [] }],
    }),
  }));
  vi.stubGlobal('route', (name: string) => '/' + name);
  vi.stubGlobal('fetch', request);
  vi.stubGlobal('confirm', vi.fn(() => false));
  render(<FinancePeriodContext.Provider value={financePeriod('season', '2026-09-01')}>
    <WintouchObservation />
  </FinancePeriodContext.Provider>);
  await screen.findByText('Confirmar titular pelo NIF');
  expect(screen.queryByText('TRF DE TITULAR A')).toBeNull();
  expect(request).toHaveBeenCalledTimes(2);
  expect(axios.post).toHaveBeenCalledWith('/configuracoes.wintouch.sync', { detail: 'one', run: 'sync' }, expect.anything());
  fireEvent.click(screen.getByText(/Coincidências exatas/));
  expect(screen.getByText('TRF DE TITULAR A')).toBeTruthy();
  expect(screen.getByText(/Atleta A/)).toBeTruthy();
  fireEvent.click(screen.getByText('Conciliar todas as exatas'));
  expect(axios.post).toHaveBeenCalledTimes(1);
  vi.stubGlobal('confirm', vi.fn(() => true));
  vi.mocked(axios.post).mockResolvedValueOnce({ data: { confirmed: 1, settled: 1 } });
  fireEvent.click(screen.getByText('Conciliar todas as exatas'));
  await waitFor(() => expect(axios.post).toHaveBeenCalledWith('/financeiro.bank-reconciliation-suggestions.confirm-receipts',
    { from: '2026-09-01', to: '2027-07-31', run: 'sync', fingerprint: 'hash' }));
});

it('atualiza o índice após o extrato, espera pelas sugestões e usa a parcela do Excel sem calcular diferenças pelo nome', async () => {
  vi.stubGlobal('route', (name: string) => '/' + name);
  const read = vi.fn(async () => ({ ok: true, json: async () => ({
    refresh: [], opening: {bank:['Parcela registada 50,00 €']}, rows: [{ ...row, cents: 6000, reason: 'Conferir valor' }],
    fiscal: {bank: [{kind:'Movimento', cents: 2000, status:'pending'}]},
  }) }));
  vi.stubGlobal('fetch', read);
  vi.mocked(axios.post).mockResolvedValue({data:{done:true}});
  const labels = vi.fn();
  let resolve!: () => void;
  const ready = new Promise<void>(done => {resolve=done;});
  render(<FinancePeriodContext.Provider value={financePeriod('season', '2026-09-01')}>
    <WintouchObservation bankMode sync={{ready}} onBankRows={labels}/>
  </FinancePeriodContext.Provider>);
  await screen.findByText(/aguardar as sugestões/);
  expect(read).not.toHaveBeenCalled();
  expect(axios.post).toHaveBeenCalledTimes(5);
  resolve();
  await screen.findByText(/Ver detalhes e exceções/);
  expect(labels).toHaveBeenLastCalledWith({bank: ['Parcela registada 50,00 €', expect.stringContaining('conferir recibos')]});
  expect(axios.post).toHaveBeenCalledTimes(5);
});

it('separa saldos já pagos do lote a criar e respeita o cancelamento', async () => {
  vi.stubGlobal('route', (name: string) => '/' + name);
  vi.stubGlobal('confirm', vi.fn(() => false));
  vi.stubGlobal('fetch', vi.fn(async () => ({ok:true,json:async()=>({
    refresh:[],rows:[],run:'run',history:{token:'token',receipts:1,unread:[],missing:0,carry:[
      {row:3,name:'Exemplo',description:'Dívida',amount:-7500,paid:2500,open:2500,bankCount:0,
        plan:{months:['2026-07'],rate:2500}},
    ]},
  })})));
  render(<FinancePeriodContext.Provider value={financePeriod('season','2026-09-01')}>
    <WintouchObservation bankMode />
  </FinancePeriodContext.Provider>);
  fireEvent.click(await screen.findByText(/saldos de abertura/));
  expect(screen.getByText(/pago 25,00.*em aberto 25,00/)).toBeTruthy();
  fireEvent.click(screen.getByText(/Mensalidades a criar · 1/));
  expect(axios.post).not.toHaveBeenCalled();
});
