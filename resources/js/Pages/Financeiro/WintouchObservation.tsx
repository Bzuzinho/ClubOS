import { useState } from 'react';
import { Button } from '@/Components/ui/button';
import { periodDate, useFinancePeriod } from './FinancePeriod';

const labels = {
  conflict: 'Evento e mensalidade', ambiguous: 'Várias possibilidades',
  candidate: 'Possível mensalidade', event: 'Vínculo a evento',
  undated: 'Data por confirmar', review: 'Sem correspondência direta',
};
type Status = keyof typeof labels;
interface Observation {
  id: string;
  resource: string;
  date: string | null;
  type: string | null;
  series: string | null;
  number: string;
  client: string | null;
  category: string | null;
  lines?: string[];
  paymentCents?: number | null;
  holders?: string[];
  references?: Record<string, string>;
  candidates: { name: string | null; month: string | null }[];
  status: Status;
}
type Report = { documents: Observation[]; dates: Record<string, string> };

export function WintouchObservation() {
  const period = useFinancePeriod();
  const [report, setReport] = useState<Report>();
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);
  const [status, setStatus] = useState('');
  const [search, setSearch] = useState('');
  const [prior, setPrior] = useState(false);
  const [limit, setLimit] = useState(30);

  async function analyse() {
    setBusy(true);
    setMessage('');
    setReport(undefined);
    setLimit(30);
    setStatus('');
    setSearch('');
    try {
      const params = new URLSearchParams({ observe: '1', from: period.from, to: period.to });
      const response = await fetch(route('financeiro.receipt-imports.index') + '?' + params, {
        headers: { Accept: 'application/json' }, cache: 'no-store',
      });
      if (response.status === 409) {
        setMessage('Confirme a ligação e sincronize os dados em Configurações → Clube → Wintouch Cloud.');
        return;
      }
      if (!response.ok) throw Error();
      const data: Report = await response.json();
      setReport(data);
    } catch {
      setMessage('Não foi possível consultar os documentos. Verifique a sessão e tente novamente.');
    } finally {
      setBusy(false);
    }
  }

  const rows = report?.documents ?? [];
  const visible = rows.filter(row => (!prior || Object.keys(row.references ?? {}).length > 0) && (!status || row.status === status) &&
    [row.client, row.type, row.series, row.number, row.category, ...(row.lines ?? []), ...(row.holders ?? []), ...row.candidates.map(c => c.name)]
      .join(' ').toLocaleLowerCase('pt-PT').includes(search.trim().toLocaleLowerCase('pt-PT')));
  return <section className="mb-4 space-y-3 rounded-lg border bg-card p-4 text-sm">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h3 className="font-semibold">Wintouch · Conferência de documentos</h3>
      <Button type="button" disabled={busy} onClick={analyse}>{busy ? 'A analisar…' : 'Analisar período'}</Button>
    </div>
    <p>Consulta o índice sincronizado. As sugestões usam o número e a data de emissão do recibo. Não confirmam pagamentos nem alteram saldos.</p>
    <div role="status">{message}</div>
    {report && <>
      <p>Documentos comerciais · {periodDate(report.dates.product_documents)} · Liquidações · {periodDate(report.dates.settlement_documents)}</p>
      <p>{rows.filter(r => r.date).length} registos com data no período · {rows.filter(r => !r.date).length} sem data válida, apresentados à parte no filtro.</p>
      <div className="flex flex-wrap items-center gap-2">
        <select className="rounded border bg-background p-2" aria-label="Resultado da conferência" value={status} onChange={e => { setStatus(e.target.value); setLimit(30); }}>
          <option value="">Todos os resultados</option>
          {Object.entries(labels).map(([key, label]) => <option key={key} value={key}>{label} ({rows.filter(r => r.status === key).length})</option>)}
        </select>
        <input aria-label="Pesquisar documentos Wintouch" className="rounded border bg-background p-2" placeholder="Nome, número, série…" value={search} onChange={e => { setSearch(e.target.value); setLimit(30); }}/>
        <label><input type="checkbox" checked={prior} onChange={e => setPrior(e.target.checked)}/> Meses de épocas anteriores</label>
        <span>{visible.length} resultados</span>
      </div>
      <div className="max-h-80 overflow-auto">
        <table className="w-full text-left text-xs">
          <thead><tr><th>Data e origem</th><th>Documento</th><th>Cliente</th><th>Conferência</th></tr></thead>
          <tbody>{visible.slice(0, limit).map(row => <tr key={row.resource + row.id} className="border-t">
            <td className="py-2">{periodDate(row.date)} · {row.resource === 'product_documents' ? 'Comercial' : 'Liquidação'}</td>
            <td>{[row.type, row.series, row.number].filter(Boolean).join(' · ') || '—'}
              {row.lines?.map((line, i) => <div key={i}>{line}</div>)}
              {row.paymentCents != null && <div>Pagamentos Wintouch · {(row.paymentCents / 100).toFixed(2)}</div>}
              {row.resource === 'product_documents' && !row.lines?.length && <div>Sem linhas disponíveis</div>}
            </td>
            <td>{row.client || 'Por identificar'}
              {!!row.holders?.length && <div>NIF coincidente · {row.holders.join(' / ')}</div>}</td>
            <td>{labels[row.status]} {row.category && ' · ' + row.category}
              {row.status === 'ambiguous' && row.candidates.length < 2 && <div>Número e data repetidos no índice</div>}
              {Object.entries(row.references ?? {}).map(([m, state]) => <div key={m} className="font-semibold">{m} · {state === 'existing' ? 'Já registado para o titular' : state === 'family' ? 'Mês registado no agregado · confirmar atleta' : state === 'missing' ? 'Mês por verificar · sem registo no agregado' : 'Identificar titular'}</div>)}
              {row.candidates.map((c, i) => <div key={i}>{c.name || 'Titular por confirmar'} · {c.month || 'Mês por confirmar'}</div>)}
            </td>
          </tr>)}</tbody>
        </table>
        {visible.length > limit && <Button type="button" variant="outline" onClick={() => setLimit(n => n + 30)}>Ver mais</Button>}
      </div>
    </>}
  </section>;
}
