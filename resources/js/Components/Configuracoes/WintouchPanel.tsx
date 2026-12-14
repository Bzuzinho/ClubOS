import { WintouchSyncPanel, type SyncSummary } from './WintouchSyncPanel';
import { useState, type FormEvent } from 'react';
import axios from 'axios';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';

export type WintouchStatus = { active: boolean; code: string; version: string; sync?: SyncSummary | null };

export function WintouchPanel({ status, setStatus }: { status: WintouchStatus; setStatus: (value: WintouchStatus) => void }) {
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState('');

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (busy) return;
        const form = event.currentTarget;
        const remove = (event.nativeEvent as SubmitEvent).submitter?.getAttribute('value') === 'disconnect';
        if (remove && !window.confirm('Desligar a Wintouch e remover a chave guardada no ClubOS?')) return;
        const body = remove ? { action: 'disconnect' } : { action: 'connect', ...Object.fromEntries(new FormData(form)) };
        setBusy(true);
        setNotice('');
        try {
            const { data } = await axios.put<WintouchStatus>(route('configuracoes.wintouch.update'), body, {
                headers: { Accept: 'application/json' },
            });
            setStatus(data);
            setNotice(remove ? 'Ligação desativada.' : 'Empresa confirmada e chave guardada.');
        } catch (error) {
            setNotice(axios.isAxiosError(error) && error.response?.status === 422
                ? 'Não foi possível validar a chave, a versão ou o código da empresa. A configuração anterior foi mantida.'
                : 'Não foi possível confirmar a alteração. Atualize a página para verificar o estado.');
        } finally {
            (form.elements.namedItem('password') as HTMLInputElement).value = '';
            setBusy(false);
        }
    }

    return <Card className="mb-4">
        <CardHeader>
            <CardTitle>Wintouch Cloud</CardTitle>
            <p className="text-sm">{status.active ? 'Leitura configurada' : 'Ligação desativada'} · Emissão fiscal manual</p>
        </CardHeader>
        <CardContent>
            <form onSubmit={submit} className="space-y-3" autoComplete="off">
                <div className="grid gap-3 sm:grid-cols-3">
                    <div><Label htmlFor="wt-code">Código da empresa</Label>
                        <Input id="wt-code" name="code" defaultValue={status.code} required maxLength={64} /></div>
                    <div><Label htmlFor="wt-version">Versão da API</Label>
                        <select id="wt-version" name="version" defaultValue={status.version} className="block h-10 w-full rounded-md border bg-background px-3">
                            <option value="v1">v1</option><option value="1">1</option>
                        </select></div>
                    <div><Label htmlFor="wt-key">{status.active ? 'Nova chave API' : 'Chave API'}</Label>
                        <Input id="wt-key" name="password" type="password" required maxLength={2048} autoComplete="new-password" /></div>
                </div>
                <p className="text-sm text-muted-foreground">A chave fica cifrada e só é substituída após confirmar a empresa na Wintouch.</p>
                <div className="flex flex-wrap gap-2">
                    <Button disabled={busy} type="submit">{busy ? 'A processar…' : 'Testar e guardar'}</Button>
                    {status.active && <Button disabled={busy} type="submit" value="disconnect" formNoValidate variant="outline">Desligar</Button>}
                </div>
                <p role="status" className="text-sm">{notice}</p>
            </form>
            {status.active && status.sync && <WintouchSyncPanel key={status.code} summary={status.sync} busy={busy} onChange={sync => setStatus({ ...status, sync })} />}
        </CardContent>
    </Card>;
}
