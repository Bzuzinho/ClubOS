import { ExternalEntries } from './ExternalEntries';
import { EventWorkPanel } from './EventWorkPanel';
import { Switch } from '@/Components/ui/switch';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/Components/ui/tabs';
import type { EventRecord } from './EventosList';

export type EventComponentsConfig = {
  labels: Record<string, string>;
  templates: Record<string, string[]>;
  defaults: Record<string, string>;
  baseDefaults: Record<string, string>;
  custom: Record<string, string[]>;
};

type Settings = Pick<EventRecord, 'transporte_necessario' | 'taxa_inscricao' | 'custo_inscricao_por_prova' | 'custo_inscricao_por_salto' | 'custo_inscricao_estafeta'>;

const fees = {
  taxa_inscricao: 'Inscrição',
  custo_inscricao_por_prova: 'Prova',
  custo_inscricao_por_salto: 'Salto',
  custo_inscricao_estafeta: 'Estafeta',
} as const;

export function requiredComponents(data: Settings) {
  const keys = data.transporte_necessario ? ['transportes'] : [];
  if ((Object.keys(fees) as (keyof typeof fees)[]).some(key => Number(data[key]) > 0)) keys.push('inscricoes', 'financeiro');
  return keys;
}

export function EventComponentEditor({ config, selected, required, onChange }: {
  config: EventComponentsConfig; selected: string[]; required: string[]; onChange: (selection: string[]) => void;
}) {
  const models = { ...config.templates, ...config.custom };
  const matching = Object.keys(models).find(name => {
    const keys = new Set([...models[name], ...required]);
    return keys.size === selected.length && selected.every(key => keys.has(key));
  });
  return <section className="space-y-3 rounded-lg border bg-muted/20 p-3">
    <label className="block text-sm font-semibold" htmlFor="event-model">Modelo do evento</label>
    <select id="event-model" className="h-9 w-full rounded-md border bg-background px-2 text-sm" value={matching ?? ''}
      onChange={e => onChange(models[e.target.value])}>
      <option disabled value="">Seleção personalizada</option>
      {Object.keys(models).map(name => <option key={name} value={name}>{name}</option>)}
    </select>
    <p className="text-xs text-muted-foreground">Visão geral e informações estão sempre disponíveis. Alterar o modelo ajusta apenas as áreas deste evento.</p>
    <div className="grid gap-x-4 sm:grid-cols-2">
      {Object.entries(config.labels).map(([key, label]) => <label key={key} className="flex items-center justify-between gap-2 border-b py-2 text-sm">
        {label}
        <Switch aria-label={label} checked={selected.includes(key)} disabled={required.includes(key)}
          onCheckedChange={enabled => onChange(enabled ? [...selected, key] : selected.filter(item => item !== key))} />
      </label>)}
    </div>
    {required.includes('financeiro') && <p className="text-xs">As taxas positivas exigem Inscrições e Financeiro.</p>}
    {required.includes('transportes') && <p className="text-xs">Para desativar Transportes, desmarque a necessidade de transporte.</p>}
  </section>;
}

export function EventOverview({ event, labels, selected, audience, center, close, canEdit }: {
  event: EventRecord; labels: Record<string,string>; selected: string[]; audience: string;
  center?: string; close: () => void; canEdit: boolean;
}) {
  const transport = selected.includes('transportes');
  const finance = selected.includes('financeiro') && canEdit;
  return <Dialog open onOpenChange={open => { if (!open) close(); }}>
    <DialogContent className="max-h-[85dvh] overflow-y-auto break-words">
      <DialogHeader>
        <DialogTitle className="pr-6">{event.titulo}</DialogTitle>
        <DialogDescription>{event.data_inicio.slice(0,10).split('-').reverse().join('/')} · {event.local || 'Local por definir'}</DialogDescription>
      </DialogHeader>
      <Tabs defaultValue="geral" className="min-w-0">
        <TabsList className="h-auto flex-wrap justify-start">
          <TabsTrigger value="geral">Visão geral</TabsTrigger>
          <TabsTrigger value="info">Informações</TabsTrigger>
          {transport && <TabsTrigger value="transporte">Transportes</TabsTrigger>}
          {finance && <TabsTrigger value="financeiro">Financeiro</TabsTrigger>}
        </TabsList>
        <TabsContent value="geral" className="space-y-2 text-sm">
          <p>Público · {audience}</p>
          <p className="font-medium">Componentes selecionados ({selected.length})</p>
          <div className="flex flex-wrap gap-2">{selected.map(key => <span className="rounded-md border px-2 py-1 text-xs" key={key}>{labels[key] ?? key}</span>)}</div>
        </TabsContent>
        <TabsContent value="info" className="space-y-2 text-sm">
          <p>{event.descricao || 'Sem descrição'}</p>
          <p>Início · {event.data_inicio.slice(0,10).split('-').reverse().join('/')} {event.hora_inicio?.slice(0,5)}</p>
          {event.data_fim && <p>Fim · {event.data_fim.slice(0,10).split('-').reverse().join('/')} {event.hora_fim?.slice(0,5)}</p>}
          <p>{event.local_detalhes}</p>
        </TabsContent>
        {transport && <TabsContent value="transporte" className="space-y-2 text-sm">
          <p>{event.transporte_necessario ? 'Transporte necessário' : 'Sem transporte previsto'}</p>
          <p>{event.local_partida} {event.hora_partida?.slice(0,5)}</p>
          <p>{event.transporte_detalhes}</p>
        </TabsContent>}
        {finance && <TabsContent value="financeiro" className="space-y-2 text-sm">
          <p>Centro de custo · {center || 'Sem indicação'}</p>
          {(Object.keys(fees) as (keyof typeof fees)[]).map(key => event[key] != null && event[key] !== '' &&
            <p key={key}>{fees[key]} · {Number(event[key]).toLocaleString('pt-PT', { style: 'currency', currency: 'EUR' })}</p>)}
        </TabsContent>}
      </Tabs>
      {canEdit && selected.some(k=>["clubes","inscricoes","patrocinios"].includes(k)) && <ExternalEntries id={event.id} areas={selected}/>}
      <EventWorkPanel eventId={event.id} components={selected} labels={labels} canEdit={canEdit} />
    </DialogContent>
  </Dialog>;
}
