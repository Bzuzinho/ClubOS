import axios from 'axios';
import { useState, useEffect } from 'react';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';

type Item = {id:string; component:string; title:string; responsible?:string; due_on?:string; completed_at?:string};
type Props = {eventId:string; components:string[]; labels:Record<string,string>; canEdit:boolean};

export function EventWorkPanel({eventId, components, labels, canEdit}:Props) {
  const [items,setItems] = useState<Item[]>([]);
  const [active,select] = useState(components[0]);
  const [busy,setBusy] = useState(true);
  const [error,setError] = useState('');
  const url = '/eventos/'+eventId+'/tarefas';
  useEffect(()=>{
    if (!canEdit) return;
    const controller = new AbortController();
    axios.get<Item[]>(url,{signal:controller.signal}).then(r=>setItems(r.data))
      .catch(()=>{if(!controller.signal.aborted) setError('Não foi possível carregar as tarefas.');})
      .finally(()=>{if(!controller.signal.aborted) setBusy(false);});
    return ()=>controller.abort();
  },[url,canEdit]);

  async function save(data:object) {
    setBusy(true);
    setError('');
    try {
      const result = await axios.post<Item[]>(url,data);
      setItems(result.data);
      return true;
    } catch {
      setError('Não foi possível guardar. Confirme os campos e se a área continua ativa.');
      return false;
    } finally { setBusy(false); }
  }
  if (!canEdit) return null;
  const archived = items.filter(t=>!components.includes(t.component));
  const rows = (tasks:Item[], history=false)=>tasks.map(t=>
    <label key={t.id} className="flex items-start gap-2 py-2">
      <input type="checkbox" className="mt-1" checked={!!t.completed_at} disabled={busy || history}
        onChange={e=>void save({id:t.id,done:e.target.checked})}/>
      <span><span className={t.completed_at?'line-through':''}>{t.title}</span>
        <small className="block text-muted-foreground">{[history && labels[t.component],t.responsible,t.due_on?.split('-').reverse().join('/')].filter(Boolean).join(' · ')}</small>
      </span>
    </label>);
  return <section className="border-t pt-3 space-y-3 text-sm">
    {error && <p role="alert">{error}</p>}
    {!!components.length && <>
      <h3 className="font-semibold">Tarefas por área</h3>
      <div className="flex flex-wrap gap-1">{components.map(c=>{
        const list=items.filter(t=>t.component===c);
        return <Button key={c} size="sm" type="button" disabled={busy} aria-pressed={active===c}
          variant={active===c?'default':'outline'} onClick={()=>select(c)}>
          {labels[c]} · {list.filter(t=>t.completed_at).length}/{list.length}
        </Button>;
      })}</div>
      {rows(items.filter(t=>t.component===active))}
      <form key={active} className="space-y-2" onSubmit={async e=>{
        e.preventDefault();
        const form=e.currentTarget;
        if(!busy && await save({...Object.fromEntries(new FormData(form)),component:active})) form.reset();
      }}>
        <Input aria-label="Nova tarefa" name="title" placeholder="Nova tarefa" maxLength={200} required/>
        <div className="flex gap-2">
          <Input name="responsible" aria-label="Responsável" placeholder="Responsável" maxLength={100}/>
          <Input name="due_on" aria-label="Prazo" type="date"/>
        </div>
        <Button type="submit" disabled={busy}>Adicionar tarefa</Button>
      </form>
    </>}
    {!!archived.length && <details><summary>Histórico de áreas desativadas ({archived.length})</summary>{rows(archived,true)}</details>}
  </section>;
}
