import { WintouchObservation } from './WintouchObservation';
import { FinancePeriodContext, financePeriod, PeriodPicker } from './FinancePeriod';
import { Head, usePage } from '@inertiajs/react';
import { Suspense, lazy, useEffect, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { ModuleHeader } from '@/Components/layout/ModuleHeader';
import { ModuleTabsList } from '@/Components/layout/ModuleTabsList';
import { moduleTabbedContentClass, moduleTabsClass, moduleViewportClass } from '@/lib/module-layout';
import { Tabs, TabsContent, TabsTrigger } from '@/Components/ui/tabs';
import { ChartLineUp, Receipt, ArrowsDownUp, Bank, ChartBar, FileText } from '@phosphor-icons/react';
import { useUrlTab } from '@/hooks/useUrlTab';
import {
  Fatura,
  FaturaItem,
  Movimento,
  MovimentoFinanceiro,
  MovimentoItem,
  LancamentoFinanceiro,
  ExtratoBancario,
  ConciliacaoMapa,
  CentroCusto,
  User,
  Supplier,
  Product,
  MonthlyFee,
  AgeGroup,
  InvoiceType,
  PaymentMethod,
  FinanceDashboardData,
  FiscalDocumentRequest,
} from './types';

const DashboardTab = lazy(() => import('./DashboardTab').then((module) => ({ default: module.DashboardTab })));
const FaturasTab = lazy(() => import('./FaturasTab').then((module) => ({ default: module.FaturasTab })));
const MovimentosTab = lazy(() => import('./MovimentosTab').then((module) => ({ default: module.MovimentosTab })));
const BancoTab = lazy(() => import('./BancoTab').then((module) => ({ default: module.BancoTab })));
const RelatoriosTab = lazy(() => import('./RelatoriosTab').then((module) => ({ default: module.RelatoriosTab })));
const FiscalDocumentsTab = lazy(() => import('./FiscalDocumentsTab').then((module) => ({ default: module.FiscalDocumentsTab })));
const ReceiptImportsTab = lazy(() => import('./ReceiptImportsTab').then((module) => ({ default: module.ReceiptImportsTab })));

const FINANCE_TABS = ['dashboard', 'mensalidades', 'movimentos', 'banco', 'importacao-recibos', 'relatorios', 'emissao-fiscal'] as const;

function TabFallback() {
  return <div className="py-8 text-sm text-muted-foreground">A carregar...</div>;
}

interface AccessPermission {
  permission_node_id: string;
  can_view: boolean;
  can_edit: boolean;
}

interface SharedPageProps {
  auth?: {
    user?: {
      perfil?: string | null;
    } | null;
  };
  accessControl?: {
    permissions?: AccessPermission[];
  };
}

interface Props {
  faturas: Fatura[];
  mensalidadesFaturas: Fatura[];
  faturaItens: FaturaItem[];
  movimentos: Movimento[];
  movimentosFinanceiros: MovimentoFinanceiro[];
  movimentoItens: MovimentoItem[];
  lancamentos: LancamentoFinanceiro[];
  extratos: ExtratoBancario[];
  conciliacoes: ConciliacaoMapa[];
  centrosCusto: CentroCusto[];
  users: User[];
  suppliers: Supplier[];
  products: Product[];
  mensalidades: MonthlyFee[];
  ageGroups: AgeGroup[];
  invoiceTypes: InvoiceType[];
  paymentMethods: PaymentMethod[];
  dashboardData: FinanceDashboardData;
  fiscalRequests: FiscalDocumentRequest[];
}

export default function FinanceiroIndex({
  faturas,
  mensalidadesFaturas,
  faturaItens,
  movimentos,
  movimentosFinanceiros,
  movimentoItens,
  lancamentos,
  extratos,
  conciliacoes,
  centrosCusto,
  users,
  suppliers,
  products,
  mensalidades,
  ageGroups,
  invoiceTypes,
  paymentMethods,
  dashboardData,
  fiscalRequests,
}: Props) {
  const page = usePage<Props & SharedPageProps & Record<string, unknown>>();
  const accessPermissions = page.props.accessControl?.permissions ?? [];
  const hasReceiptImportViewPermission = page.props.auth?.user?.perfil === 'admin'
    || accessPermissions.some((permission) => permission.permission_node_id === 'financeiro.importacao_recibos' && permission.can_view);
  const canEditReceiptImports = page.props.auth?.user?.perfil === 'admin'
    || accessPermissions.some((permission) => permission.permission_node_id === 'financeiro.importacao_recibos' && permission.can_edit);
  const [revision, revise] = useState(0);
  const [period, applyPeriod] = useState(() => financePeriod('recovery'));
  const [activeTab, setActiveTab] = useUrlTab(FINANCE_TABS, 'dashboard');
  const [faturasState, setFaturas] = useState<Fatura[]>(faturas || []);
  const [mensalidadesFaturasState, setMensalidadesFaturas] = useState<Fatura[]>(mensalidadesFaturas || []);
  const [faturaItensState, setFaturaItens] = useState<FaturaItem[]>(faturaItens || []);
  const [movimentosState, setMovimentos] = useState<Movimento[]>(movimentos || []);
  const [movimentosFinanceirosState, setMovimentosFinanceiros] = useState<MovimentoFinanceiro[]>(movimentosFinanceiros || []);
  const [movimentoItensState, setMovimentoItens] = useState<MovimentoItem[]>(movimentoItens || []);
  const [lancamentosState, setLancamentos] = useState<LancamentoFinanceiro[]>(lancamentos || []);
  const [extratosState, setExtratos] = useState<ExtratoBancario[]>(extratos || []);
  const [conciliacoesState, setConciliacoes] = useState<ConciliacaoMapa[]>(conciliacoes || []);
  const [productsState, setProducts] = useState<Product[]>(products || []);

  useEffect(() => {
    setFaturas(faturas || []);
  }, [faturas]);

  useEffect(() => {
    setMensalidadesFaturas(mensalidadesFaturas || []);
  }, [mensalidadesFaturas]);

  useEffect(() => {
    setFaturaItens(faturaItens || []);
  }, [faturaItens]);

  useEffect(() => {
    setMovimentos(movimentos || []);
  }, [movimentos]);

  useEffect(() => {
    setMovimentosFinanceiros(movimentosFinanceiros || []);
  }, [movimentosFinanceiros]);

  useEffect(() => {
    setMovimentoItens(movimentoItens || []);
  }, [movimentoItens]);

  useEffect(() => {
    setLancamentos(lancamentos || []);
  }, [lancamentos]);

  useEffect(() => {
    setExtratos(extratos || []);
  }, [extratos]);

  useEffect(() => {
    setConciliacoes(conciliacoes || []);
  }, [conciliacoes]);

  useEffect(() => {
    setProducts(products || []);
  }, [products]);

  useEffect(() => {
    if (activeTab === 'importacao-recibos' && !hasReceiptImportViewPermission) {
      setActiveTab('dashboard');
    }
  }, [activeTab, hasReceiptImportViewPermission, setActiveTab]);

  const [fiscalRows, setFiscalRows] = useState(fiscalRequests);
  useEffect(() => setFiscalRows(fiscalRequests), [fiscalRequests]);
  const [historyStatus, setHistoryStatus] = useState('');
  useEffect(() => {
    const controller = new AbortController();
    const sections: string[] = [];
    const operational = ['mensalidades', 'movimentos', 'banco'].includes(activeTab);
    if (operational && (faturas?.length >= 1000 || faturaItens?.length >= 3000)) sections.push('invoices');
    if (operational && (movimentos?.length >= 1000 || movimentoItens?.length >= 3000 || lancamentos?.length >= 1000)) sections.push('movements');
    if (activeTab === 'emissao-fiscal' && fiscalRequests?.length >= 1000) sections.push('fiscal');
    if (!sections.length) {
      setHistoryStatus('');
      return;
    }
    setHistoryStatus('A carregar o histórico completo…');
    Promise.all(sections.map(async section => {
      const response = await fetch(route('financeiro.period-dashboard')+'?section='+section, {
        signal: controller.signal, headers: {Accept:'application/json'},
      });
      if (!response.ok) throw Error();
      return response.json() as Promise<Partial<Props>>;
    })).then(results => {
      if (controller.signal.aborted) return;
      for (const data of results) {
        if (data.faturas) {
          setFaturas(data.faturas);
          setMensalidadesFaturas(data.faturas.filter(row => row.tipo === 'mensalidade'));
        }
        if (data.faturaItens) setFaturaItens(data.faturaItens);
        if (data.movimentos) setMovimentos(data.movimentos);
        if (data.movimentosFinanceiros) setMovimentosFinanceiros(data.movimentosFinanceiros);
        if (data.movimentoItens) setMovimentoItens(data.movimentoItens);
        if (data.lancamentos) setLancamentos(data.lancamentos);
        if (data.fiscalRequests) setFiscalRows(data.fiscalRequests);
      }
      setHistoryStatus('');
    }).catch(() => {
      if (!controller.signal.aborted) setHistoryStatus('Histórico incompleto. Volte a aplicar o período para tentar novamente.');
    });
    return () => controller.abort();
  }, [activeTab, revision, faturas, faturaItens, movimentos, movimentoItens, lancamentos, fiscalRequests]);

  const updateFaturasState = (updater: React.SetStateAction<Fatura[]>) => {
    setFaturas((current) => {
      const next = typeof updater === 'function'
        ? (updater as (current: Fatura[]) => Fatura[])(current)
        : updater;

      setMensalidadesFaturas((next || []).filter((invoice) => invoice.tipo === 'mensalidade'));

      return next;
    });
  };

  return (
    <AuthenticatedLayout
      fullWidth
      header={
        <ModuleHeader
          title="Financeiro"
          description="Mensalidades, movimentos, banco, importação de recibos, fiscalidade e relatórios."
        />
      }
    >
      <Head title="Gestao Financeira" />

      <div className={moduleViewportClass}>
        <Tabs value={activeTab} onValueChange={setActiveTab} className={moduleTabsClass}>
          <ModuleTabsList label="Áreas do Financeiro">
              <TabsTrigger value="dashboard" className="flex h-8 items-center justify-center gap-1 px-2 py-1 text-[11px] leading-none sm:h-7 sm:text-xs">
                <ChartLineUp size={14} />
                <span>Visão geral</span>
              </TabsTrigger>
              <TabsTrigger value="mensalidades" className="flex h-8 items-center justify-center gap-1 px-2 py-1 text-[11px] leading-none sm:h-7 sm:text-xs">
                <Receipt size={14} />
                <span>Mensalidades</span>
              </TabsTrigger>
              <TabsTrigger value="movimentos" className="flex h-8 items-center justify-center gap-1 px-2 py-1 text-[11px] leading-none sm:h-7 sm:text-xs">
                <ArrowsDownUp size={14} />
                <span>Movimentos</span>
              </TabsTrigger>
              <TabsTrigger value="banco" className="flex h-8 items-center justify-center gap-1 px-2 py-1 text-[11px] leading-none sm:h-7 sm:text-xs">
                <Bank size={14} />
                <span>Banco</span>
              </TabsTrigger>
              {hasReceiptImportViewPermission ? (
                <TabsTrigger value="importacao-recibos" className="flex h-8 items-center justify-center gap-1 px-2 py-1 text-[11px] leading-none sm:h-7 sm:text-xs">
                  <Receipt size={14} />
                  <span>Importar recibos</span>
                </TabsTrigger>
              ) : null}
              <TabsTrigger value="relatorios" className="flex h-8 items-center justify-center gap-1 px-2 py-1 text-[11px] leading-none sm:h-7 sm:text-xs">
                <ChartBar size={14} />
                <span>Relatórios</span>
              </TabsTrigger>
              <TabsTrigger value="emissao-fiscal" className="flex h-8 items-center justify-center gap-1 px-2 py-1 text-[11px] leading-none sm:h-7 sm:text-xs">
                <FileText size={14} />
                <span>Emissão fiscal</span>
              </TabsTrigger>
          </ModuleTabsList>

          <PeriodPicker period={period} apply={next=>{applyPeriod(next); revise(n=>n+1);}} tab={activeTab}/>
          {historyStatus ? <p role="status">{historyStatus}</p> : (
          <FinancePeriodContext.Provider key={revision+period.mode+period.from+period.to} value={period}>
          <TabsContent value="dashboard" className={moduleTabbedContentClass}>
            {activeTab === 'dashboard' ? (
              <Suspense fallback={<TabFallback />}>
                <DashboardTab
                  dashboardData={dashboardData}
                />
              </Suspense>
            ) : null}
          </TabsContent>

          <TabsContent value="mensalidades" className={moduleTabbedContentClass}>
            {activeTab === 'mensalidades' ? (
              <Suspense fallback={<TabFallback />}>
                <FaturasTab
                  faturas={faturasState}
                  setFaturas={updateFaturasState}
                  faturaItens={faturaItensState}
                  setFaturaItens={setFaturaItens}
                  lancamentos={lancamentosState}
                  setLancamentos={setLancamentos}
                  conciliacoes={conciliacoesState}
                  setConciliacoes={setConciliacoes}
                  extratos={extratosState}
                  setExtratos={setExtratos}
                  users={users || []}
                  mensalidades={mensalidades || []}
                  centrosCusto={centrosCusto || []}
                  products={productsState}
                  setProducts={setProducts}
                  invoiceTypes={invoiceTypes || []}
                  paymentMethods={paymentMethods || []}
                />
              </Suspense>
            ) : null}
          </TabsContent>

          <TabsContent value="movimentos" className={moduleTabbedContentClass}>
            {activeTab === 'movimentos' ? (
              <Suspense fallback={<TabFallback />}>
                <MovimentosTab
                  movimentos={movimentosState}
                  movimentosFinanceiros={movimentosFinanceirosState}
                  setMovimentos={setMovimentos}
                  movimentoItens={movimentoItensState}
                  setMovimentoItens={setMovimentoItens}
                  lancamentos={lancamentosState}
                  setLancamentos={setLancamentos}
                  users={users || []}
                  suppliers={suppliers || []}
                  centrosCusto={centrosCusto || []}
                  products={productsState}
                  setProducts={setProducts}
                />
              </Suspense>
            ) : null}
          </TabsContent>

          <TabsContent value="banco" className={moduleTabbedContentClass}>
            {activeTab === 'banco' ? (
              <Suspense fallback={<TabFallback />}>
                <BancoTab
                  extratos={extratosState}
                  setExtratos={setExtratos}
                  lancamentos={lancamentosState}
                  setLancamentos={setLancamentos}
                  faturas={faturasState}
                  setFaturas={setFaturas}
                  movimentos={movimentosState}
                  setMovimentos={setMovimentos}
                  setConciliacoes={setConciliacoes}
                  centrosCusto={centrosCusto || []}
                  users={users || []}
                />
              </Suspense>
            ) : null}
          </TabsContent>

          {hasReceiptImportViewPermission ? (
            <TabsContent value="importacao-recibos" className={moduleTabbedContentClass}>
              {activeTab === 'importacao-recibos' ? (
                <Suspense fallback={<TabFallback />}>
                  {page.props.auth?.user?.perfil === 'admin' && <WintouchObservation />}
                  <details className="mb-3"><summary className="cursor-pointer">Importar ou rever ficheiros PDF</summary><ReceiptImportsTab canEdit={canEditReceiptImports} /></details>
                </Suspense>
              ) : null}
            </TabsContent>
          ) : null}

          <TabsContent value="relatorios" className={moduleTabbedContentClass}>
            {activeTab === 'relatorios' ? (
              <Suspense fallback={<TabFallback />}>
                <RelatoriosTab
                  centrosCusto={centrosCusto || []}
                  users={users || []}
                  ageGroups={ageGroups || []}
                />
              </Suspense>
            ) : null}
          </TabsContent>

          <TabsContent value="emissao-fiscal" className={moduleTabbedContentClass}>
            {activeTab === 'emissao-fiscal' ? (
              <Suspense fallback={<TabFallback />}>
                <FiscalDocumentsTab fiscalRequests={fiscalRows || []} />
              </Suspense>
            ) : null}
          </TabsContent>
          </FinancePeriodContext.Provider>)}
        </Tabs>
      </div>
    </AuthenticatedLayout>
  );
}
