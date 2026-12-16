import { RecoveryObservation } from './RecoveryObservation';
import axios from 'axios';
import { useEffect, useState, useRef } from 'react';
import { Button } from '@/Components/ui/button';
import { periodDate, useFinancePeriod } from './FinancePeriod';

interface Row {
  historic?: {total: number; months: string[]; group?: {numbers:number[]; bank:number; rows:number[]} | null} | null;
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
  plan: { restore?: { month: string } | null; link?: { payment: string } | null; bank: string; amount: number } | null;
}
const pendingLabels = { bank: 'Entrada sem conciliação exata', check: 'Mensalidade paga · verificar emissão', queued: 'Mensalidade paga · emissão pendente', review: 'Pedido fiscal a rever' };
type Pending = { id: string; kind: keyof typeof pendingLabels; date: string; title: string; cents: number; suggestions?: { name: string | null }[] };
type Fiscal = { status: string; number: string | null; cents: number; kind: string };
type Report = { opening?: Record<string,string[]>; history?: {token:string|null;carry:{reason:string|null;paid:number;open:number;bankCount:number;bankAmount:number;plan:{months:string[];rate:number}|null;row:number;name:string;description:string;amount:number}[];unread:number[];missing:number;receipts:number} | null; fiscal?: Record<string,Fiscal[]>; pending?: Pending[]; rows: Row[]; refresh: string[]; run: string; fingerprint: string };
const euros = (cents: number) => (cents / 100).toLocaleString('pt-PT', { style: 'currency', currency: 'EUR' });
const views = ['A resolver', 'Coincidências exatas', 'Já registados', 'Outros documentos', 'Entradas por distribuir', 'Pagas sem recibo local', 'Histórico conferido'];
function group(row: Row) {
  if (row.reason === 'Histórico conferido no Excel') return 6;
  if (row.plan) return 1;
  if (row.reason === 'Registado no ClubOS') return 2;
  if (row.reason?.startsWith('Evento ·') || row.reason === 'Outro documento comercial') return 3;
  return 0;
}

type Sync = { ready: Promise<void> };
export function WintouchObservation({ bankMode, sync, statements, onBankRows, onApplied }: {
  bankMode?: boolean; statements?: unknown; sync?: Sync; onBankRows?: (rows: Record<string,string[]>) => void; onApplied?: () => void;
} = {}) {
  const completed = useRef<Sync | undefined>(undefined);
  const [expanded, setExpanded] = useState(!bankMode);
  const [retry, setRetry] = useState(0);
  const lastRetry = useRef(0);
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
      onBankRows?.({});
      if ((sync && completed.current !== sync) || retry !== lastRetry.current) {
        try {
          for (const resource of ['entities','document_types','document_series','settlement_documents','product_documents']) {
            let run: string | null = null;
            let offset = 0;
            while (!signal.aborted) {
              setProgress('A atualizar a Wintouch · mantenha o Banco aberto…');
              const page: {done:boolean;run:string;offset:number} = (await axios.post(route('configuracoes.wintouch.sync'),
                { resource, run, offset }, { signal })).data;
              if (page.done === true) break;
              if (page.done !== false || !page.run || !Number.isInteger(page.offset) || page.offset <= offset) throw Error();
              offset = page.offset;
              run = page.run;
            }
            if (signal.aborted) return;
          }
          completed.current = sync;
          lastRetry.current = retry;
        } catch {
          throw Error('Falha ao atualizar a Wintouch. Os movimentos bancários foram preservados. Volte a sincronizar.');
        }
      }
      if (sync) {
        setProgress('A aguardar as sugestões bancárias…');
        await sync.ready;
        if (signal.aborted) return;
      }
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
        const labels: Record<string,string[]> = {...data.opening};
        for (const row of data.rows) {
          for (const match of row.matches) {
            if (!row.plan || row.plan.bank !== match.id || data.opening?.[match.id]) continue;
            const state = row.plan?.restore ? 'Criar e liquidar ' + row.plan.restore.month : row.plan ? (row.plan.link ? 'Associar ao pagamento' : 'Pronto a conciliar') : 'Possível correspondência · ' + row.reason;
            (labels[match.id] ??= []).push(row.type + ' ' + row.number + ' · ' + (row.cents == null ? 'valor desconhecido' : euros(row.cents)) + ' · ' + state);
          }
        }
        for (const [id, requests] of Object.entries(data.fiscal ?? {})) {
          const possible = !!labels[id]?.length || data.rows.some(row => row.matches.some(match => match.id === id)) || data.refresh.length > 0;
          for (const item of requests) {
            const status = item.status === 'issued' ? 'Emitido · ' + (item.number ?? 'sem número')
              : item.status === 'error_data' ? 'Corrigir dados fiscais'
              : item.status === 'in_progress' ? 'Em tratamento'
              : possible ? 'Pedido pendente · conferir recibos antes de emitir' : 'Pedido pendente de emissão';
            (labels[id] ??= []).push(item.kind + ' · ' + euros(item.cents) + ' · ' + status);
          }
        }
        onBankRows?.(labels);
        setReport(data);
        setProgress('');
        setView(0);
      }
    }
    void run().catch(error => {
      if (!signal.aborted) setProgress(error.message || 'Falha ao consultar o índice.');
    });
    return () => controller.abort();
  }, [from, to, revision, sync, retry, onBankRows, statements]);

  const rows = (report?.rows ?? []).filter(r => !r.reason?.startsWith('Época 2025/26 ·'));
  async function settleOpening() {
    setPosting(true);
    try {
      const {data} = await axios.post(route('financeiro.bank.season-history.apply'),{action:'settle-opening-2526'});
      setResult(data.lines.join(' | '));
      setRevision(n => n + 1);
      onApplied?.();
    } catch { setResult('Falha ao atualizar os saldos de abertura.'); }
    finally { setPosting(false); }
  }
  const pending = report?.pending ?? [];
  const entries = pending.filter(r => r.kind === 'bank' && !(r.date === '2026-09-01' && r.cents === 1160347 && r.title.includes('Lançamento de acerto')));
  const unpaidDocs = pending.filter(r => r.kind !== 'bank');
  const filtered = (view === 4 ? entries : unpaidDocs).filter(r => r.title?.toLowerCase().includes(search.trim().toLowerCase()));
  const exact = rows.filter(r => r.plan);
  const restored = exact.filter(r => r.plan?.restore).length;
  const linked = exact.filter(r => r.plan?.link).length;
  const total = euros(exact.reduce((sum, r) => sum + (r.plan?.amount ?? 0), 0));
  const visible = rows.filter(row => group(row) === view &&
    [row.client, row.number, row.type, row.reason, ...row.lines, ...row.matches.map(m => m.description), ...row.fees.map(f => f.name)]
      .join(' ').toLowerCase().includes(search.trim().toLowerCase()));

  const carryRows = report?.history?.carry ?? [];
  const newFees = carryRows.flatMap(c => c.plan?.months.map(month=>({month,amount:c.plan!.rate})) ?? []);
  const carryTotal = euros(newFees.reduce((sum,c)=>sum+c.amount,0));
  async function applyCarry() {
    if (!report?.history?.token || posting || !window.confirm('Criar ' + newFees.length + ' mensalidades em dívida (' + carryTotal + ')? Os restantes saldos ficam por verificar. Não serão criados pagamentos ou recibos.')) return;
    setPosting(true);
    try {
      const {data} = await axios.post(route('financeiro.bank.season-history.apply'), {run:report.run,token:report.history.token});
      setResult(data.created + ' mensalidades transitadas criadas em dívida.');
      onApplied?.();
    } catch {
      setResult('Não foi possível aplicar a transição. Verifique a análise atualizada.');
    } finally {setPosting(false); setRevision(n=>n+1);}
  }

  async function importSeason(file: File) {
    if (!report || posting) return;
    setPosting(true);
    setResult('A verificar o histórico…');
    try {
      if (file.size > 8000000) throw Error('O ficheiro excede 8 MB.');
      const [X, {seasonHistory}] = await Promise.all([import('xlsx'),import('./seasonHistory')]);
      const data = seasonHistory(X,X.read(await file.arrayBuffer(),{type:'array',sheets:['2526','2627','Conciliação']}));
      if (!window.confirm('Guardar o histórico de 2025/26 para esta empresa? ' + data.lines.length + ' parcelas, ' + data.payments.length + ' referências bancárias e ' + data.carry.length + ' saldos transitados. Sem alterar pagamentos ou emitir recibos.')) {
        setResult('Importação cancelada.'); return;
      }
      await axios.post(route('financeiro.bank.season-history'),{...data,run:report.run});
      setResult('Histórico guardado. Saldos transitados por aplicar.');
      setRevision(n => n + 1);
    } catch (error) {
      setResult(axios.isAxiosError(error) ? error.response?.data?.message || 'Não foi possível guardar o histórico.' : String(error));
    } finally {setPosting(false);}
  }

  async function apply() {
    if (!report || posting || !window.confirm('Associar ' + exact.length + ' recibos (' + total + ')? Pagamentos já conciliados sem nova liquidação — ' + linked + '. Novas conciliações — ' + (exact.length - linked) + '. Mensalidades antigas a criar e liquidar — ' + restored + '.')) return;
    setPosting(true);
    try {
      const response = await axios.post(route('financeiro.bank-reconciliation-suggestions.confirm-receipts'),
        { from, to, run: report.run, fingerprint: report.fingerprint });
      onApplied?.();
      setResult(response.data.confirmed + ' recibos associados · ' + response.data.linked + ' a pagamentos anteriores · ' + response.data.settled + ' mensalidades liquidadas agora · ' + (response.data.restored ?? 0) + ' recuperadas da época anterior.');
    } catch {
      setResult('Não foi possível confirmar o lote. Consulte a análise atualizada antes de repetir.');
    } finally {
      setPosting(false);
      setRevision(n => n + 1);
    }
  }

  return <section className="mb-4 space-y-3 rounded-lg border bg-card p-4 text-sm">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h3 className="font-semibold">Conciliação bancária e recibos Wintouch</h3>
      {bankMode && <Button type="button" variant="outline" disabled={posting || progress.startsWith('A ')} onClick={() => setRetry(n => n + 1)}>Sincronizar Wintouch</Button>}
      <Button type="button" variant="outline" disabled={posting || progress.startsWith('A ')} onClick={() => setRevision(n => n + 1)}>Atualizar análise</Button>
    </div>
    <div role="status">{result} {progress}</div>
    {!bankMode && !report && !progress.startsWith('A ') && <RecoveryObservation />}
    {report && <>
      {bankMode && Object.keys(report.opening ?? {}).length > 0 && <details>
        <summary className="cursor-pointer">Transição de 2025/26</summary>
        <p>Aplica as parcelas da época anterior no extrato de setembro e os saldos de abertura verificados. Não emite documentos fiscais.</p>
        <Button type="button" disabled={posting} onClick={settleOpening}>Aplicar saldos e conciliar setembro</Button>
      </details>}
      {bankMode && !report.history && !Object.keys(report.opening ?? {}).length && <details><summary className="cursor-pointer">Acerto inicial · importar Excel de 2025/26</summary>
        <p>Escolha o ficheiro com as folhas 2526, 2627 e Conciliação. Guarda uma única versão por empresa, sem importar novos movimentos no banco.</p>
        <input type="file" accept=".xlsx" disabled={posting} onChange={event=>{const file=event.target.files?.[0];event.target.value='';if(file) void importSeason(file);}}/>
      </details>}
      {report.history && <details><summary className="cursor-pointer">Excel · {report.history.receipts} recibos no histórico · {rows.filter(r=>group(r)===6).length} conferidos neste período · {report.history.carry.length} saldos de abertura</summary>
        <p>Na abertura · dívida {euros(-carryRows.reduce((n,c)=>n+Math.min(0,c.amount),0))} · adiantamentos {euros(carryRows.reduce((n,c)=>n+Math.max(0,c.amount),0))}</p>
        {carryRows.map(c=><div key={c.row} className="border-t py-2">
          <strong>{c.name} · {euros(c.amount)}</strong> · {c.description}
          <div>{c.reason ?? ('Criar em dívida · '+c.plan?.months.join(', ')+' · '+euros(c.plan?.rate ?? 0)+' por mês')}</div>
          {!!(c.paid || c.open) && <div>Já registado · pago {euros(c.paid)} · em aberto {euros(c.open)}</div>}
          {!!c.bankCount && <div>{c.bankCount} entradas possíveis desde setembro · {euros(c.bankAmount)} no total, sem atribuição automática</div>}
        </div>)}
        {report.history.token && <Button type="button" disabled={posting || !!report.refresh.length} onClick={applyCarry}>Mensalidades a criar · {newFees.length} · {carryTotal}</Button>}
        <p>{report.history.missing} parcelas sem número. Linhas de Conciliação sem distribuição segura no ficheiro completo — {report.history.unread.join(', ') || 'nenhuma'}.</p>
      </details>}
      {!!report.refresh.length && <p role="alert">Falta obter o detalhe de {report.refresh.length} documentos. A aplicação do lote está suspensa.</p>}
      {bankMode && <div className="flex flex-wrap items-center justify-between gap-2">
        <span>{rows.length} documentos · {rows.filter(r=>group(r)===2).length} já registados · {exact.length} prontos · {rows.filter(r=>group(r)===0).length} para rever · {entries.length} entradas por distribuir</span>
        <Button type="button" variant="outline" onClick={()=>setExpanded(v=>!v)}>{expanded ? 'Fechar detalhes' : 'Ver detalhes e exceções'}</Button>
      </div>}
      {expanded && <div className="flex flex-wrap gap-2">
        {views.map((v, i) => <Button type="button" key={v} variant={view === i ? 'default' : 'outline'}
          aria-pressed={view === i} onClick={() => { setView(i); setSearch(''); }}>{v} · {i === 4 ? entries.length : i === 5 ? unpaidDocs.length : rows.filter(r => group(r) === i).length}</Button>)}
      </div>}
      {exact.length > 0 && <div className="flex flex-wrap items-center justify-between gap-2">
        <span>{restored} mensalidades antigas a criar · {linked} recibos para pagamentos já conciliados · {exact.length - linked} novas conciliações · {total}</span>
        {from && to ? <Button type="button" disabled={posting || !!report.refresh.length} onClick={apply}>
          {posting ? 'A conciliar…' : 'Conciliar todas as exatas'}
        </Button> : <span>Selecione um período com datas para conciliar.</span>}
      </div>}
      {expanded && <div className="max-h-96 overflow-auto">
      <input className="w-full rounded border bg-background p-2" aria-label="Pesquisar recibos e transferências" placeholder="Ordenante, atleta, número ou motivo…" value={search} onChange={e => setSearch(e.target.value)}/>
      {(view === 4 || view === 5) && <>
        <p>As entradas e as mensalidades podem representar a mesma verba. A ausência de recibo local exige conferência na Wintouch.</p>
        {!filtered.length && <p>Sem registos nesta seleção.</p>}
        {filtered.map(r => <div key={r.id} className="border-t py-2">
          <strong>{periodDate(r.date)} · {euros(r.cents)} · {pendingLabels[r.kind]}</strong>
          <div>{r.title}</div>
          {!!r.suggestions?.length && <div>Sugestões do banco · {r.suggestions.map(s => s.name || 'Agregado por confirmar').join(' / ')}</div>}
        </div>)}
      </>}
      {(view < 4 || view === 6) && !visible.length && <p>{!rows.length ? 'Sem documentos comerciais neste período.' : 'Sem resultados nesta seleção.'}</p>}
      {visible.map(r => <article key={r.id} className="grid gap-3 border-t py-3 md:grid-cols-3">
        <div><strong>{r.type} {r.number} · {r.cents == null ? 'Valor por obter' : euros(r.cents)}</strong>
          <div>{periodDate(r.date)} · {r.client || 'Cliente por identificar'}</div>
          {r.historic && <div>Excel · {euros(r.historic.total)} · {r.historic.months.join(', ')}
            {r.historic.group && <div>Recibos {r.historic.group.numbers.join(' + ')} · {euros(r.historic.group.bank)} no total · linhas {r.historic.group.rows.join(', ')}</div>}
          </div>}
          {r.lines.map((l,i) => <div key={i} className="text-xs">{l}</div>)}
        </div>
        <div>{r.matches.filter(m => !r.plan || r.plan.bank === m.id).map(m => <div key={m.id} className="mb-1">
          <strong>Banco · {periodDate(m.date)} · {euros(m.cents)}</strong>
          {r.cents != null && m.cents !== r.cents && <div>Diferença de {euros(Math.abs(m.cents - r.cents))}</div>}
          <div className="break-words text-xs">{m.description}</div>
          <div className="text-xs">{m.evidence}{m.reconciled && ' · já conciliado'}</div>
        </div>)}</div>
        <div><strong>{r.reason || (r.plan?.restore ? 'Criar e liquidar ' + r.plan.restore.month : r.plan?.link ? 'Associar recibo ao pagamento existente' : 'Conciliar e liquidar')}</strong>
          {r.fees.map((f,i) => <div key={i}>{f.name} · {f.month} · {f.status} · em aberto {euros(f.cents)}</div>)}
        </div>
      </article>)}
      </div>}
    </>}
  </section>;
}
