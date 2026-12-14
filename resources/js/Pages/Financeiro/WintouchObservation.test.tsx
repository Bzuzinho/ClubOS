import { fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { FinancePeriodContext, financePeriod } from './FinancePeriod';
import { WintouchObservation } from './WintouchObservation';

afterEach(() => vi.unstubAllGlobals());

it('consulta apenas a pedido e filtra os indícios sem enviar alterações', async () => {
  const request = vi.fn(async () => ({
    ok: true, json: async () => ({
      dates: {}, documents: [
        { id: 'a', status: 'candidate', date: '2026-09-10', candidates: [{ name: 'Atleta A', month: '2026-09' }] },
        { id: 'b', status: 'event', category: 'donativo', candidates: [] },
      ],
    }),
  }));
  vi.stubGlobal('route', () => '/receipts');
  vi.stubGlobal('fetch', request);
  render(<FinancePeriodContext.Provider value={financePeriod('season', '2026-09-01')}>
    <WintouchObservation />
  </FinancePeriodContext.Provider>);
  expect(request).not.toHaveBeenCalled();
  fireEvent.click(screen.getByText('Analisar período'));
  await screen.findByText(/Atleta A/);
  fireEvent.change(screen.getByLabelText('Resultado da conferência'), { target: { value: 'event' } });
  expect(screen.queryByText(/Atleta A/)).toBeNull();
  expect(screen.getByText(/donativo/)).toBeTruthy();
  expect(request.mock.calls).toEqual([['/receipts?observe=1&from=2026-09-01&to=2027-07-31',
    { headers: { Accept: 'application/json' }, cache: 'no-store' }]]);
});
