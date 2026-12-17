import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import { useEffect, useMemo, useState } from 'react';
import { format } from 'date-fns';
import { toast } from 'sonner';

import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Card } from '@/Components/ui/card';
import { Checkbox } from '@/Components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';

import { BankReconciliationSuggestion, BankReconciliationAssistedAllocationContext, CentroCusto, ExtratoBancario, OpenInvoiceListItem, OpenMovementListItem } from './types';

type CreditTarget =
  | { key: string; kind: 'user'; id: string; label: string }
  | { key: string; kind: 'family'; id: string; label: string };

interface BankStatementReconciliationDialogProps {
  open: boolean;
  statement: ExtratoBancario | null;
  centrosCusto: CentroCusto[];
  assistedContext?: BankReconciliationAssistedAllocationContext | null;
  assistedSuggestion?: Pick<BankReconciliationSuggestion, 'id'> | null;
  buildRouteUrl: (name: string, params?: string | number, query?: Record<string, string>) => string;
  buildJsonHeaders: () => Record<string, string>;
  onCompleted: (statementId: string) => void;
  onOpenChange: (open: boolean) => void;
}

const toNumber = (value: unknown, fallback = 0): number => {
  if (typeof value === 'number' && !Number.isNaN(value)) return value;
  if (typeof value === 'string' && value.trim() !== '') {
    const parsed = Number(value);
    return Number.isNaN(parsed) ? fallback : parsed;
  }

  return fallback;
};

const getStatementStatus = (statement: ExtratoBancario | null): 'unreconciled' | 'partial' | 'reconciled' => {
  if (!statement) return 'unreconciled';
  if (statement.conciliacao_status === 'partial' || statement.conciliacao_status === 'reconciled' || statement.conciliacao_status === 'unreconciled') {
    return statement.conciliacao_status;
  }

  return statement.conciliado ? 'reconciled' : 'unreconciled';
};

const formatCurrency = (value: number) => `€${value.toFixed(2)}`;

const formatDateLabel = (value?: string | null) => {
  if (!value) return '-';

  const parsed = new Date(value);
  return Number.isNaN(parsed.getTime()) ? value : format(parsed, 'dd/MM/yyyy');
};

const formatReferenceMonthLabel = (value?: string | null): string => {
  if (!value) return '-';

  const match = /^(\d{4})-(\d{2})$/.exec(value.trim());
  if (!match) return value;

  const monthNames = [
    'janeiro',
    'fevereiro',
    'marco',
    'abril',
    'maio',
    'junho',
    'julho',
    'agosto',
    'setembro',
    'outubro',
    'novembro',
    'dezembro',
  ];

  const monthIndex = Number(match[2]) - 1;
  const month = monthNames[monthIndex] ?? value;

  return `${month} ${match[1]}`;
};

const mergeById = <T extends { id: string }>(current: T[], incoming: T[]): T[] => {
  const merged = new Map(current.map((item) => [item.id, item]));
  incoming.forEach((item) => merged.set(item.id, item));

  return Array.from(merged.values());
};

export function BankStatementReconciliationDialog({
  open,
  statement,
  centrosCusto,
  assistedContext,
  assistedSuggestion,
  buildRouteUrl,
  buildJsonHeaders,
  onCompleted,
  onOpenChange,
}: BankStatementReconciliationDialogProps) {
  const [searchTerm, setSearchTerm] = useState('');
  const [openInvoices, setOpenInvoices] = useState<OpenInvoiceListItem[]>([]);
  const [openMovements, setOpenMovements] = useState<OpenMovementListItem[]>([]);
  const [invoiceAllocations, setInvoiceAllocations] = useState<Record<string, string>>({});
  const [movementAllocations, setMovementAllocations] = useState<Record<string, string>>({});
  const [movementCostCenters, setMovementCostCenters] = useState<Record<string, string>>({});
  const [createCredit, setCreateCredit] = useState(false);
  const [creditTarget, setCreditTarget] = useState('');
  const [notes, setNotes] = useState('');
  const [loadingInvoices, setLoadingInvoices] = useState(false);
  const [loadingMovements, setLoadingMovements] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [invoiceTotal, setInvoiceTotal] = useState(0);
  const [movementTotal, setMovementTotal] = useState(0);
  const [invoiceSearchResultIds, setInvoiceSearchResultIds] = useState<string[]>([]);

  useEffect(() => {
    if (!open || !statement) {
      return;
    }

    setSearchTerm('');
    setOpenInvoices([]);
    setOpenMovements([]);
    setInvoiceAllocations({});
    setMovementAllocations({});
    setMovementCostCenters({});
    setCreateCredit(false);
    setCreditTarget('');
    setNotes('');
    setInvoiceSearchResultIds([]);

    if (assistedContext) {
      const seededInvoices = Array.isArray(assistedContext.eligible_invoices)
        ? assistedContext.eligible_invoices
        : [];
      const seededMovements = Array.isArray(assistedContext.eligible_movements)
        ? assistedContext.eligible_movements
        : [];

      setOpenInvoices(seededInvoices);
      setOpenMovements(seededMovements);
      setInvoiceTotal(seededInvoices.length);
      setMovementTotal(seededMovements.length);

      const seededInvoiceAllocations = Object.fromEntries(
        (assistedContext.default_allocations?.invoices || []).map((allocation) => [
          allocation.invoice_id,
          Number(allocation.amount || 0).toFixed(2),
        ]),
      );
      setInvoiceAllocations(seededInvoiceAllocations);

      const seededMovementAllocations = Object.fromEntries(
        (assistedContext.default_allocations?.movements || []).map((allocation) => [
          allocation.movement_id,
          Number(allocation.amount || 0).toFixed(2),
        ]),
      );
      setMovementAllocations(seededMovementAllocations);

      const seededCostCenters = Object.fromEntries(
        (assistedContext.default_allocations?.movements || [])
          .filter((allocation) => allocation.centro_custo_id)
          .map((allocation) => [allocation.movement_id, allocation.centro_custo_id as string]),
      );
      setMovementCostCenters((current) => ({ ...current, ...seededCostCenters }));

      const hasDefaultCredit = Number(assistedContext.default_allocations?.credit_amount || 0) > 0.009;
      setCreateCredit(hasDefaultCredit);
      if (assistedContext.credit_target_type) {
        const contextTargetId = assistedContext.credit_target_type === 'user'
          ? assistedContext.matched_user_id
          : assistedContext.matched_family_id;
        if (contextTargetId) {
          setCreditTarget(`${assistedContext.credit_target_type}:${contextTargetId}`);
        }
      }
    }
  }, [open, statement, assistedContext]);

  useEffect(() => {
    if (!open || !statement) {
      return;
    }

    const timeout = window.setTimeout(() => {
      if (assistedContext) {
        void Promise.all([loadOpenInvoices(searchTerm), loadOpenMovements(searchTerm)]);
        return;
      }

      void Promise.all([loadOpenInvoices(searchTerm), loadOpenMovements(searchTerm)]);
    }, 300);

    return () => window.clearTimeout(timeout);
  }, [open, statement, searchTerm, assistedContext]);

  const statementAvailableAmount = statement
    ? Math.abs(toNumber(statement.valor_por_conciliar, Math.abs(toNumber(statement.valor))))
    : 0;
  const statementTotalAmount = statement ? Math.abs(toNumber(statement.valor)) : 0;
  const invoiceAllocatedTotal = useMemo(
    () => Object.values(invoiceAllocations).reduce((sum, value) => sum + toNumber(value, 0), 0),
    [invoiceAllocations],
  );
  const movementAllocatedTotal = useMemo(
    () => Object.values(movementAllocations).reduce((sum, value) => sum + toNumber(value, 0), 0),
    [movementAllocations],
  );
  const allocatedTotal = invoiceAllocatedTotal + movementAllocatedTotal;
  const remainingAmount = Math.max(statementAvailableAmount - allocatedTotal, 0);
  const status = getStatementStatus(statement);
  const visibleInvoiceCount = openInvoices.length;
  const visibleMovementCount = openMovements.length;
  const hasMoreInvoices = !assistedContext && invoiceTotal > visibleInvoiceCount;
  const hasMoreMovements = movementTotal > visibleMovementCount;

  const invoiceMemberGroups = useMemo(() => {
    const groups = new Map<string, {
      userId: string;
      userName: string;
      familyName?: string | null;
      invoices: OpenInvoiceListItem[];
    }>();

    openInvoices.forEach((invoice) => {
      const existing = groups.get(invoice.user_id) ?? {
        userId: invoice.user_id,
        userName: invoice.user_name || 'Membro',
        familyName: invoice.family_name,
        invoices: [],
      };
      existing.invoices.push(invoice);
      groups.set(invoice.user_id, existing);
    });

    return Array.from(groups.values()).sort((left, right) => left.userName.localeCompare(right.userName));
  }, [openInvoices]);

  const selectedInvoiceMemberGroups = useMemo(
    () => invoiceMemberGroups.filter((group) => group.invoices.some(
      (invoice) => toNumber(invoiceAllocations[invoice.id], 0) > 0.009,
    )),
    [invoiceAllocations, invoiceMemberGroups],
  );

  const invoiceSearchResultMemberGroups = useMemo(() => {
    const resultIds = new Set(invoiceSearchResultIds);

    return invoiceMemberGroups.filter((group) => group.invoices.some((invoice) => resultIds.has(invoice.id)));
  }, [invoiceMemberGroups, invoiceSearchResultIds]);

  const creditTargets = useMemo<CreditTarget[]>(() => {
    const mapped = new Map<string, CreditTarget>();

    [...openInvoices, ...openMovements].forEach((item) => {
      if (item.user_id && item.user_name) {
        mapped.set(`user:${item.user_id}`, {
          key: `user:${item.user_id}`,
          kind: 'user',
          id: item.user_id,
          label: item.user_name,
        });
      }

      if (item.family_id && item.family_name) {
        mapped.set(`family:${item.family_id}`, {
          key: `family:${item.family_id}`,
          kind: 'family',
          id: item.family_id,
          label: item.family_name,
        });
      }
    });

    return Array.from(mapped.values()).sort((left, right) => left.label.localeCompare(right.label));
  }, [openInvoices, openMovements]);

  const loadOpenInvoices = async (search: string) => {
    if (!statement) return;

    setLoadingInvoices(true);

    try {
      const response = await fetch(buildRouteUrl('financeiro.invoices.open', undefined, {
        per_page: '25',
        search: search.trim(),
      }), {
        method: 'GET',
        headers: {
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
      });

      if (!response.ok) {
        throw new Error('Erro ao carregar faturas em aberto');
      }

      const payload = await response.json();
      const invoices = Array.isArray(payload?.data) ? payload.data : [];
      setInvoiceSearchResultIds(invoices.map((invoice: OpenInvoiceListItem) => invoice.id));
      setOpenInvoices((current) => assistedContext ? mergeById(current, invoices) : invoices);
      setInvoiceTotal(toNumber(payload?.total, 0));
    } catch (error) {
      const message = error instanceof Error ? error.message : 'Erro ao carregar faturas em aberto';
      toast.error(message);
    } finally {
      setLoadingInvoices(false);
    }
  };

  const addInvoiceMember = (userId: string) => {
    const group = invoiceMemberGroups.find((candidate) => candidate.userId === userId);
    if (!group) return;

    setInvoiceAllocations((current) => {
      const next = { ...current };
      const currentInvoiceTotal = Object.values(current)
        .reduce((sum, value) => sum + toNumber(value, 0), 0);
      let available = Math.max(statementAvailableAmount - movementAllocatedTotal - currentInvoiceTotal, 0);

      group.invoices.forEach((invoice) => {
        if (available <= 0.009 || toNumber(next[invoice.id], 0) > 0.009) return;

        const amount = Math.min(toNumber(invoice.valor_em_aberto, 0), available);
        if (amount <= 0.009) return;

        next[invoice.id] = amount.toFixed(2);
        available = Math.max(available - amount, 0);
      });

      return next;
    });
  };

  const removeInvoiceMember = (userId: string) => {
    const invoiceIds = new Set(
      invoiceMemberGroups
        .find((candidate) => candidate.userId === userId)
        ?.invoices.map((invoice) => invoice.id) ?? [],
    );

    setInvoiceAllocations((current) => Object.fromEntries(
      Object.entries(current).filter(([invoiceId]) => !invoiceIds.has(invoiceId)),
    ));
  };

  const loadOpenMovements = async (search: string) => {
    if (!statement) return;

    setLoadingMovements(true);

    try {
      const response = await fetch(buildRouteUrl('financeiro.movements.open', undefined, {
        per_page: '25',
        search: search.trim(),
      }), {
        method: 'GET',
        headers: {
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
      });

      if (!response.ok) {
        throw new Error('Erro ao carregar movimentos em aberto');
      }

      const payload = await response.json();
      const movements = Array.isArray(payload?.data) ? payload.data : [];
      setOpenMovements((current) => assistedContext ? mergeById(current, movements) : movements);
      setMovementCostCenters((current) => {
        const next = { ...current };
        movements.forEach((movement: OpenMovementListItem) => {
          if (!next[movement.id] && movement.default_centro_custo_id) {
            next[movement.id] = movement.default_centro_custo_id;
          }
        });
        return next;
      });
      setMovementTotal(toNumber(payload?.total, 0));
    } catch (error) {
      const message = error instanceof Error ? error.message : 'Erro ao carregar movimentos em aberto';
      toast.error(message);
    } finally {
      setLoadingMovements(false);
    }
  };

  const handleSubmit = async () => {
    if (!statement) {
      return;
    }

    const invoices = openInvoices
      .map((invoice) => ({
        invoice_id: invoice.id,
        amount: toNumber(invoiceAllocations[invoice.id], 0),
      }))
      .filter((allocation) => allocation.amount > 0);

    const movements = openMovements
      .map((movement) => ({
        movement_id: movement.id,
        amount: toNumber(movementAllocations[movement.id], 0),
        centro_custo_id: movementCostCenters[movement.id] || movement.default_centro_custo_id || undefined,
      }))
      .filter((allocation) => allocation.amount > 0);

    if (invoices.length === 0 && movements.length === 0 && !(createCredit && creditTarget && remainingAmount > 0.009)) {
      toast.error('Indique uma alocacao manual ou um destino explicito para o credito.');
      return;
    }

    if (allocatedTotal - statementAvailableAmount > 0.009) {
      toast.error('O total alocado nao pode exceder o valor disponivel da linha bancaria.');
      return;
    }

    for (const invoice of invoices) {
      const source = openInvoices.find((item) => item.id === invoice.invoice_id);
      if (source && invoice.amount - toNumber(source.valor_em_aberto, 0) > 0.009) {
        toast.error('Uma das alocacoes de fatura excede o valor em aberto.');
        return;
      }
    }

    for (const movement of movements) {
      const source = openMovements.find((item) => item.id === movement.movement_id);
      if (source && movement.amount - toNumber(source.valor_em_aberto, 0) > 0.009) {
        toast.error('Uma das alocacoes de movimento excede o valor em aberto.');
        return;
      }

      if (source?.requires_centro_custo && !movement.centro_custo_id) {
        toast.error('Existe um movimento sem centro de custo. Preencha essa linha antes de conciliar.');
        return;
      }
    }

    if (createCredit && remainingAmount > 0.009 && !creditTarget) {
      toast.error('Escolha explicitamente o utilizador ou a familia do credito.');
      return;
    }

    const resolvedCreditTarget = creditTargets.find((candidate) => candidate.key === creditTarget) ?? null;

    if (assistedSuggestion) {
      const confirmation = window.confirm(
        `Confirmar alocacao assistida desta linha bancaria?\n\nValor alocado: ${formatCurrency(allocatedTotal)}\nValor por alocar: ${formatCurrency(remainingAmount)}`
      );

      if (!confirmation) {
        return;
      }
    }

    setSubmitting(true);

    try {
      const submitRoute = assistedSuggestion
        ? buildRouteUrl('financeiro.bank-reconciliation-suggestions.confirm', assistedSuggestion.id)
        : buildRouteUrl('financeiro.bank-statements.allocate', statement.id);

      const response = await fetch(submitRoute, {
        method: 'POST',
        headers: buildJsonHeaders(),
        credentials: 'same-origin',
        body: JSON.stringify({
          invoices,
          movements,
          create_credit: createCredit && remainingAmount > 0.009,
          credit_user_id: resolvedCreditTarget?.kind === 'user' ? resolvedCreditTarget.id : undefined,
          credit_family_id: resolvedCreditTarget?.kind === 'family' ? resolvedCreditTarget.id : undefined,
          notes: notes || undefined,
        }),
      });

      if (!response.ok) {
        const payload = await response.json().catch(() => null);
        const message = payload?.errors?.allocations?.[0]
          || payload?.errors?.movements?.[0]
          || payload?.errors?.create_credit?.[0]
          || Object.values(payload?.errors || {}).flat().find((value) => typeof value === 'string')
          || payload?.message
          || 'Erro ao conciliar manualmente a linha bancaria';

        throw new Error(message);
      }

      const payload = await response.json();

      if ((payload?.summary?.new_fiscal_requests || 0) > 0) {
        toast.success(assistedSuggestion
          ? 'Sugestao confirmada com alocacao assistida. Foram criados pedidos fiscais para as faturas liquidadas.'
          : 'Conciliacao manual concluida. Foram criados pedidos fiscais para as faturas liquidadas.');
      } else if (payload?.summary?.created_credit) {
        toast.success(assistedSuggestion
          ? 'Sugestao confirmada com alocacao assistida e credito associado.'
          : 'Conciliacao manual concluida com credito associado.');
      } else if (payload?.summary?.bank_statement_partial) {
        toast.success(assistedSuggestion
          ? 'Sugestao confirmada com alocacao assistida. A linha bancaria ficou parcial.'
          : 'Conciliacao manual registada. A linha bancaria ficou parcial.');
      } else {
        toast.success(assistedSuggestion
          ? 'Sugestao confirmada com alocacao assistida.'
          : 'Conciliacao manual registada com sucesso.');
      }

      onCompleted(statement.id);
      onOpenChange(false);
    } catch (error) {
      const message = error instanceof Error ? error.message : 'Erro ao conciliar manualmente a linha bancaria';
      toast.error(message);
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="w-[calc(100vw-2rem)] min-w-0 max-w-[96vw] xl:max-w-7xl 2xl:max-w-[1500px] max-h-[92vh] overflow-x-hidden overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{assistedSuggestion ? 'Editar sugestao de conciliacao' : 'Conciliacao Manual'}</DialogTitle>
          <DialogDescription>
            {assistedSuggestion
              ? 'Adicione ou retire membros da sugestao e ajuste os valores antes de confirmar a conciliacao.'
              : 'Use um unico fluxo para conciliar faturas abertas, movimentos pendentes e, se existir excedente, criar credito em conta corrente.'}
          </DialogDescription>
        </DialogHeader>

        {statement ? (
          <div className="min-w-0 space-y-4">
            <Card className="p-4 bg-muted/40">
              <div className="grid gap-3 md:grid-cols-3 xl:grid-cols-6 text-sm">
                <div>
                  <div className="text-xs uppercase tracking-wide text-muted-foreground">Data</div>
                  <div className="mt-1 font-medium">{format(new Date(statement.data_movimento), 'dd/MM/yyyy')}</div>
                </div>
                <div className="xl:col-span-2">
                  <div className="text-xs uppercase tracking-wide text-muted-foreground">Descricao</div>
                  <div className="mt-1 font-medium break-words">{statement.descricao}</div>
                </div>
                <div>
                  <div className="text-xs uppercase tracking-wide text-muted-foreground">Total / disponivel</div>
                  <div className="mt-1 font-medium">{formatCurrency(statementTotalAmount)} / {formatCurrency(statementAvailableAmount)}</div>
                </div>
                <div>
                  <div className="text-xs uppercase tracking-wide text-muted-foreground">Total alocado</div>
                  <div className="mt-1 font-medium">{formatCurrency(allocatedTotal)}</div>
                </div>
                <div>
                  <div className="text-xs uppercase tracking-wide text-muted-foreground">Diferenca / restante</div>
                  <div className={`mt-1 font-semibold ${remainingAmount > 0.009 ? 'text-amber-600' : 'text-emerald-600'}`}>
                    {formatCurrency(remainingAmount)}
                  </div>
                </div>
              </div>

              <div className="mt-3 flex items-center gap-2">
                <span className="text-xs uppercase tracking-wide text-muted-foreground">Estado</span>
                <Badge variant="outline">
                  {status === 'reconciled' ? 'Conciliado' : status === 'partial' ? 'Parcial' : 'Por conciliar'}
                </Badge>
              </div>
            </Card>

            <div className="space-y-2">
              <Label>Pesquisa</Label>
              <Input
                value={searchTerm}
                onChange={(event) => setSearchTerm(event.target.value)}
                placeholder="Pesquisar por nome, NIF, numero de socio ou familia"
              />
              <div className="text-xs text-muted-foreground">
                {assistedContext
                  ? 'Escreva pelo menos 2 caracteres para procurar qualquer membro por nome, NIF, numero de socio ou familia.'
                  : 'Pesquisa opcional com debounce e resultados paginados. Sem filtro, o dialogo carrega ate 25 faturas e 25 movimentos em aberto.'}
              </div>
            </div>

            {assistedContext ? (
              <Card className="space-y-4 p-4">
                <div>
                  <h3 className="font-semibold">Membros incluidos na conciliacao</h3>
                  <p className="text-xs text-muted-foreground">
                    Retirar um membro elimina todas as alocacoes provisórias das respetivas faturas. Nada e gravado antes da confirmacao.
                  </p>
                </div>

                {selectedInvoiceMemberGroups.length === 0 ? (
                  <div className="rounded-md border border-dashed p-3 text-sm text-muted-foreground">
                    Nenhum membro esta atualmente incluido.
                  </div>
                ) : (
                  <div className="space-y-2">
                    {selectedInvoiceMemberGroups.map((group) => {
                      const memberAmount = group.invoices.reduce(
                        (sum, invoice) => sum + toNumber(invoiceAllocations[invoice.id], 0),
                        0,
                      );

                      return (
                        <div key={group.userId} className="flex flex-col gap-2 rounded-md border p-3 sm:flex-row sm:items-center sm:justify-between">
                          <div>
                            <div className="font-medium">{group.userName}</div>
                            <div className="text-xs text-muted-foreground">
                              {group.familyName ? `${group.familyName} · ` : ''}{formatCurrency(memberAmount)} associado
                            </div>
                          </div>
                          <Button type="button" variant="outline" size="sm" onClick={() => removeInvoiceMember(group.userId)}>
                            Retirar membro
                          </Button>
                        </div>
                      );
                    })}
                  </div>
                )}

                {searchTerm.trim().length >= 2 ? (
                  <div className="space-y-2 border-t pt-4">
                    <div className="text-sm font-medium">Resultados para adicionar</div>
                    {loadingInvoices ? (
                      <div className="text-sm text-muted-foreground">A procurar membros...</div>
                    ) : invoiceSearchResultMemberGroups.length === 0 ? (
                      <div className="text-sm text-muted-foreground">Nenhum membro com dividas em aberto encontrado.</div>
                    ) : (
                      invoiceSearchResultMemberGroups.map((group) => {
                        const isSelected = selectedInvoiceMemberGroups.some((selected) => selected.userId === group.userId);
                        const openAmount = group.invoices.reduce(
                          (sum, invoice) => sum + toNumber(invoice.valor_em_aberto, 0),
                          0,
                        );

                        return (
                          <div key={group.userId} className="flex flex-col gap-2 rounded-md border p-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                              <div className="font-medium">{group.userName}</div>
                              <div className="text-xs text-muted-foreground">
                                {group.familyName ? `${group.familyName} · ` : ''}{formatCurrency(openAmount)} em aberto
                              </div>
                            </div>
                            <Button
                              type="button"
                              size="sm"
                              variant={isSelected ? 'outline' : 'default'}
                              disabled={isSelected || remainingAmount <= 0.009}
                              onClick={() => addInvoiceMember(group.userId)}
                            >
                              {isSelected ? 'Ja incluido' : 'Adicionar membro'}
                            </Button>
                          </div>
                        );
                      })
                    )}
                  </div>
                ) : null}
              </Card>
            ) : null}

            <div className="space-y-4">
              <Card className="min-w-0 p-4 space-y-3">
                <div className="flex items-center justify-between gap-3">
                  <div>
                    <h3 className="font-semibold">
                      {assistedContext
                        ? `Mensalidades/Faturas em aberto ate ${formatReferenceMonthLabel(assistedContext.reference_month)}`
                        : 'Mensalidades/Faturas em aberto'}
                    </h3>
                    <p className="text-xs text-muted-foreground">
                      {assistedContext
                        ? `${visibleInvoiceCount} fatura(s) carregada(s) para edicao`
                        : `${visibleInvoiceCount} de ${invoiceTotal} resultado(s) carregados`}
                    </p>
                  </div>
                  <Badge variant="outline">Valor por alocar controlado</Badge>
                </div>

                {hasMoreInvoices ? (
                  <div className="rounded-md border border-dashed px-3 py-2 text-xs text-muted-foreground">
                    Existem mais faturas compatíveis no backend. Refine a pesquisa para reduzir a lista antes de conciliar.
                  </div>
                ) : null}

                {loadingInvoices ? (
                  <div className="py-8 text-center text-sm text-muted-foreground">A carregar faturas em aberto...</div>
                ) : openInvoices.length === 0 ? (
                  <div className="py-8 text-center text-sm text-muted-foreground">Nao foram encontradas faturas em aberto para esta pesquisa.</div>
                ) : (
                  <div className="w-full min-w-0 max-h-[420px] overflow-y-auto overflow-x-hidden rounded-lg border">
                    <Table responsive className="text-sm">
                      <TableHeader className="bg-muted/50 text-xs uppercase tracking-wide text-muted-foreground">
                        <TableRow>
                          <TableHead className="px-3 py-2 text-left font-medium">Utilizador</TableHead>
                          <TableHead className="px-3 py-2 text-left font-medium">Familia</TableHead>
                          <TableHead className="px-3 py-2 text-left font-medium">Mes / Periodo</TableHead>
                          <TableHead className="px-3 py-2 text-left font-medium">Vencimento</TableHead>
                          <TableHead className="px-3 py-2 text-left font-medium">Centro de custo</TableHead>
                          <TableHead className="px-3 py-2 text-right font-medium">Valor total</TableHead>
                          <TableHead className="px-3 py-2 text-right font-medium">Valor pago</TableHead>
                          <TableHead className="px-3 py-2 text-right font-medium">Valor em aberto</TableHead>
                          <TableHead className="px-3 py-2 text-left font-medium">Valor a alocar</TableHead>
                        </TableRow>
                      </TableHeader>
                      <TableBody>
                        {openInvoices.map((invoice) => (
                          <TableRow key={invoice.id} className="border-t align-top">
                            <TableCell label="Utilizador" className="px-3 py-3">
                              <div className="font-medium">{invoice.user_name || 'Utilizador'}</div>
                              <div className="text-xs text-muted-foreground">{invoice.tipo || 'Fatura'}</div>
                            </TableCell>
                            <TableCell label="Familia" className="px-3 py-3 text-muted-foreground">{invoice.family_name || '-'}</TableCell>
                            <TableCell label="Mes / Periodo" className="px-3 py-3 text-muted-foreground">{invoice.mes || formatDateLabel(invoice.data_fatura)}</TableCell>
                            <TableCell label="Vencimento" className="px-3 py-3 text-muted-foreground">{formatDateLabel(invoice.vencimento)}</TableCell>
                            <TableCell label="Centro de custo" className="px-3 py-3 text-muted-foreground">{invoice.centro_custo_name || '-'}</TableCell>
                            <TableCell label="Valor total" className="px-3 py-3 text-right font-medium">{formatCurrency(toNumber(invoice.valor_total, 0))}</TableCell>
                            <TableCell label="Valor pago" className="px-3 py-3 text-right text-muted-foreground">{formatCurrency(toNumber(invoice.valor_pago, 0))}</TableCell>
                            <TableCell label="Valor em aberto" className="px-3 py-3 text-right">
                              <Badge variant="outline">{formatCurrency(toNumber(invoice.valor_em_aberto, 0))}</Badge>
                            </TableCell>
                            <TableCell label="Valor a alocar" className="px-3 py-3 min-w-0">
                              <div className="space-y-1">
                                <Label className="text-xs">Valor a alocar</Label>
                                <Input
                                  type="number"
                                  min="0"
                                  step="0.01"
                                  max={toNumber(invoice.valor_em_aberto, 0).toFixed(2)}
                                  value={invoiceAllocations[invoice.id] ?? ''}
                                  onChange={(event) => setInvoiceAllocations((current) => ({ ...current, [invoice.id]: event.target.value }))}
                                />
                              </div>
                            </TableCell>
                          </TableRow>
                        ))}
                      </TableBody>
                    </Table>
                  </div>
                )}
              </Card>

              <Card className="min-w-0 p-4 space-y-3">
                <div className="flex items-center justify-between gap-3">
                  <div>
                    <h3 className="font-semibold">Movimentos financeiros em aberto</h3>
                    <p className="text-xs text-muted-foreground">
                      {visibleMovementCount} de {movementTotal} resultado(s) carregados
                    </p>
                  </div>
                  <Badge variant="outline">Fluxo canonico</Badge>
                </div>

                {hasMoreMovements ? (
                  <div className="rounded-md border border-dashed px-3 py-2 text-xs text-muted-foreground">
                    Existem mais movimentos compatíveis no backend. Refine a pesquisa para trabalhar apenas com o subconjunto certo.
                  </div>
                ) : null}

                {loadingMovements ? (
                  <div className="py-8 text-center text-sm text-muted-foreground">A carregar movimentos em aberto...</div>
                ) : openMovements.length === 0 ? (
                  <div className="py-8 text-center text-sm text-muted-foreground">Nao foram encontrados movimentos em aberto para esta pesquisa.</div>
                ) : (
                  <div className="w-full min-w-0 max-h-[420px] overflow-y-auto overflow-x-hidden rounded-lg border">
                    <Table responsive className="text-sm">
                      <TableHeader className="bg-muted/50 text-xs uppercase tracking-wide text-muted-foreground">
                        <TableRow>
                          <TableHead className="px-3 py-2 text-left font-medium">Descricao</TableHead>
                          <TableHead className="px-3 py-2 text-left font-medium">Utilizador / Familia</TableHead>
                          <TableHead className="px-3 py-2 text-left font-medium">Tipo</TableHead>
                          <TableHead className="px-3 py-2 text-left font-medium">Data</TableHead>
                          <TableHead className="px-3 py-2 text-left font-medium">Centro de custo</TableHead>
                          <TableHead className="px-3 py-2 text-right font-medium">Valor total</TableHead>
                          <TableHead className="px-3 py-2 text-right font-medium">Valor pago</TableHead>
                          <TableHead className="px-3 py-2 text-right font-medium">Valor em aberto</TableHead>
                          <TableHead className="px-3 py-2 text-left font-medium">Valor a alocar</TableHead>
                        </TableRow>
                      </TableHeader>
                      <TableBody>
                        {openMovements.map((movement) => {
                          const resolvedCostCenterId = movementCostCenters[movement.id] || movement.default_centro_custo_id || '';

                          return (
                            <TableRow key={movement.id} className="border-t align-top">
                              <TableCell label="Descricao" className="px-3 py-3">
                                <div className="font-medium break-words">{movement.descricao}</div>
                                <div className="text-xs text-muted-foreground">{movement.classificacao}</div>
                              </TableCell>
                              <TableCell label="Utilizador / Familia" className="px-3 py-3 text-muted-foreground">
                                {[movement.user_name, movement.family_name].filter(Boolean).join(' · ') || '-'}
                              </TableCell>
                              <TableCell label="Tipo" className="px-3 py-3 text-muted-foreground">{movement.tipo || '-'}</TableCell>
                              <TableCell label="Data" className="px-3 py-3 text-muted-foreground">{formatDateLabel(movement.data_emissao || movement.data_vencimento)}</TableCell>
                              <TableCell label="Centro de custo" className="px-3 py-3 min-w-0">
                                {movement.requires_centro_custo ? (
                                  <div className="space-y-1">
                                    <Label className="text-xs">Centro de custo obrigatorio</Label>
                                    <Select
                                      value={resolvedCostCenterId}
                                      onValueChange={(value) => setMovementCostCenters((current) => ({ ...current, [movement.id]: value }))}
                                    >
                                      <SelectTrigger>
                                        <SelectValue placeholder="Selecionar centro de custo" />
                                      </SelectTrigger>
                                      <SelectContent>
                                        {centrosCusto.filter((item) => item.ativo).map((centroCusto) => (
                                          <SelectItem key={centroCusto.id} value={centroCusto.id}>
                                            {centroCusto.nome}
                                          </SelectItem>
                                        ))}
                                      </SelectContent>
                                    </Select>
                                  </div>
                                ) : (
                                  <span className="text-muted-foreground">{movement.centro_custo_name || '-'}</span>
                                )}
                              </TableCell>
                              <TableCell label="Valor total" className="px-3 py-3 text-right font-medium">{formatCurrency(toNumber(movement.valor_total, 0))}</TableCell>
                              <TableCell label="Valor pago" className="px-3 py-3 text-right text-muted-foreground">{formatCurrency(toNumber(movement.valor_pago, 0))}</TableCell>
                              <TableCell label="Valor em aberto" className="px-3 py-3 text-right">
                                <Badge variant="outline">{formatCurrency(toNumber(movement.valor_em_aberto, 0))}</Badge>
                              </TableCell>
                              <TableCell label="Valor a alocar" className="px-3 py-3 min-w-0">
                                <div className="space-y-1">
                                  <Label className="text-xs">Valor a alocar</Label>
                                  <Input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    max={toNumber(movement.valor_em_aberto, 0).toFixed(2)}
                                    value={movementAllocations[movement.id] ?? ''}
                                    onChange={(event) => setMovementAllocations((current) => ({ ...current, [movement.id]: event.target.value }))}
                                  />
                                </div>
                              </TableCell>
                            </TableRow>
                          );
                        })}
                      </TableBody>
                    </Table>
                  </div>
                )}
              </Card>
            </div>

            <Card className="p-4 space-y-4">
              <div className="flex items-start gap-3">
                <Checkbox
                  id="bank-statement-create-credit"
                  checked={createCredit}
                  onCheckedChange={(checked) => setCreateCredit(checked === true)}
                />
                <div className="space-y-1">
                  <Label htmlFor="bank-statement-create-credit">Credito em conta corrente</Label>
                  <p className="text-xs text-muted-foreground">
                    Se a soma alocada for inferior ao valor disponivel, o excedente pode ficar associado a um utilizador ou familia escolhido explicitamente.
                  </p>
                </div>
              </div>

              {createCredit && remainingAmount > 0.009 ? (
                <div className="space-y-2">
                  <Label>Destino do credito</Label>
                  <Select value={creditTarget} onValueChange={setCreditTarget}>
                    <SelectTrigger>
                      <SelectValue placeholder="Selecionar utilizador ou familia" />
                    </SelectTrigger>
                    <SelectContent>
                      {creditTargets.map((target) => (
                        <SelectItem key={target.key} value={target.key}>
                          {target.kind === 'user' ? `Utilizador: ${target.label}` : `Familia: ${target.label}`}
                        </SelectItem>
                      ))}
                    </SelectContent>
                  </Select>
                </div>
              ) : null}

              <div className="grid gap-3 md:grid-cols-3 text-sm">
                <div>
                  <div className="text-xs uppercase tracking-wide text-muted-foreground">Valor alocado</div>
                  <div className="mt-1 font-semibold">{formatCurrency(allocatedTotal)}</div>
                </div>
                <div>
                  <div className="text-xs uppercase tracking-wide text-muted-foreground">Valor por alocar</div>
                  <div className={`mt-1 font-semibold ${remainingAmount > 0.009 ? 'text-amber-600' : 'text-emerald-600'}`}>
                    {formatCurrency(remainingAmount)}
                  </div>
                </div>
                <div>
                  <div className="text-xs uppercase tracking-wide text-muted-foreground">Estado previsto</div>
                  <div className="mt-1 font-semibold">
                    {remainingAmount <= 0.009 || (createCredit && creditTarget) ? 'conciliado' : allocatedTotal > 0 ? 'parcial' : 'por conciliar'}
                  </div>
                </div>
              </div>

              <div className="space-y-2">
                <Label>Observacoes</Label>
                <Textarea
                  rows={3}
                  value={notes}
                  onChange={(event) => setNotes(event.target.value)}
                  placeholder="Observacoes internas da conciliacao manual"
                />
              </div>
            </Card>

            <DialogFooter className="sticky bottom-0 z-10 gap-2 border-t bg-background py-3 sm:justify-end">
              <Button variant="outline" onClick={() => onOpenChange(false)} disabled={submitting}>
                Cancelar
              </Button>
              <Button onClick={() => void handleSubmit()} disabled={submitting}>
                {assistedSuggestion ? 'Confirmar alocacao assistida' : 'Conciliar'}
              </Button>
            </DialogFooter>
          </div>
        ) : null}
      </DialogContent>
    </Dialog>
  );
}
