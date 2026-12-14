import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import { ReceiptImportsTab } from './ReceiptImportsTab';

vi.mock('@inertiajs/react', () => ({ router: { reload: vi.fn() } }));
afterEach(() => vi.unstubAllGlobals());

it('limpa seleções ocultas e consulta páginas do extrato sem liquidar', async () => {
  const item = { id:'one', file_name:'a.pdf', numero_recibo:'RC-123', confidence_score:80, status:'matched', valor:30, recibo_emitido_em:'2026-10-04' };
  const duplicate = { ...item, id:'two', file_name:'b.pdf', status:'duplicate' };
  const get = vi.fn(async (url:string) => ({
    ok:true,
    json:async () => url.includes('receipt-imports')
      ? {batches:[{id:'batch',items:[item,duplicate],items_count:2,imported_count:0}]}
      : {data:[], total:28},
  }));
  vi.stubGlobal('route', (name:string)=>'/'+name);
  vi.stubGlobal('fetch', get);
  render(<ReceiptImportsTab canEdit/>);
  await screen.findByText('a.pdf');
  fireEvent.click(screen.getAllByRole('checkbox')[0]);
  expect(screen.getByText(/Selecionados 1/).textContent).toContain('30.00');
  const filter = screen.getByLabelText('Filtrar recibos');
  fireEvent.change(filter,{target:{value:'duplicate'}});
  expect(screen.queryByText('a.pdf')).toBeNull();
  fireEvent.change(filter,{target:{value:'bank'}});
  expect(screen.getByText(/Selecionados 0/)).toBeTruthy();
  fireEvent.click(screen.getByRole('button',{name:'Banco'}));
  await screen.findByText(/Página 1 de 2/);
  fireEvent.click(screen.getByText('Seguinte'));
  await waitFor(()=>expect(get.mock.calls[get.mock.calls.length-1]?.[0]).toContain('page=2'));
  expect(get.mock.calls[get.mock.calls.length-1]?.[0]).toContain('receipt_date=2026-10-04');
  expect(get.mock.calls.every(([url])=>!url.includes('commit'))).toBe(true);
});
