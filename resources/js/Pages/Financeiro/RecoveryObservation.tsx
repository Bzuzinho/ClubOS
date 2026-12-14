import { useState } from 'react';
import { Button } from '@/Components/ui/button';
import { periodDate, useFinancePeriod } from './FinancePeriod';

const labels = {
  bank: 'Entradas por conciliar',
  check: 'Sem pedido fiscal registado',
  queued: 'Já na fila de emissão',
  review: 'Pedido fiscal a rever',
};
type Kind = keyof typeof labels;
interface Item {
  id: string;
  kind: Kind;
  date: string;
  title: string;
  cents: number;
  bank?: boolean;
  partial?: boolean;
  suggestions?: { name: string | null; score: number; family: boolean }[];
}
const euros = (cents: number) => (cents / 100).toLocaleString('pt-PT', { style: 'currency', currency: 'EUR' });

export function RecoveryObservation() {
  const period = useFinancePeriod();
  const [rows, setRows] = useState<Item[]>();
  const [kind, setKind] = useState<Kind>('bank');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(false);
  const [query, setQuery] = useState('');
  async function load() {
    setBusy(true);
    setError(false);
    setRows(undefined);
    try {
      const params = new URLSearchParams({ recovery: '1', from: period.from, to: period.to });
      const response = await fetch(route('financeiro.receipt-imports.index') + '?' + params, {
        headers: { Accept: 'application/json' }, cache: 'no-store',
      });
      if (!response.ok) throw Error();
      const data: { items: Item[] } = await response.json();
      setRows(data.items);
      setQuery('');
      setKind(data.items[0]?.kind ?? 'bank');
    } catch {
      setError(true);
    } finally {
      setBusy(false);
    }
  }
  const visible = rows?.filter(row => row.kind === kind && [row.title, ...row.suggestions?.map(s => s.name) ?? []]
    .join(' ').toLowerCase().includes(query.trim().toLowerCase())) ?? [];
  return <section className="mb-4 space-y-3 rounded-lg border bg-card p-4 text-sm">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h3 className="font-semibold">Banco e mensalidades sem recibo associado</h3>
      <Button type="button" disabled={busy} onClick={load}>{busy ? 'A consultar…' : 'Conferir recebimentos'}</Button>
    </div>
    <p>O banco mostra o saldo de entradas por identificar. As outras listas mostram pagamentos de mensalidades sem recibo associado no ClubOS. Podem incluir a mesma verba. Confirme a emissão na Wintouch antes de agir.</p>
    {error && <p role="alert">Não foi possível consultar os recebimentos. Tente novamente.</p>}
    {rows && <>
      <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
        {(Object.keys(labels) as Kind[]).map(key => {
          const group = rows.filter(r => r.kind === key);
          return <button key={key} type="button" aria-pressed={kind === key}
            onClick={() => { setKind(key); setQuery(''); }}
            className="rounded border p-2 text-left aria-pressed:border-primary aria-pressed:bg-muted">
            {labels[key]}<strong className="block">{group.length} · {euros(group.reduce((sum, r) => sum + r.cents, 0))}</strong>
          </button>;
        })}
      </div>
      <input className="rounded border bg-background p-2" aria-label="Pesquisar recebimentos" placeholder="Descrição, nome ou mês" value={query} onChange={e => setQuery(e.target.value)}/>
      <div className="max-h-64 overflow-auto">
        {!visible.length && <p>Sem registos nesta seleção.</p>}
        {visible.map(r => <div key={r.id} className="flex flex-wrap items-start justify-between gap-2 border-t py-2">
          <div>{periodDate(r.date)} · {r.title}
            {r.kind === 'bank' ? <div className="text-xs">{r.suggestions?.length ?
              r.suggestions.map(s => (s.name || 'Titular por confirmar') + (s.family ? ' · agregado' : '') + ' · pontuação ' + s.score).join(' / ')
              : 'Sem sugestão bancária registada'}</div> :
              <div className="text-xs">{r.partial ? 'Pagamento parcial' : 'Mensalidade paga'} · {r.bank ? 'Com ligação bancária no pagamento' : 'Verificar origem do pagamento'}</div>}
          </div>
          <strong>{euros(r.cents)}</strong>
        </div>)}
      </div>
    </>}
  </section>;
}
