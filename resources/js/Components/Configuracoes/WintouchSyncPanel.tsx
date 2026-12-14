import { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { Button } from '@/Components/ui/button';

const labels = {
    entities: 'Clientes',
    products: 'Artigos e serviços',
    document_types: 'Tipos de documento',
    document_series: 'Séries',
    product_documents: 'Documentos comerciais',
    settlement_documents: 'Liquidações',
};
type Resource = keyof typeof labels;
type Result = { run: string; offset: number; stored: number; done: boolean; completed_at: string };
export type SyncSummary = Partial<Record<Resource, { stored: number; completed_at: string }>>;
const resources = Object.keys(labels) as Resource[];

export function WintouchSyncPanel({ summary, busy, onChange }: { summary: SyncSummary; busy: boolean; onChange: (value: SyncSummary) => void }) {
    const [active, setActive] = useState<Resource | null>(null);
    const [progress, setProgress] = useState<Partial<Record<Resource, string>>>({});
    const cancel = useRef<AbortController | null>(null);
    useEffect(() => () => cancel.current?.abort(), []);

    async function sync() {
        if (busy || cancel.current) return;
        const controller = new AbortController();
        cancel.current = controller;
        setProgress({});
        const totals = { ...summary };
        try {
            for (const resource of resources) {
                if (controller.signal.aborted) break;
                setActive(resource);
                let offset = 0;
                let run: string | null = null;
                try {
                    while (!controller.signal.aborted) {
                        const response = await axios.post<Result>(route('configuracoes.wintouch.sync'), { resource, run, offset },
                            { signal: controller.signal, headers: { Accept: 'application/json' } });
                        const page: Result = response.data;
                        if (typeof page.done !== 'boolean' || (!page.done && page.offset <= offset)) throw new Error();
                        if (page.done) {
                            totals[resource] = { stored: page.stored, completed_at: page.completed_at };
                            onChange({ ...totals });
                            setProgress(prev => ({ ...prev, [resource]: 'Concluído' }));
                            break;
                        }
                        run = page.run;
                        offset = page.offset;
                        setProgress(prev => ({ ...prev, [resource]: page.stored + ' em preparação' }));
                    }
                } catch (error) {
                    const status = axios.isAxiosError(error) ? error.response?.status : undefined;
                    const message = controller.signal.aborted ? 'Interrompido' : status === 429 ? 'Limite de pedidos. Aguarde um minuto.' :
                        status === 409 ? 'Configuração alterada. Atualize a página.' : 'Falha na leitura';
                    setProgress(prev => ({ ...prev, [resource]: message }));
                    if (status !== 502) break;
                }
            }
        } finally {
            cancel.current = null;
            setActive(null);
        }
    }

    return <section className="mt-4 border-t pt-4">
        <h3 className="font-semibold">Sincronização de leitura</h3>
        <p className="my-2 text-sm text-muted-foreground">Copia o índice da Wintouch para uma área separada. Não altera pagamentos, stock ou documentos fiscais. Mantenha este separador aberto.</p>
        <div className="mb-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
            {resources.map(key => <div key={key} className="rounded-md border p-3 text-sm">
                <strong>{labels[key]}</strong>
                <p>{summary[key] ? `${summary[key].stored} registos · ${summary[key].completed_at}` : 'Sem leitura completa'}</p>
                <p>{active === key ? progress[key] ?? 'A consultar…' : progress[key]}</p>
            </div>)}
        </div>
        {active ? <Button type="button" variant="outline" onClick={() => cancel.current?.abort()}>Parar sincronização</Button> :
            <Button type="button" disabled={busy} onClick={sync}>Sincronizar dados</Button>}
        <span role="status" className="ml-2 text-sm">{active ? labels[active] : ''}</span>
    </section>;
}
