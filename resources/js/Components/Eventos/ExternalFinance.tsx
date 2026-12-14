import axios from 'axios';
import { useEffect, useState } from 'react';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';

type Member = {id:string; name:string; reference?:string; races:number|null; starts:number|null};
type Receipt = {id:string; amount:number; date:string; description:string; reference?:string};
type Row = {
  id:string; name:string; reference?:string; club:boolean; members:Member[]; relays:number|null;
  expected:number; paid:number; incomplete:boolean; documents:number;
  receipts:{link:string; receipt:Receipt|null}[];
};
type Report = {rows:Row[]; candidates:Receipt[]; rates:Record<'base'|'races'|'starts'|'relays',number>};
const euro=(amount:number)=>(amount/100).toLocaleString('pt-PT',{style:'currency',currency:'EUR'});
const describe=(r:Receipt)=>[r.date,r.description,r.reference,euro(r.amount)].filter(Boolean).join(' · ');
const label=(t:{name:string;reference?:string})=>[t.name,t.reference].filter(Boolean).join(' · ');

export function ExternalFinance({id,revision}:{id:string;revision:number}){
  const [report,setReport]=useState<Report>();
  const [search,query]=useState('');
  const [error,warn]=useState('');
  const [busy,lock]=useState(false);
  const [version,refresh]=useState(0);
  const [term,filter]=useState('');
  const url='/eventos/'+id+'/financeiro-externo';
  useEffect(()=>{
    const controller=new AbortController();
    lock(true);
    warn('');
    axios.get<Report>(url,{params:{search:term},signal:controller.signal})
      .then(r=>{if(!controller.signal.aborted) setReport(r.data);})
      .catch(()=>{if(!controller.signal.aborted){setReport(undefined);warn('Não foi possível consultar os valores.');}})
      .finally(()=>{if(!controller.signal.aborted) lock(false);});
    return ()=>controller.abort();
  },[url,revision,term,version]);

  async function save(data:object){
    lock(true);
    warn('');
    try{
      await axios.post(url,data);
      refresh(v=>v+1);
    } catch {
      warn('Não foi possível guardar. Confirme se a inscrição e a receita ainda estão disponíveis.');
      lock(false);
    }
  }

  const rows=report?.rows??[];
  const provisional=rows.some(t=>t.incomplete);
  const sums=rows.reduce((s,t)=>({
    expected:s.expected+t.expected, paid:s.paid+t.paid,
    open:s.open+Math.max(0,t.expected-t.paid), excess:s.excess+Math.max(0,t.paid-t.expected)
  }),{expected:0,paid:0,open:0,excess:0});
  function quantities(entry:string,fields:[string,string,number|null][]){
    return <form className="flex items-end gap-2" onSubmit={e=>{
      e.preventDefault();
      void save({action:'counts',entry,...Object.fromEntries(new FormData(e.currentTarget))});
    }}>
      {fields.map(([name,title,value])=><label key={name+'-'+value} className="min-w-0 flex-1">{title}
        <Input type="number" min={0} max={9999} required name={name} defaultValue={value??''} placeholder="Por indicar"/>
      </label>)}
      <Button size="sm" type="submit" disabled={busy}>Guardar</Button>
    </form>;
  }

  return <details className="border-t py-2">
    <summary className="cursor-pointer font-semibold">Conferência das inscrições</summary>
    <div className="space-y-3 pt-2">
      <Button type="button" size="sm" variant="outline" disabled={busy} onClick={()=>refresh(v=>v+1)}>Atualizar valores</Button>
      {error&&<p role="alert">{error}</p>}
      {report&&<>
        <p>Por atleta {euro(report.rates.base)} · Prova {euro(report.rates.races)} · Salto {euro(report.rates.starts)} · Estafeta {euro(report.rates.relays)}</p>
        {provisional&&<p className="font-medium">Totais provisórios. Complete as quantidades e os plantéis em falta.</p>}
        <div className="grid grid-cols-2 gap-2">
          {([['Previsto',sums.expected],['Recebido associado',sums.paid],['Por cobrir',sums.open],['Excedente',sums.excess]] as const).map(([key,value])=>
            <div key={key} className="rounded-md border p-2">{key}<strong className="block">{euro(value)}</strong></div>)}
        </div>
        <p>O cálculo usa as tarifas atuais. Associe apenas receitas integralmente destinadas ao participante. Não altera o Financeiro.</p>
        <form className="flex gap-2" onSubmit={e=>{e.preventDefault();filter(search.trim());refresh(v=>v+1);}}>
          <Input aria-label="Pesquisar receitas" placeholder="Referência ou descrição" minLength={2} maxLength={80} value={search} onChange={e=>query(e.target.value)}/>
          <Button type="submit" disabled={busy}>Procurar</Button>
        </form>
        {term&&<p>{report.candidates.length} receitas disponíveis para «{term}» (máximo 30). Selecione na ficha abaixo.</p>}
        {!rows.length&&<p>Sem inscrições ativas.</p>}
        {rows.map(t=><details key={t.id} className="border-t pt-2">
          <summary className="cursor-pointer">
            <strong>{label(t)}</strong> · {t.club?'Clube':'Individual'} · {t.incomplete?'Por completar':t.expected===t.paid?(t.expected?'Coberto':'Sem taxa'):t.expected>t.paid?'Faltam '+euro(t.expected-t.paid):'Excesso de '+euro(t.paid-t.expected)}
            <span className="block">Previsto {euro(t.expected)} · Recebido {euro(t.paid)} · {t.documents} doc. Wintouch</span>
          </summary>
          <div className="space-y-3 pt-2">
            {t.club&&quantities(t.id,[['relays','Estafetas do clube',t.relays]])}
            {!t.members.length&&<p>Inscreva os atletas deste clube para calcular as taxas.</p>}
            {t.members.map(m=><div key={m.id}>
              {t.club&&<strong>{label(m)}</strong>}
              {quantities(m.id,[['races','Provas',m.races],['starts','Saltos',m.starts]])}
            </div>)}
            {t.receipts.map(({link,receipt})=><div key={link}>
              <p>{receipt?describe(receipt):'Receita indisponível ou anulada. Não entra no total.'}</p>
              <Button type="button" size="sm" disabled={busy} variant="outline" onClick={()=>{
                if(window.confirm('Retirar apenas a associação desta receita?')) void save({action:'unlink',entry:t.id,link});
              }}>Desassociar receita</Button>
            </div>)}
            {report.candidates.map(r=><div key={r.id}>
              <p>{describe(r)}</p>
              <Button type="button" size="sm" disabled={busy} onClick={()=>{
                if(window.confirm('Associar '+euro(r.amount)+' a '+label(t)+'?')) void save({action:'link',entry:t.id,payment:r.id});
              }}>Associar receita</Button>
            </div>)}
          </div>
        </details>)}
      </>}
    </div>
  </details>;
}
