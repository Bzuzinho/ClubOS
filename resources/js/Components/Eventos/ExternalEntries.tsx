import { ExternalFinance } from './ExternalFinance';
import axios from 'axios';
import { useEffect, useState } from 'react';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';

type Party = { id:string; name:string; reference?:string; kind:'club'|'athlete' };
type Entry = Party & { party_id:string; club_id:string|null; cancelled_at:string|null };
type List = { parties:Party[]; entries:Entry[]; admin:boolean };
type Doc = {id:string; resource:string; label:string; link?:{id:string; category:string; entry_id?:string; sponsor_id?:string}};
type Results = {documents:Doc[]; sponsors:{id:string;nome:string}[]};
const field='w-full rounded-md border bg-background p-2 text-sm';
const display=(p:Party)=>p.name+(p.reference?' · '+p.reference:'');
const message=(e:unknown)=>axios.isAxiosError(e) && e.response && e.response.status < 500 && e.response.data?.message || 'Não foi possível concluir o pedido. Atualize e tente novamente.';

export function ExternalEntries({id,areas}:{id:string;areas:string[]}) {
  const [revision,refresh]=useState(0);
  const clubs=areas.includes('clubes');
  const registrations=areas.includes('inscricoes');
  const sponsors=areas.includes('patrocinios');
  const [data,setData]=useState<List>();
  const [kind,setKind]=useState(clubs?'club':'athlete');
  const [party,choose]=useState('');
  const [club,represent]=useState('');
  const [busy,lock]=useState(false);
  const [error,warn]=useState('');
  const url='/eventos/'+id+'/externos';
  useEffect(()=>{
    const controller=new AbortController();
    axios.get<List>(url,{signal:controller.signal}).then(r=>setData(r.data))
      .catch(e=>{if(!controller.signal.aborted) warn(message(e));});
    return ()=>controller.abort();
  },[url]);

  async function save(payload:object) {
    lock(true); warn('');
    try {
      const updated=(await axios.post<List>(url,payload)).data;
      setData(updated);
      refresh(v=>v+1);
      choose('');
      if(!updated.entries.some(t=>t.party_id===club&&!t.cancelled_at)) represent('');
      return true;
    } catch(e){warn(message(e));return false;}
    finally {lock(false);}
  }
  if(!data) return <p role="status">{error||'A carregar inscrições…'}</p>;
  const active=data.entries.filter(t=>!t.cancelled_at);
  const teams=active.filter(t=>t.kind==='club');
  const athletes=active.filter(t=>t.kind==='athlete');
  const options=<><option value="">A título individual</option>
    {clubs && teams.map(t=><option key={t.id} value={t.party_id}>{display(t)}</option>)}</>;
  return <section className="space-y-3 border-t pt-3 text-sm">
    {(clubs||registrations||!!data.entries.length) && <>
      <h3 className="font-semibold">Participantes externos</h3>
      <p>{teams.length} clubes · {athletes.length} atletas · {athletes.filter(t=>!t.club_id).length} a título individual</p>
      {(clubs||registrations) && <form className="space-y-2" onSubmit={async e=>{
        e.preventDefault();
        const form=e.currentTarget;
        if(!busy && await save({...Object.fromEntries(new FormData(form)),kind,action:'register',party_id:party||null,club_id:kind==='athlete'?club||null:null})) {
          form.querySelectorAll("input").forEach(input=>{input.value="";});
        }
      }}>
        <select className={field} aria-label="Tipo de participante" value={kind} onChange={e=>{setKind(e.target.value);choose('');represent('');}}>
          {clubs&&<option value="club">Inscrever clube</option>}
          {registrations&&<option value="athlete">Inscrever atleta externo</option>}
        </select>
        <select className={field} aria-label="Ficha externa" value={party} onChange={e=>choose(e.target.value)}>
          <option value="">Criar nova ficha</option>
          {data.parties.filter(p=>p.kind===kind&&!data.entries.some(t=>t.party_id===p.id)).map(p=><option key={p.id} value={p.id}>{display(p)}</option>)}
        </select>
        {!party&&<div key={kind} className="space-y-2">
          <Input name="name" required maxLength={150} aria-label="Nome" placeholder={kind==='club'?'Nome do clube':'Nome do atleta'}/>
          <Input name="reference" maxLength={50} aria-label="Referência" placeholder={kind==='club'?'Código do clube (opcional)':'N.º federativo ou referência (opcional)'}/>
        </div>}
        {kind==='athlete'&&<label className="block">Representação nesta edição
          <select className={field} value={club} onChange={e=>represent(e.target.value)}>{options}</select>
        </label>}
        <Button type="submit" disabled={busy}>Inscrever {kind==='club'?'clube':'atleta'}</Button>
      </form>}
      {error&&<p role="alert" className="text-destructive">{error}</p>}
      {data.entries.map(t=>{
        const team=data.entries.find(p=>p.party_id===t.club_id);
        const editable=t.kind==='club'?clubs:registrations;
        return <div key={t.id} className="space-y-1 border-t pt-2">
          <strong>{display(t)}</strong> · {t.kind==='club'?'Clube · '+athletes.filter(a=>a.club_id===t.party_id).length+' atletas':team?.name||'Individual'}
          {t.cancelled_at&&' · Inscrição cancelada'}
          {editable && <div className="flex items-center gap-2">
            {t.kind==='athlete' && !t.cancelled_at && clubs && <select className={field} disabled={busy} aria-label={'Representação de '+t.name} value={t.club_id||''}
              onChange={e=>void save({action:'transfer',kind:t.kind,party_id:t.party_id,club_id:e.target.value||null})}>{options}</select>}
            <Button type="button" disabled={busy} variant="outline" size="sm" onClick={()=>{
              const parent=teams.find(p=>p.party_id===t.club_id);
              const restored=clubs&&parent?parent.party_id:null;
              if(window.confirm(t.cancelled_at?'Reativar '+t.name+(t.kind==='athlete'?(restored?' por '+parent?.name:' a título individual'):'')+'?':'Cancelar inscrição de '+t.name+'?'))
                void save({kind:t.kind,party_id:t.party_id,action:t.cancelled_at?'restore':'cancel',club_id:restored});
            }}>{t.cancelled_at?'Reativar':'Cancelar inscrição'}</Button>
          </div>}
        </div>;
      })}
    </>}
    {data.admin && registrations && areas.includes('financeiro') && <ExternalFinance id={id} revision={revision}/>}
    {data.admin && (registrations||sponsors) && <Documents changed={()=>refresh(v=>v+1)} url={'/eventos/'+id+'/documentos-externos'} entries={data.entries} registrations={registrations} sponsors={sponsors}/>}
  </section>;
}

function Documents({url,entries,registrations,sponsors,changed}:{changed:()=>void;url:string;entries:Entry[];registrations:boolean;sponsors:boolean}){
  const [result,set]=useState<Results>();
  const [number,search]=useState('');
  const [category,select]=useState(registrations?'inscricao':'donativo');
  const [busy,lock]=useState(false);
  const [error,warn]=useState('');
  async function load(payload?:object){
    warn('');lock(true);
    try {
      if(payload) { await axios.post(url,payload); changed(); }
      set((await axios.get<Results>(url,{params:{number}})).data);
    } catch(e){warn(message(e));}
    finally{lock(false);}
  }
  return <details onToggle={e=>{if(e.currentTarget.open&&!result&&!busy) void load();}}>
    <summary className="cursor-pointer font-semibold">Documentos Wintouch</summary>
    <p className="my-2">Confirme o cliente, a série e a data. A associação é interna e não confirma o pagamento.</p>
    <form className="flex gap-2" onSubmit={e=>{e.preventDefault();void load();}}>
      <Input value={number} maxLength={60} onChange={e=>search(e.target.value)} aria-label="Número do documento" placeholder="Número exato do documento"/>
      <Button disabled={busy} type="submit">Procurar</Button>
    </form>
    {error&&<p role="alert" className="text-destructive">{error}</p>}
    {result&&<>
      <select className={field+' my-2'} aria-label="Categoria" value={category} onChange={e=>select(e.target.value)}>
        {registrations&&<option value="inscricao">Inscrição</option>}
        {sponsors&&<><option value="donativo">Donativo</option><option value="patrocinio">Patrocínio</option></>}
      </select>
      {!result.documents.length&&<p>Sem documentos associados ou disponíveis para esta pesquisa.</p>}
      {result.documents.map(d=><div key={d.resource+d.id} className="border-t py-2 space-y-2">
        <p>{d.label}</p>
        {d.link?<><p>{{inscricao:'Inscrição',donativo:'Donativo',patrocinio:'Patrocínio'}[d.link.category]} · {entries.find(t=>t.id===d.link?.entry_id)?.name||result.sponsors.find(s=>s.id===d.link?.sponsor_id)?.nome}</p>
          <Button disabled={busy} type="button" variant="outline" onClick={()=>{if(window.confirm('Retirar apenas a associação no ClubOS?')) void load({unlink:d.link?.id});}}>Desassociar</Button></>:
          <form key={category} className="space-y-2" onSubmit={e=>{e.preventDefault();if(window.confirm('Confirmar a associação deste documento?')) void load({category,target:new FormData(e.currentTarget).get('target'),remote_id:d.id,resource:d.resource});}}>
            <select className={field} name="target" aria-label="Destinatário" required defaultValue="">
              <option value="">Selecionar destinatário</option>
              {category==='inscricao'?entries.filter(t=>!t.cancelled_at&&!t.club_id).map(t=><option key={t.id} value={t.id}>{display(t)} · {t.kind==='club'?'Clube':'Individual'}</option>):result.sponsors.map(s=><option value={s.id} key={s.id}>{s.nome}</option>)}
            </select>
            <Button disabled={busy} type="submit">Associar</Button>
          </form>}
      </div>)}
    </>}
  </details>;
}
