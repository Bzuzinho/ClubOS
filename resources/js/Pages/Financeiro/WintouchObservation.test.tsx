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
