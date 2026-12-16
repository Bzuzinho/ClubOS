import { createContext, useContext, useState } from 'react';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';

const modes = {
  recovery: 'Desde setembro de 2026', season: 'Época desportiva', year: 'Ano civil',
  quarter: 'Trimestre', month: 'Mês', custom: 'Intervalo personalizado', all: 'Todo o histórico',
};
export type PeriodMode = keyof typeof modes;
export type Period = {mode:PeriodMode; from:string; to:string};
const pad=(n:number)=>String(n).padStart(2,'0');
export function lisbonToday(date=new Date()) {
  const values = new Intl.DateTimeFormat('en-GB',{timeZone:'Europe/Lisbon',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(date);
  return ['year','month','day'].map(k=>values.find(v=>v.type===k)?.value).join('-');
}

export function financePeriod(mode:PeriodMode, day=lisbonToday(), customTo=''):Period {
  const [year,month]=day.split('-').map(Number);
  switch(mode){
    case 'all': return {mode,from:'',to:''};
    case 'recovery': return {mode,from:'2026-09-01',to:day};
    case 'custom': return {mode,from:day,to:customTo};
    case 'season': return {mode,from:year+'-09-01',to:(year+1)+'-07-31'};
    case 'year': return {mode,from:year+'-01-01',to:year+'-12-31'};
    default: {
      const first=mode==='quarter'?Math.floor((month-1)/3)*3+1:month;
      const last=mode==='quarter'?first+2:first;
      return {mode,from:year+'-'+pad(first)+'-01',to:year+'-'+pad(last)+'-'+new Date(Date.UTC(year,last,0)).getUTCDate()};
    }
  }
}

export function matchesPeriod(period:Period, date?:string|null) {
  if(period.mode==='all') return true;
  if(!date) return false;
  const length=date.length===7?7:10;
  return date.slice(0,length)>=period.from.slice(0,length) && date.slice(0,length)<=period.to.slice(0,length);
}

export const FinancePeriodContext=createContext<Period>(financePeriod('all'));
export const useFinancePeriod=()=>useContext(FinancePeriodContext);
export const periodDate=(d?:string|null)=>d?.slice(0,10).split('-').reverse().join('/')||'—';

export function PeriodPicker({period,apply,tab}:{period:Period;apply:(value:Period)=>void;tab:string}){
  const today=lisbonToday();
  const [mode,setMode]=useState(period.mode);
  const [year,setYear]=useState((period.from||today).slice(0,4));
  const [month,setMonth]=useState((period.from||today).slice(5,7));
  const [from,setFrom]=useState(period.from||today);
  const [to,setTo]=useState(period.to||today);
  const hint:Record<string,string>={
    dashboard:'Receitas e despesas por pagamento. Dívidas e alertas atuais incluem períodos anteriores.',
    mensalidades:'Mês de referência da mensalidade ou data da fatura. Consulte também por pagamento ou recibo.',
    movimentos:'Data de emissão do movimento ou data do lançamento.',
    banco:'Data do movimento bancário.',
    'importacao-recibos':'Data de emissão. Recibos sem data ficam identificados para revisão.',
    relatorios:'Fluxos por pagamento. Mensalidades faturadas por mês de referência.',
    'emissao-fiscal':'Data de pagamento ou, na sua ausência, data de criação do pedido.',
  };
  const draft=financePeriod(mode,mode==='custom'?from:mode==='recovery'?today:year+'-'+month+'-01',to);
  const style='h-8 max-w-full rounded-md border bg-background px-2 text-xs';
  return <div className="shrink-0 rounded-lg border bg-card px-3 py-2 text-xs">
    <form className="flex flex-wrap items-center gap-2" onSubmit={e=>{e.preventDefault(); if(draft.from<=draft.to) apply(draft);}}>
      <select aria-label="Período financeiro" className={style} value={mode} onChange={e=>{
        const next=e.target.value as PeriodMode;
        setMode(next);
        if(next==='season' && mode!=='season') setYear(String(Number(today.slice(0,4))-(today.slice(5,7)<'09'?1:0)));
        else if(mode==='season'||mode==='recovery') setYear(today.slice(0,4));
      }}>
        {Object.entries(modes).map(([v,name])=><option key={v} value={v}>{name}</option>)}
      </select>
      {['season','year','quarter','month'].includes(mode)&&<Input className="h-8 w-24" aria-label="Ano inicial" type="number" min="1900" max="9998" required value={year} onChange={e=>setYear(e.target.value)}/>}
      {mode==='season'&&<span>até julho de {Number(year)+1}</span>}
      {mode==='month'&&<select className={style} aria-label="Mês" value={month} onChange={e=>setMonth(e.target.value)}>
        {Array.from({length:12},(_,i)=><option key={i} value={pad(i+1)}>{new Date(2026,i,1).toLocaleString('pt-PT',{month:'long'})}</option>)}
      </select>}
      {mode==='quarter'&&<select className={style} aria-label="Trimestre" value={Math.ceil(Number(month)/3)} onChange={e=>setMonth(pad(Number(e.target.value)*3-2))}>
        {[1,2,3,4].map(q=><option key={q} value={q}>{q}.º trimestre</option>)}
      </select>}
      {mode==='custom'&&<>
        <Input aria-label="Início do período" type="date" className="h-8 w-36" value={from} max={to} required onChange={e=>setFrom(e.target.value)}/>
        <Input aria-label="Fim do período" type="date" className="h-8 w-36" value={to} min={from} required onChange={e=>setTo(e.target.value)}/>
      </>}
      <Button size="sm" type="submit">Aplicar</Button>
      <strong aria-live="polite">{period.mode==='all'?'Todo o histórico':periodDate(period.from)+' — '+periodDate(period.to)}</strong>
    </form>
    <p className="mt-1 text-muted-foreground">{hint[tab]}</p>
  </div>;
}
