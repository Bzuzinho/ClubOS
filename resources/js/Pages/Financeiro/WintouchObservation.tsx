import { RecoveryObservation } from './RecoveryObservation';
import axios from 'axios';
import { useEffect, useState } from 'react';
import { Button } from '@/Components/ui/button';
import { periodDate, useFinancePeriod } from './FinancePeriod';

interface Row {
  id: string;
  type: string;
  number: string;
  date: string;
  client: string | null;
  cents: number | null;
  lines: string[];
  matches: { id: string; date: string; description: string; cents: number; evidence: string; reconciled: boolean }[];
  fees: { name: string; month: string; status: string; cents: number }[];
  reason: string | null;
  plan: { link?: { payment: string } | null; bank: string; amount: number } | null;
}
const pendingLabels = { bank: 'Entrada sem conciliação exata', check: 'Mensalidade paga · verificar emissão', queued: 'Mensalidade paga · emissão pendente', review: 'Pedido fiscal a rever' };
type Pending = { id: string; kind: keyof typeof pendingLabels; date: string; title: string; cents: number; suggestions?: { name: string | null }[] };
type Report = { pending?: Pending[]; rows: Row[]; refresh: string[]; run: string; fingerprint: string };
const euros = (cents: number) => (cents / 100).toLocaleString('pt-PT', { style: 'currency', currency: 'EUR' });
const views = ['A resolver', 'Coincidências exatas', 'Já registados', 'Outros documentos', 'Entradas por distribuir', 'Pagas sem recibo local'];
function group(row: Row) {
  if (row.plan) return 1;
  if (row.reason === 'Registado no ClubOS') return 2;
  if (row.reason?.startsWith('Evento ·') || row.reason === 'Outro documento comercial') return 3;
  return 0;
}

export function WintouchObservation() {
  const { from, to } = useFinancePeriod();
  const [report, setReport] = useState<Report>();
  const [progress, setProgress] = useState('A cruzar recibos, extrato e mensalidades…');
  const [result, setResult] = useState('');
  const [view, setView] = useState(0);
  const [search, setSearch] = useState('');
  const [revision, setRevision] = useState(0);
  const [posting, setPosting] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    const signal = controller.signal;
    const read = async () => {
      const params = new URLSearchParams({ observe: '1', cross: '1', from, to });
      const response = await fetch(route('financeiro.receipt-imports.index') + '?' + params,
        { signal, headers: { Accept: 'application/json' }, cache: 'no-store' });
      if (!response.ok) throw Error(response.status === 409 ? 'Sincronize a Wintouch em Configurações → Clube.' : 'Não foi possível consultar os recibos.');
      return await response.json() as Report;
    };
    async function run() {
      setReport(undefined);
      setProgress('A cruzar recibos, extrato e mensalidades…');
      let data = await read();
      if (signal.aborted) return;
      const ids = data.refresh;
      if (ids.length) {
        let failures = 0;
        for (const [i, id] of ids.entries()) {
          if (signal.aborted) return;
          setProgress('A ler documentos Wintouch · ' + (i + 1) + ' de ' + ids.length);
          try {
            await axios.post(route('configuracoes.wintouch.sync'), { run: data.run, detail: id }, { signal });
            failures = 0;
          } catch (error) {
            if (signal.aborted) return;
            if (++failures >= 3 || (axios.isAxiosError(error) && [403, 429].includes(error.response?.status ?? 0))) break;
          }
        }
        data = await read();
      }
      if (!signal.aborted) {
        setReport(data);
        setProgress('');
        setView(0);
      }
    }
    void run().catch(error => {
      if (!signal.aborted) setProgress(error.message || 'Falha ao consultar o índice.');
    });
    return () => controller.abort();
  }, [from, to, revision]);

  const rows = report?.rows ?? [];
  const pending = report?.pending ?? [];
  const entries = pending.filter(r => r.kind === 'bank');
  const unpaidDocs = pending.filter(r => r.kind !== 'bank');
  const filtered = (view === 4 ? entries : unpaidDocs).filter(r => r.title?.toLowerCase().includes(search.trim().toLowerCase()));
  const exact = rows.filter(r => r.plan);
  const linked = exact.filter(r => r.plan?.link).length;
  const total = euros(exact.reduce((sum, r) => sum + (r.plan?.amount ?? 0), 0));
  const visible = rows.filter(row => group(row) === view &&
    [row.client, row.number, row.type, row.reason, ...row.lines, ...row.matches.map(m => m.description), ...row.fees.map(f => f.name)]
      .join(' ').toLowerCase().includes(search.trim().toLowerCase()));

  async function apply() {
    if (!report || posting || !window.confirm('Associar ' + exact.length + ' recibos (' + total + ')? Pagamentos já conciliados sem nova liquidação — ' + linked + '. Novas conciliações — ' + (exact.length - linked) + '.')) return;
    setPosting(true);
    try {
      const response = await axios.post(route('financeiro.bank-reconciliation-suggestions.confirm-receipts'),
        { from, to, run: report.run, fingerprint: report.fingerprint });
      setResult(response.data.confirmed + ' recibos associados · ' + response.data.linked + ' a pagamentos anteriores · ' + response.data.settled + ' mensalidades liquidadas agora.');
    } catch {
      setResult('Não foi possível confirmar o lote. Consulte a análise atualizada antes de repetir.');
    } finally {
      setPosting(false);
      setRevision(n => n + 1);
    }
  }

  return <section className="mb-4 space-y-3 rounded-lg border bg-card p-4 text-sm">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h3 className="font-semibold">Recibos Wintouch · Extrato e mensalidades</h3>
      <Button type="button" variant="outline" disabled={posting || progress.startsWith('A ')} onClick={() => setRevision(n => n + 1)}>Atualizar análise</Button>
    </div>
    <div role="status">{result} {progress}</div>
    {!report && !progress.startsWith('A ') && <RecoveryObservation />}
    {report && <>
      {!!report.refresh.length && <p role="alert">Falta obter o detalhe de {report.refresh.length} documentos. A aplicação do lote está suspensa.</p>}
      <div className="flex flex-wrap gap-2">
        {views.map((v, i) => <Button type="button" key={v} variant={view === i ? 'default' : 'outline'}
          aria-pressed={view === i} onClick={() => { setView(i); setSearch(''); }}>{v} · {i === 4 ? entries.length : i === 5 ? unpaidDocs.length : rows.filter(r => group(r) === i).length}</Button>)}
      </div>
      {exact.length > 0 && <div className="flex flex-wrap items-center justify-between gap-2">
        <span>{linked} recibos para pagamentos já conciliados · {exact.length - linked} novas conciliações · {total}</span>
        {from && to ? <Button type="button" disabled={posting || !!report.refresh.length} onClick={apply}>
          {posting ? 'A conciliar…' : 'Conciliar todas as exatas'}
        </Button> : <span>Selecione um período com datas para conciliar.</span>}
      </div>}
      <input className="w-full rounded border bg-background p-2" aria-label="Pesquisar recibos e transferências" placeholder="Ordenante, atleta, número ou motivo…" value={search} onChange={e => setSearch(e.target.value)}/>
      {view >= 4 && <>
        <p>As entradas e as mensalidades podem representar a mesma verba. A ausência de recibo local exige conferência na Wintouch.</p>
        {!filtered.length && <p>Sem registos nesta seleção.</p>}
        {filtered.map(r => <div key={r.id} className="border-t py-2">
          <strong>{periodDate(r.date)} · {euros(r.cents)} · {pendingLabels[r.kind]}</strong>
          <div>{r.title}</div>
          {!!r.suggestions?.length && <div>Sugestões do banco · {r.suggestions.map(s => s.name || 'Agregado por confirmar').join(' / ')}</div>}
        </div>)}
      </>}
      {view < 4 && !visible.length && <p>{!rows.length ? 'Sem documentos comerciais neste período.' : 'Sem resultados nesta seleção.'}</p>}
      {visible.map(r => <article key={r.id} className="grid gap-3 border-t py-3 md:grid-cols-3">
        <div><strong>{r.type} {r.number} · {r.cents == null ? 'Valor por obter' : euros(r.cents)}</strong>
          <div>{periodDate(r.date)} · {r.client || 'Cliente por identificar'}</div>
          {r.lines.map((l,i) => <div key={i} className="text-xs">{l}</div>)}
        </div>
        <div>{r.matches.filter(m => !r.plan || r.plan.bank === m.id).map(m => <div key={m.id} className="mb-1">
          <strong>Banco · {periodDate(m.date)} · {euros(m.cents)}</strong>
          <div className="break-words text-xs">{m.description}</div>
          <div className="text-xs">{m.evidence}{m.reconciled && ' · já conciliado'}</div>
        </div>)}</div>
        <div><strong>{r.reason || (r.plan?.link ? 'Associar recibo ao pagamento existente' : 'Conciliar e liquidar')}</strong>
          {r.fees.map((f,i) => <div key={i}>{f.name} · {f.month} · {f.status} · em aberto {euros(f.cents)}</div>)}
        </div>
      </article>)}
    </>}
  </section>;
}
