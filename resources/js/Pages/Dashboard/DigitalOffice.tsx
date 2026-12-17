import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { moduleScrollableContentClass, moduleViewportClass } from '@/lib/module-layout';
import { DigitalOfficePanel, type OfficeOverview } from './DigitalOfficePanel';

export default function DigitalOffice({ office }: { office: OfficeOverview }) {
    const [refreshing, setRefreshing] = useState(false);
    return <AuthenticatedLayout fullWidth header={<div>
        <h1 className="text-lg sm:text-xl font-semibold tracking-tight">Gabinete Digital</h1>
        <p className="text-xs text-muted-foreground">Supervisão dos agentes e evidência operacional</p>
    </div>}>
        <Head title="Gabinete Digital" />
        <div className={moduleViewportClass}>
            <div className={moduleScrollableContentClass + ' space-y-3'}>
                <Link href="/dashboard?mode=admin" className="inline-block text-sm text-primary underline">Voltar à administração</Link>
                <DigitalOfficePanel office={office} refreshing={refreshing} onRefresh={() => {
                    setRefreshing(true);
                    router.reload({ only: ['office'], onFinish: () => setRefreshing(false) });
                }} />
            </div>
        </div>
    </AuthenticatedLayout>;
}
