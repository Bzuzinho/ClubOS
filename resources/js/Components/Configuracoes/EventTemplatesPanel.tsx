import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Card, CardHeader, CardContent, CardTitle } from '@/Components/ui/card';
import { toast } from 'sonner';

export type EventModels = {
    labels: Record<string, string>;
    templates: Record<string, string[]>;
    defaults: Record<string, string>;
    baseDefaults: Record<string, string>;
    custom: Record<string, string[]>;
};

type Props = { catalog: EventModels; types: { id: string; nome: string; ativo: boolean }[] };

export function EventTemplatesPanel({ catalog, types }: Props) {
    const [selected, setSelected] = useState('');
    const [name, setName] = useState('');
    const [components, setComponents] = useState<string[]>([]);
    const [busy, setBusy] = useState(false);
    const models = { ...catalog.templates, ...catalog.custom };
    const editing = Object.prototype.hasOwnProperty.call(catalog.custom, selected);
    const select = (value: string) => {
        setSelected(value);
        setName(Object.prototype.hasOwnProperty.call(catalog.custom, value) ? value : '');
        setComponents(models[value] ?? []);
    };
    const save = (data: { action: string; name: string | null; type?: string; components?: string[] }) => {
        setBusy(true);
        router.put(route('configuracoes.eventos.modelos'), data, {
            preserveScroll: true,
            onSuccess: () => {
                if (data.action !== 'assign') select('');
                toast.success('Configuração guardada.');
            },
            onError: errors => toast.error(Object.values(errors)[0] || 'Não foi possível guardar.'),
            onFinish: () => setBusy(false),
        });
    };
    const options = Object.keys(models).map(key => <option key={key} value={key}>{key}</option>);
    const field = 'rounded-md border bg-background p-2 text-sm w-full min-w-0';
    return <Card className="mt-4">
        <CardHeader>
            <CardTitle className="text-lg">Modelos de eventos</CardTitle>
            <p className="text-sm text-muted-foreground">Os modelos aplicam-se a novos eventos. As alterações não afetam edições anteriores.</p>
        </CardHeader>
        <CardContent>
            <fieldset disabled={busy} className="min-w-0 space-y-4">
                <div className="grid gap-3 sm:grid-cols-2">
                    <label className="text-sm">Editar modelo ou partir de uma base
                        <select className={field} value={selected} onChange={e => select(e.target.value)}>
                            <option value="">Novo modelo</option>{options}
                        </select>
                    </label>
                    <label className="text-sm">Nome do modelo
                        <Input value={name} disabled={editing} maxLength={80} onChange={e => setName(e.target.value)} placeholder="Ex. Benedita Swim Master" />
                    </label>
                </div>
                <p className="text-sm">Visão geral e informações estão sempre disponíveis.</p>
                <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    {Object.entries(catalog.labels).map(([id, label]) => <label key={id} className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={components.includes(id)} onChange={e => setComponents(e.target.checked ? [...components, id] : components.filter(key => key !== id))} />{label}
                    </label>)}
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button type="button" disabled={!name.trim()} onClick={() => save({ action: editing ? 'edit' : 'create', name: name.trim(), components })}>
                        {editing ? 'Guardar modelo' : 'Criar modelo'}
                    </Button>
                    {editing && <Button type="button" variant="outline" onClick={() => {
                        if (window.confirm('Eliminar este modelo e repor as predefinições dos tipos associados? Os eventos existentes mantêm-se.')) save({ action: 'delete', name: selected });
                    }}>Eliminar modelo</Button>}
                </div>
                <h3 className="border-t pt-4 font-medium">Modelo por tipo de evento</h3>
                <div className="grid gap-3 sm:grid-cols-2">
                    {types.filter(t => t.ativo !== false).map(type => {
                        const key = type.nome.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
                        const base = catalog.baseDefaults?.[key];
                        const current = catalog.defaults[key];
                        return <label key={type.id} className="text-sm">{type.nome}
                            <select className={field} value={current === base ? '' : current ?? ''} onChange={e => save({ action: 'assign', type: type.id, name: e.target.value || null })}>
                                <option value="">Automático{base ? ' · ' + base : ''}</option>{options}
                            </select>
                        </label>;
                    })}
                </div>
            </fieldset>
        </CardContent>
    </Card>;
}
