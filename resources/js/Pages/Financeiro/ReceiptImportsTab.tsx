import { useFinancePeriod, matchesPeriod } from './FinancePeriod';
import { useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { toast } from 'sonner';

import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Card } from '@/Components/ui/card';
import { Checkbox } from '@/Components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Textarea } from '@/Components/ui/textarea';

import { ExtratoBancario, ReceiptImportBatch, ReceiptImportItem } from './types';

interface ReceiptImportUserOption {
  id: string;
  nome_completo?: string | null;
  numero_socio?: string | null;
}

interface ReceiptImportInvoiceOption {
  id: string;
  user_id: string;
  tipo: string;
  mes?: string | null;
  valor_total: number;
  data_pagamento?: string | null;
  numero_recibo?: string | null;
  valor_em_aberto?: number | null;
  estado_pagamento: string;
}

interface ReceiptImportsTabProps {
  canEdit: boolean;
}

interface FamilyOption { id: string; name: string; members: string[] }

interface ReceiptImportResponse {
  total_batches?: number;
  families?: FamilyOption[];
  batches: ReceiptImportBatch[];
  latest_batch_id?: string | null;
  users?: ReceiptImportUserOption[];
  invoices?: ReceiptImportInvoiceOption[];
}

const displayStatusStyles: Record<string, string> = {
  matched: 'bg-emerald-100 text-emerald-800',
  needs_user: 'bg-amber-100 text-amber-800',
  needs_invoice: 'bg-orange-100 text-orange-800',
  duplicate: 'bg-slate-200 text-slate-700',
  ready: 'bg-sky-100 text-sky-800',
  imported: 'bg-green-100 text-green-800',
  failed: 'bg-rose-100 text-rose-800',
  pending_review: 'bg-muted text-muted-foreground',
};

const formatCurrency = (value?: number | null) => (value === null || value === undefined ? '-' : `€${value.toFixed(2)}`);

export function ReceiptImportsTab({ canEdit }: ReceiptImportsTabProps) {
  const period = useFinancePeriod();
  const [batchPage, setBatchPage] = useState(1);
  const [batchTotal, setBatchTotal] = useState(0);
  const [batches, setBatches] = useState<ReceiptImportBatch[]>([]);
  const [userOptions, setUserOptions] = useState<ReceiptImportUserOption[]>([]);
  const [families, setFamilies] = useState<FamilyOption[]>([]);
  const [invoiceOptions, setInvoiceOptions] = useState<ReceiptImportInvoiceOption[]>([]);
  const [selectedBatchId, setSelectedBatchId] = useState<string>('');
  const [selectedIds, setSelectedIds] = useState<string[]>([]);
  const [loading, setLoading] = useState(false);
  const [creating, setCreating] = useState(false);
  const [committing, setCommitting] = useState(false);
  const [editItem, setEditItem] = useState<ReceiptImportItem | null>(null);
  const [editOpen, setEditOpen] = useState(false);
  const [statementPickerOpen, setStatementPickerOpen] = useState(false);
  const [statementPickerItemId, setStatementPickerItemId] = useState<string | null>(null);
  const [statementRows, setStatementRows] = useState<ExtratoBancario[]>([]);
  const [statementSearch, setStatementSearch] = useState('');
  const [statementPage, setStatementPage] = useState(1);
  const [statementTotal, setStatementTotal] = useState(0);
  const [statementExact, setStatementExact] = useState(false);
  const [statementError, setStatementError] = useState(false);
  const [statementLoading, setStatementLoading] = useState(false);
  const [zipFile, setZipFile] = useState<File | null>(null);
  const [usePendingDirectory, setUsePendingDirectory] = useState(false);
  const [pendingDirectory, setPendingDirectory] = useState('private/imports/receipts/pending');
  const [uploadOpen, setUploadOpen] = useState(false);
  const [reviewedAmount, setReviewedAmount] = useState('');
  const [paidOptions, setPaidOptions] = useState<ReceiptImportInvoiceOption[]>([]);
  const [paidLoading, setPaidLoading] = useState(false);
  const [editForm, setEditForm] = useState({
    link_paid: false,
    family_id: '',
    amounts: {} as Record<string, string>,
    user_id: '',
    invoice_ids: [] as string[],
    bank_statement_id: '',
    numero_recibo: '',
    recibo_emitido_em: '',
    notes: '',
  });

  const getCsrfToken = () => {
    const token = document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null;
    return token?.content || '';
  };

  const buildJsonHeaders = () => ({
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
    'X-CSRF-TOKEN': getCsrfToken(),
  });

  const selectedBatch = useMemo(
    () => batches.find((batch) => batch.id === selectedBatchId) ?? batches[0] ?? null,
    [batches, selectedBatchId],
  );
  const [receiptFilter, setReceiptFilter] = useState('all');
  const [receiptSearch, setReceiptSearch] = useState('');
  const visibleReceipts = useMemo(() => {
    const term = receiptSearch.trim().toLocaleLowerCase('pt-PT');
    return (selectedBatch?.items ?? []).filter(item => {
      if (item.recibo_emitido_em && !matchesPeriod(period,item.recibo_emitido_em)) return false;
      const closed = ['duplicate', 'imported', 'failed'].includes(item.status);
      if (receiptFilter === 'review' && (closed || item.is_ready)) return false;
      if (receiptFilter === 'ready' && (closed || !item.is_ready)) return false;
      if (receiptFilter === 'bank' && (closed || item.link_paid || item.bank_statement_id)) return false;
      if (['duplicate','imported','failed'].includes(receiptFilter) && item.status !== receiptFilter) return false;
      return !term || [item.file_name, item.numero_recibo, item.extracted_period_label, item.extracted_name,
        item.extracted_nif, item.user?.nome_completo, item.recibo_emitido_em, item.bank_statement?.descricao]
        .some(value => value?.toLocaleLowerCase('pt-PT').includes(term));
    });
  }, [selectedBatch, receiptFilter, receiptSearch, period]);
  const selectedItems = visibleReceipts.filter(item => selectedIds.includes(item.id));
  const selectedTotal = selectedItems.reduce((sum,item) => sum + Math.round(Number(item.valor || 0) * 100), 0) / 100;

  useEffect(() => {
    setPaidOptions([]);
    setPaidLoading(false);
    if (!editOpen || !editForm.link_paid || !editForm.user_id) return;
    const controller = new AbortController();
    const url = new URL(route('financeiro.receipt-imports.index'), window.location.origin);
    url.searchParams.set('paid_user_id', editForm.user_id);
    setPaidLoading(true);
    void fetch(url.toString(), { headers: { Accept: 'application/json' }, signal: controller.signal })
      .then(async response => {
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (!controller.signal.aborted) setPaidOptions(data.invoices);
      })
      .catch(() => {
        if (!controller.signal.aborted) toast.error('Não foi possível consultar pagamentos. Verifique a permissão de edição financeira.');
      })
      .finally(() => { if (!controller.signal.aborted) setPaidLoading(false); });
    return () => controller.abort();
  }, [editForm.link_paid, editForm.user_id, editOpen]);

  const filteredInvoices = useMemo(() => {
    if (!editForm.user_id) return [];

    if (editForm.link_paid) return paidOptions.filter(invoice => invoice.user_id === editForm.user_id);
    const family = families.find(row => row.id === editForm.family_id && row.members.includes(editForm.user_id));
    return invoiceOptions.filter((invoice) => (
      (family ? family.members.includes(invoice.user_id) : invoice.user_id === editForm.user_id)
      && ['pendente', 'vencido', 'parcial'].includes(invoice.estado_pagamento)
    ));
  }, [editForm.user_id, editForm.link_paid, paidOptions, invoiceOptions, editForm.family_id, families]);

  const lineAmount = (invoice: ReceiptImportInvoiceOption) => String(editForm.amounts[invoice.id]
    ?? invoice.valor_em_aberto ?? invoice.valor_total).replace(',', '.');
  const selectedLines = filteredInvoices.filter(invoice => editForm.invoice_ids.includes(invoice.id));
  const selectedCents = selectedLines.reduce((sum, invoice) => sum + Math.round(Number(lineAmount(invoice)) * 100), 0);
  const targetCents = Math.round(Number(editItem?.valor ?? reviewedAmount.replace(',', '.')) * 100);
  const invalidSplit = !editForm.link_paid && editForm.invoice_ids.length > 0 && (
    selectedLines.length !== editForm.invoice_ids.length || selectedCents !== targetCents ||
    selectedLines.some(invoice => !/^\d+(?:\.\d{1,2})?$/.test(lineAmount(invoice)) ||
      Number(lineAmount(invoice)) <= 0 || Number(lineAmount(invoice)) > (invoice.valor_em_aberto ?? invoice.valor_total))
  );

  useEffect(() => {
    void loadBatches(undefined, true);
  }, [batchPage]);

  useEffect(() => {
    if (!selectedBatchId && batches[0]) {
      setSelectedBatchId(batches[0].id);
    }
  }, [batches, selectedBatchId]);

  useEffect(() => {
    setSelectedIds([]);
    setReceiptFilter('all');
    setReceiptSearch('');
  }, [selectedBatchId]);

  const statementItem = selectedBatch?.items.find(item => item.id === statementPickerItemId);
  useEffect(() => {
    if (!statementPickerOpen || !statementItem || !Number(statementItem.valor)) return;
    const controller = new AbortController();
    setStatementLoading(true);
    setStatementRows([]);
    setStatementTotal(0);
    setStatementError(false);
    const timer = window.setTimeout(() => void loadStatements(statementSearch, controller.signal), 250);
    return () => { window.clearTimeout(timer); controller.abort(); };
  }, [statementPickerOpen, statementPickerItemId, statementSearch, statementPage, statementExact, statementItem?.valor, statementItem?.recibo_emitido_em]);


  const loadBatches = async (batchId?: string, includeOptions = false) => {
    setLoading(true);

    try {
      const url = new URL(route('financeiro.receipt-imports.index'), window.location.origin);
      url.searchParams.set('page',String(batchPage));
      if (period.from) {
        url.searchParams.set('from',period.from);
        url.searchParams.set('to',period.to);
      }
      if (includeOptions) {
        url.searchParams.set('include_options', '1');
      }

      const response = await fetch(url.toString(), {
        method: 'GET',
        headers: buildJsonHeaders(),
        credentials: 'same-origin',
      });

      if (!response.ok) {
        throw new Error('Erro ao carregar batches de importacao.');
      }

      const payload = await response.json() as ReceiptImportResponse;
      setBatches(payload.batches ?? []);
      setBatchTotal(payload.total_batches ?? 0);
      if (payload.families) setFamilies(payload.families);
      if (Array.isArray(payload.users)) {
        setUserOptions(payload.users);
      }
      if (Array.isArray(payload.invoices)) {
        setInvoiceOptions(payload.invoices);
      }
      setSelectedBatchId(payload.batches.some(b=>b.id===batchId) ? batchId! : payload.latest_batch_id || '');
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Erro ao carregar importacoes.');
    } finally {
      setLoading(false);
    }
  };

  const loadStatements = async (search: string, signal: AbortSignal) => {
    const currentItem = selectedBatch?.items.find((item) => item.id === statementPickerItemId);
    setStatementLoading(true);

    try {
      const url = new URL(route('financeiro.bank-statements.unreconciled'), window.location.origin);
      url.searchParams.set('per_page', '25');
      url.searchParams.set('page', String(statementPage));
      if (statementExact) url.searchParams.set('exact_available', '1');
      if (currentItem?.recibo_emitido_em) url.searchParams.set('receipt_date', currentItem.recibo_emitido_em.slice(0, 10));
      if (search.trim() !== '') {
        url.searchParams.set('search', search.trim());
      }
      if (currentItem?.valor) {
        url.searchParams.set('minimum_available', String(currentItem.valor));
      }

      const response = await fetch(url.toString(), {
        method: 'GET', signal,
        headers: buildJsonHeaders(),
        credentials: 'same-origin',
      });

      if (!response.ok) {
        throw new Error('Erro ao carregar movimentos bancarios.');
      }

      const payload = await response.json();
      if (signal.aborted) return;
      setStatementTotal(Number(payload.total || 0));
      setStatementRows(Array.isArray(payload?.data) ? payload.data : []);
    } catch (error) {
      if (signal.aborted) return;
      setStatementError(true);
      toast.error(error instanceof Error ? error.message : 'Erro ao carregar movimentos bancarios.');
    } finally {
      if (!signal.aborted) setStatementLoading(false);
    }
  };

  const handleCreateBatch = async () => {
    if (!canEdit) return;
    if (!usePendingDirectory && !zipFile) {
      toast.error('Selecione um PDF ou ZIP ou escolha a pasta pendente.');
      return;
    }

    setCreating(true);

    try {
      const formData = new FormData();
      if (zipFile) {
        formData.append(zipFile.name.toLowerCase().endsWith('.pdf') ? 'pdf_file' : 'zip_file', zipFile);
      }
      formData.append('use_pending_directory', usePendingDirectory ? '1' : '0');
      formData.append('pending_directory', pendingDirectory);

      const response = await fetch(route('financeiro.receipt-imports.store'), {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-TOKEN': getCsrfToken(),
        },
        credentials: 'same-origin',
        body: formData,
      });

      if (!response.ok) {
        throw new Error('Erro ao criar a importacao.');
      }

      const payload = await response.json() as { batch: ReceiptImportBatch };
      setUploadOpen(false);
      setZipFile(null);
      setUsePendingDirectory(false);
      setPendingDirectory('private/imports/receipts/pending');
      if (batchPage !== 1) setBatchPage(1);
      else await loadBatches(payload.batch.id);
      toast.success('Importacao criada.');
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Erro ao criar a importacao.');
    } finally {
      setCreating(false);
    }
  };

  const openEditDialog = (item: ReceiptImportItem) => {
    setReviewedAmount('');
    setEditItem(item);
    setEditForm({
      link_paid: !!item.link_paid,
      family_id: item.family_id ?? '',
      amounts: item.amounts ?? {},
      user_id: item.user_id ?? '',
      invoice_ids: item.link_paid ? (item.invoice_id ? [item.invoice_id] : []) : (item.invoice_ids ?? (item.invoice_id ? [item.invoice_id] : [])),
      bank_statement_id: item.bank_statement_id ?? '',
      numero_recibo: item.numero_recibo ?? '',
      recibo_emitido_em: item.recibo_emitido_em ?? '',
      notes: item.notes ?? '',
    });
    setEditOpen(true);
  };

  const handleUpdateItem = async () => {
    if (!editItem || !canEdit) return;

    try {
      const response = await fetch(route('financeiro.receipt-imports.items.update', editItem.id), {
        method: 'PATCH',
        headers: {
          ...buildJsonHeaders(),
          'Content-Type': 'application/json',
        },
        credentials: 'same-origin',
        body: JSON.stringify({
          ...editForm,
          amounts: editForm.link_paid ? {} : Object.fromEntries(selectedLines.map(invoice => [invoice.id, lineAmount(invoice)])),
          ...(editItem.valor == null && reviewedAmount ? { reviewed_amount: reviewedAmount.replace(',', '.') } : {}),
        }),
      });

      if (!response.ok) {
        throw new Error((await response.json().catch(() => null))?.message ?? 'Erro ao atualizar o item.');
      }

      await loadBatches(selectedBatchId);
      setEditOpen(false);
      toast.success('Item atualizado.');
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Erro ao atualizar o item.');
    }
  };

  const handleCommit = async () => {
    if (!selectedBatch || selectedItems.length === 0 || !canEdit) {
      return;
    }

    const invalidItem = selectedItems.find((item) => !item.is_ready);
    if (invalidItem) {
      toast.error('Reveja o titular, o total, a operação, a data do recibo e, para novas liquidações, o banco.');
      return;
    }

    const linkIds = selectedItems.filter(item => item.link_paid).map(item => item.id);
    if (linkIds.length && !window.confirm(
      `Associar ${linkIds.length} recibo(s) a operações pagas e registar o documento nos pedidos fiscais elegíveis? Novas liquidações na seleção: ${selectedItems.length - linkIds.length}.`
    )) return;
    const grouped = selectedItems.filter(item => item.link_paid && item.paid_group && item.paid_group.delivery_eligible !== false);
    const sendGroupIds = grouped.length && window.confirm(
      `Autorizar o envio de ${grouped.length} recibo(s) agrupado(s) ao destinatário registado (nos agregados, exclusivamente ao responsável fiscal), quando o envio automático estiver ativo? Se cancelar, os originais serão apenas arquivados.`
    ) ? grouped.map(item => item.id) : [];
    setCommitting(true);

    try {
      const response = await fetch(route('financeiro.receipt-imports.commit', selectedBatch.id), {
        method: 'POST',
        headers: {
          ...buildJsonHeaders(),
          'Content-Type': 'application/json',
        },
        credentials: 'same-origin',
        body: JSON.stringify({
          item_ids: selectedItems.map(item => item.id), link_ids: linkIds, send_group_ids: sendGroupIds,
          reviews: Object.fromEntries(selectedItems.map(item => [item.id, item.review_hash])),
        }),
      });

      if (!response.ok) {
        throw new Error((await response.json().catch(() => null))?.message ?? 'Erro ao confirmar a importacao.');
      }

      await loadBatches(selectedBatch.id, true);
      setSelectedIds([]);
      router.reload({
        only: ['faturas', 'mensalidadesFaturas', 'extratos', 'conciliacoes', 'lancamentos', 'dashboardData'],
      });
      toast.success('Importacao confirmada.');
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Erro ao confirmar a importacao.');
    } finally {
      setCommitting(false);
    }
  };

  const toggleSelection = (itemId: string, checked: boolean | 'indeterminate') => {
    setSelectedIds((current) => {
      if (checked === true) {
        return Array.from(new Set([...current, itemId]));
      }

      return current.filter((id) => id !== itemId);
    });
  };

  const selectStatement = async (statementId: string) => {
    if (!statementPickerItemId || !canEdit) return;

    const item = selectedBatch?.items.find((entry) => entry.id === statementPickerItemId);
    if (!item) return;

    try {
      const response = await fetch(route('financeiro.receipt-imports.items.update', item.id), {
        method: 'PATCH',
        headers: {
          ...buildJsonHeaders(),
          'Content-Type': 'application/json',
        },
        credentials: 'same-origin',
        body: JSON.stringify({ bank_statement_id: statementId }),
      });

      if (!response.ok) {
        throw new Error('Erro ao selecionar o movimento bancario.');
      }

      setStatementPickerOpen(false);
      setStatementPickerItemId(null);
      setStatementSearch('');
      await loadBatches(selectedBatchId);
      toast.success('Movimento bancario associado.');
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Erro ao selecionar o movimento bancario.');
    }
  };

  return (
    <div className="space-y-4">
      <Card className="p-4 space-y-4">
        <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
          <div>
            <h3 className="text-base font-semibold">Importação de Recibos</h3>
            <p className="text-sm text-muted-foreground">Importe PDFs antigos, valide os matches e confirme a liquidação no fluxo financeiro canónico.</p>
          </div>
          <div className="flex gap-2">
            <Button variant="outline" onClick={() => void loadBatches(selectedBatchId)} disabled={loading}>
              Atualizar
            </Button>
            <Button onClick={() => setUploadOpen(true)} disabled={!canEdit}>
              Nova importação
            </Button>
          </div>
        </div>

        {batchTotal>10 && <div className="flex items-center gap-2 text-sm">
          <Button type="button" variant="outline" disabled={loading||batchPage===1} onClick={()=>setBatchPage(p=>p-1)}>Lotes anteriores</Button>
          {batchPage} / {Math.ceil(batchTotal/10)}
          <Button type="button" variant="outline" disabled={loading||batchPage*10>=batchTotal} onClick={()=>setBatchPage(p=>p+1)}>Mais lotes</Button>
        </div>}
        {batches.length > 0 ? (
          <div className="grid gap-3 lg:grid-cols-3">
            {batches.map((batch) => (
              <button
                key={batch.id}
                type="button"
                className={`rounded-lg border p-3 text-left transition ${selectedBatch?.id === batch.id ? 'border-primary bg-primary/5' : 'border-border hover:border-primary/50'}`}
                onClick={() => setSelectedBatchId(batch.id)}
              >
                <div className="flex items-center justify-between gap-2">
                  <span className="text-sm font-medium">{batch.source_name || batch.source_type}</span>
                  <Badge className={displayStatusStyles[batch.status] || displayStatusStyles.pending_review}>{batch.status}</Badge>
                </div>
                <div className="mt-2 text-xs text-muted-foreground">
                  <div>{batch.items_count} ficheiros</div>
                  <div>{batch.imported_count} importados</div>
                </div>
              </button>
            ))}
          </div>
        ) : (
          <div className="rounded-lg border border-dashed p-6 text-sm text-muted-foreground">
            Sem lotes para o período selecionado.
          </div>
        )}
      </Card>

      {selectedBatch ? (
        <Card className="p-4 space-y-4">
          <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
            <div>
              <h4 className="text-sm font-semibold">Itens da importação</h4>
              <p className="text-xs text-muted-foreground">Selecione os itens prontos para confirmar ou corrija manualmente os que ficaram pendentes.</p>
            </div>
            <div className="flex gap-2">
              <Button variant="outline" disabled={selectedItems.length === 0 || committing} onClick={handleCommit}>
                Confirmar importação
              </Button>
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2 text-sm">
            <Input className="w-full md:w-72" aria-label="Pesquisar recibos" placeholder="Recibo, nome, NIF ou período" value={receiptSearch}
              onChange={e=>{setReceiptSearch(e.target.value); setSelectedIds([]);}}/>
            <select className="rounded-md border bg-background p-2" aria-label="Filtrar recibos" value={receiptFilter}
              onChange={e=>{setReceiptFilter(e.target.value); setSelectedIds([]);}}>
              <option value="all">Todos</option><option value="review">Por rever</option>
              <option value="bank">Sem movimento bancário</option><option value="ready">Prontos</option>
              <option value="duplicate">Duplicados</option><option value="failed">Com erro</option>
              <option value="imported">Importados</option>
            </select>
            <span role="status">{visibleReceipts.length} de {selectedBatch.items.length} · Selecionados {selectedItems.length} · {formatCurrency(selectedTotal)}</span>
          </div>
          <Table responsive>
            <TableHeader>
              <TableRow>
                <TableHead className="w-10">Sel.</TableHead>
                <TableHead>Ficheiro</TableHead>
                <TableHead>Recibo</TableHead>
                <TableHead>Extraído</TableHead>
                <TableHead>Atleta</TableHead>
                <TableHead>Fatura</TableHead>
                <TableHead>Banco</TableHead>
                <TableHead>Estado</TableHead>
                <TableHead className="text-right">Ações</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {visibleReceipts.map((item) => (
                <TableRow key={item.id}>
                  <TableCell label="Sel.">
                    <Checkbox
                      checked={selectedIds.includes(item.id)}
                      onCheckedChange={(checked) => toggleSelection(item.id, checked)}
                      disabled={!canEdit || ['imported', 'failed', 'duplicate'].includes(item.status)}
                    />
                  </TableCell>
                  <TableCell label="Ficheiro">
                    <div className="font-medium">{item.file_name}</div>
                    <div className="text-xs text-muted-foreground">{formatCurrency(item.valor)}</div>
                  </TableCell>
                  <TableCell label="Recibo">
                    <div>{item.numero_recibo || '-'}</div>
                    <div className="text-xs text-muted-foreground">{item.recibo_emitido_em || 'Sem data · rever'}</div>
                    {item.extracted_period_label && <div className="text-xs">Período · {item.extracted_period_label}</div>}
                  </TableCell>
                  <TableCell label="Extraído">
                    <div>{item.extracted_name || '-'}</div>
                    <div className="text-xs text-muted-foreground">{item.extracted_nif || item.extracted_member_number || item.extracted_email || '-'}</div>
                  </TableCell>
                  <TableCell label="Atleta">
                    <div>{item.user?.nome_completo || '-'}</div>
                    <div className="text-xs text-muted-foreground">Confiança: {item.confidence_score.toFixed(0)}%</div>
                  </TableCell>
                  <TableCell label="Fatura">
                    {item.family_id && <div>Agregado · {families.find(row => row.id === item.family_id)?.name ?? 'Histórico'}</div>}
                    {Object.entries(item.amounts ?? {}).map(([id, value]) => {
                      const invoice = invoiceOptions.find(row => row.id === id);
                      const member = userOptions.find(row => row.id === invoice?.user_id);
                      return <div key={id}>{member?.nome_completo ?? id.slice(0, 8)} · {formatCurrency(Number(value))}</div>;
                    })}
                    <div>{(item.invoice_ids?.length ?? 0) > 1 ? `${item.invoice_ids?.length} operações` : item.invoice ? `${item.invoice.tipo} ${item.invoice.mes ?? ''}`.trim() : '-'}</div>
                    <div className="text-xs text-muted-foreground">{item.invoice && (item.invoice_ids?.length ?? 0) <= 1 ? `${formatCurrency(item.invoice.valor_total)} | ${item.invoice.estado_pagamento}` : '-'}</div>
                  </TableCell>
                  <TableCell label="Banco">
                    <div>{item.link_paid ? 'Pagamento existente' : item.bank_statement?.descricao || '-'}</div>
                    {item.paid_group && <div className="space-y-1 text-xs text-muted-foreground">
                      <div>{item.paid_group.lines.filter(line => line.kind !== 'credit').length} obrigações · {formatCurrency(item.paid_group.total_cents / 100)}</div>
                      {item.paid_group.lines.map((line, index) => <div key={index}>{line.description}: {formatCurrency(line.amount_cents / 100)}</div>)}
                      {item.paid_group.family_scope && <div>Recibo familiar: envio apenas ao responsável fiscal registado.</div>}
                      {item.paid_group.delivery_eligible === false && <div>Arquivo apenas; envio ainda indisponível para esta composição.</div>}
                    </div>}
                    <div className="text-xs text-muted-foreground">
                      {item.bank_statement ? `${formatCurrency(item.bank_statement.valor)} | pendente ${formatCurrency(item.bank_statement.valor_por_conciliar)}` : '-'}
                    </div>
                  </TableCell>
                  <TableCell label="Estado">
                    <Badge className={displayStatusStyles[item.display_status || item.status] || displayStatusStyles.pending_review}>
                      {item.display_status || item.status}
                    </Badge>
                    {item.failure_reason ? (
                      <div className="mt-1 text-xs text-rose-700">{item.failure_reason}</div>
                    ) : null}
                  </TableCell>
                  <TableCell label="Ações" className="text-right">
                    <div className="flex justify-end gap-2">
                      <Button type="button" size="sm" variant="outline" onClick={() => window.open(item.preview_url, '_blank', 'noopener,noreferrer')}>
                        PDF
                      </Button>
                      <Button type="button" size="sm" variant="outline" onClick={() => openEditDialog(item)} disabled={!canEdit || ['imported', 'duplicate', 'failed'].includes(item.status)}>
                        Corrigir
                      </Button>
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => {
                          setStatementPage(1);
                          setStatementExact(false);
                          setStatementSearch('');
                          setStatementPickerItemId(item.id);
                          setStatementPickerOpen(true);
                        }}
                        disabled={!canEdit || !(Number(item.valor) > 0) || item.link_paid || ['imported', 'duplicate', 'failed'].includes(item.status)}
                      >
                        Banco
                      </Button>
                    </div>
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </Card>
      ) : null}

      <Dialog open={uploadOpen} onOpenChange={setUploadOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Criar importação</DialogTitle>
            <DialogDescription>Carregue um PDF ou ZIP de recibos ou reutilize a pasta privada pendente.</DialogDescription>
          </DialogHeader>
          <div className="space-y-4">
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={usePendingDirectory} onChange={(event) => setUsePendingDirectory(event.target.checked)} />
              Usar pasta pendente em storage
            </label>

            {usePendingDirectory ? (
              <div className="space-y-2">
                <Label htmlFor="pendingDirectory">Pasta pendente</Label>
                <Input id="pendingDirectory" value={pendingDirectory} onChange={(event) => setPendingDirectory(event.target.value)} />
              </div>
            ) : (
              <div className="space-y-2">
                <Label htmlFor="zipFile">PDF ou ZIP de recibos</Label>
                <Input id="zipFile" type="file" accept=".pdf,.zip" onChange={(event) => setZipFile(event.target.files?.[0] ?? null)} />
              </div>
            )}
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setUploadOpen(false)}>Cancelar</Button>
            <Button onClick={handleCreateBatch} disabled={creating}>{creating ? 'A processar...' : 'Criar importação'}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={editOpen} onOpenChange={setEditOpen}>
        <DialogContent className="max-w-2xl max-h-[85vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Corrigir item</DialogTitle>
            <DialogDescription>Escolha o titular e distribua o total do recibo pelas operações selecionadas.</DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 md:grid-cols-2">
            <div className="space-y-2">
              <Label>Tipo de associação</Label>
              <select aria-label="Tipo de associação" className="w-full rounded-md border px-3 py-2 text-sm"
                value={editForm.link_paid ? 'paid' : 'settle'}
                onChange={event => setEditForm(current => ({
                  ...current, link_paid: event.target.value === 'paid', invoice_ids: [], amounts: {}, family_id: '', bank_statement_id: '',
                }))}>
                <option value="settle">Liquidar operações em aberto</option>
                <option value="paid">Anexar a um pagamento existente</option>
              </select>
              {editForm.link_paid && <p className="text-sm">Confirme o número e a data do PDF. Se a operação pertencer a um pagamento agrupado, todas as obrigações serão propostas automaticamente, sem nova liquidação.</p>}
              <Label>Utilizador</Label>
              <select className="w-full rounded-md border px-3 py-2 text-sm" value={editForm.user_id} onChange={(event) => setEditForm((current) => ({ ...current, user_id: event.target.value, invoice_ids: [], family_id: '', amounts: {} }))}>
                <option value="">Selecionar...</option>
                {userOptions.map((user) => (
                  <option key={user.id} value={user.id}>{user.nome_completo} {user.numero_socio ? `(${user.numero_socio})` : ''}</option>
                ))}
              </select>
              {!editForm.link_paid && editForm.user_id && (
                <label className="block text-sm">Âmbito do pagamento
                  <select className="w-full rounded-md border p-2" value={editForm.family_id}
                    onChange={event => setEditForm(current => ({ ...current, family_id: event.target.value, invoice_ids: [], amounts: {} }))}>
                    <option value="">Apenas o titular</option>
                    {families.filter(row => row.members.includes(editForm.user_id)).map(row => (
                      <option key={row.id} value={row.id}>Agregado · {row.name}</option>
                    ))}
                  </select>
                </label>
              )}
            </div>
            <div className="space-y-2">
              {editItem && editItem.valor == null && (
                <label className="text-sm">Confirme o total no PDF (€)
                  <Input inputMode="decimal" value={reviewedAmount} onChange={event => setReviewedAmount(event.target.value)} />
                </label>
              )}
              <Label>Operações {editItem?.valor != null ? '· recibo ' + formatCurrency(editItem.valor) : ''}</Label>
              <div className="max-h-40 space-y-2 overflow-y-auto rounded-md border p-2">
                {paidLoading && <p>A consultar pagamentos…</p>}
                {!paidLoading && filteredInvoices.length === 0 && <p className="text-sm">Sem operações disponíveis.</p>}
                {filteredInvoices.map((invoice) => (
                  <div key={invoice.id} className="space-y-1"><label className="flex items-center gap-2 text-sm">
                    <input type={editForm.link_paid ? 'radio' : 'checkbox'} checked={editForm.invoice_ids.includes(invoice.id)}
                      onChange={() => setEditForm(current => ({
                        ...current,
                        invoice_ids: current.link_paid ? [invoice.id] : current.invoice_ids.includes(invoice.id)
                          ? current.invoice_ids.filter(id => id !== invoice.id)
                          : [...current.invoice_ids, invoice.id],
                      }))} />
                    {editForm.link_paid && <span>{invoice.data_pagamento?.slice(0, 10)} {invoice.numero_recibo || invoice.id.slice(0, 8)}</span>}
                    {editForm.family_id && (userOptions.find(user => user.id === invoice.user_id)?.nome_completo ?? invoice.user_id)}
                    {invoice.tipo} {invoice.mes ?? ''} · {formatCurrency(invoice.valor_em_aberto ?? invoice.valor_total)}
                  </label>
                  {!editForm.link_paid && editForm.invoice_ids.includes(invoice.id) && (
                    <label className="block text-xs">Valor a liquidar (€)
                      <Input inputMode="decimal" value={editForm.amounts[invoice.id] ?? lineAmount(invoice)}
                        onChange={event => setEditForm(current => ({ ...current, amounts: { ...current.amounts, [invoice.id]: event.target.value } }))} />
                    </label>
                  )}
                  </div>
                ))}
              </div>
              <p className="text-sm" aria-live="polite">Selecionado · {Number.isFinite(selectedCents) ? formatCurrency(selectedCents / 100) : '—'}</p>
              {invalidSplit && <p className="text-sm text-red-700">Verifique os valores e os saldos. A soma deve coincidir com o total do recibo.</p>}
            </div>
            <div className="space-y-2">
              <Label>Número do recibo</Label>
              <Input value={editForm.numero_recibo} onChange={(event) => setEditForm((current) => ({ ...current, numero_recibo: event.target.value }))} />
            </div>
            <div className="space-y-2">
              <Label>Data do recibo</Label>
              <Input type="date" value={editForm.recibo_emitido_em} onChange={(event) => setEditForm((current) => ({ ...current, recibo_emitido_em: event.target.value }))} />
            </div>
            <div className="md:col-span-2 space-y-2">
              <Label>Notas internas</Label>
              <Textarea maxLength={1500} value={editForm.notes} onChange={(event) => setEditForm((current) => ({ ...current, notes: event.target.value }))} />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setEditOpen(false)}>Cancelar</Button>
            <Button onClick={handleUpdateItem} disabled={!canEdit || invalidSplit || paidLoading || (editForm.link_paid && (!editForm.recibo_emitido_em || !filteredInvoices.some(invoice => editForm.invoice_ids.includes(invoice.id))))}>Guardar</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={statementPickerOpen} onOpenChange={setStatementPickerOpen}>
        <DialogContent className="max-h-[90dvh] max-w-4xl overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Escolher movimento bancário</DialogTitle>
            <DialogDescription>Recibo {statementItem?.numero_recibo} · {formatCurrency(statementItem?.valor)} · {statementItem?.recibo_emitido_em || 'Sem data'}. Primeiro aparecem os saldos exatos, depois os superiores. Dentro de cada grupo, a data mais próxima surge primeiro quando há data de emissão. Confirme o ordenante.</DialogDescription>
          </DialogHeader>
          <div className="space-y-3">
            <Input placeholder="Filtrar descrição, referência ou conta" value={statementSearch} onChange={(event) => { setStatementPage(1); setStatementSearch(event.target.value); }} />
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={statementExact} onChange={e=>{setStatementPage(1); setStatementExact(e.target.checked);}}/>Só saldo pendente igual ao recibo</label>
            <Table responsive>
              <TableHeader>
                <TableRow>
                  <TableHead>Data</TableHead>
                  <TableHead>Descrição</TableHead>
                  <TableHead>Valor</TableHead>
                  <TableHead>Já alocado</TableHead>
                  <TableHead>Pendente</TableHead>
                  <TableHead className="text-right">Ação</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {statementRows.map((statement) => (
                  <TableRow key={statement.id}>
                    <TableCell label="Data">{statement.data_movimento}</TableCell>
                    <TableCell label="Descrição">
                      <div>{statement.descricao}</div>
                      <div className="text-xs text-muted-foreground">{statement.conta || '-'} · {statement.referencia || 'Sem referência'}</div>
                    </TableCell>
                    <TableCell label="Valor">{formatCurrency(statement.valor)}</TableCell>
                    <TableCell label="Já alocado">{formatCurrency(statement.valor_conciliado)}</TableCell>
                    <TableCell label="Pendente">{formatCurrency(statement.valor_por_conciliar)}
                      {Number(statement.valor_por_conciliar) === Number(statementItem?.valor) && <div className="text-xs font-medium">Saldo exato</div>}
                    </TableCell>
                    <TableCell label="Ação" className="text-right">
                      <Button type="button" size="sm" variant="outline" onClick={() => void selectStatement(statement.id)} disabled={statementLoading || !canEdit}>
                        Selecionar
                      </Button>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
            <div className="flex flex-wrap items-center justify-between gap-2 text-sm" role="status">
              {statementLoading ? 'A carregar movimentos…' : statementError ? 'Falha ao consultar o banco.' : statementTotal === 0 ? 'Nenhum recebimento disponível para estes critérios.' :
                <>{statementTotal} movimentos · Página {statementPage} de {Math.ceil(statementTotal / 25)}</>}
              <div className="flex gap-2">
                <Button type="button" variant="outline" disabled={statementLoading || statementPage <= 1} onClick={()=>setStatementPage(p=>p-1)}>Anterior</Button>
                <Button type="button" variant="outline" disabled={statementLoading || statementPage*25 >= statementTotal} onClick={()=>setStatementPage(p=>p+1)}>Seguinte</Button>
              </div>
            </div>
          </div>
        </DialogContent>
      </Dialog>
    </div>
  );
}