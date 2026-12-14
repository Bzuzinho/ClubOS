import { fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { RecoveryObservation } from './RecoveryObservation';

afterEach(() => vi.unstubAllGlobals());

it('distingue saldo por distribuir e pedidos já existentes sem somar ou emitir', async () => {
  const request = vi.fn(async () => ({
    ok: true, json: async () => ({ items: [
      { id: 'b', title: 'TRF teste', kind: 'bank', date: '2026-09-10', cents: 6000 },
      { id: 'f', title: 'Atleta · 2026-07', kind: 'queued', date: '2026-09-10', cents: 3000 },
    ] }),
  }));
  vi.stubGlobal('route', () => '/receipts');
  vi.stubGlobal('fetch', request);
  render(<RecoveryObservation />);
  fireEvent.click(screen.getByText('Conferir recebimentos'));
  await screen.findByText(/TRF teste/);
  expect(screen.queryByText(/Atleta ·/)).toBeNull();
  fireEvent.click(screen.getByText('Já na fila de emissão'));
  expect(screen.getByText(/Atleta ·/)).toBeTruthy();
  expect(screen.queryByText(/TRF teste/)).toBeNull();
  expect(request).toHaveBeenCalledTimes(1);
});
