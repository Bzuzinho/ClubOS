import { matchesPeriod, useFinancePeriod, lisbonToday } from './FinancePeriod';
import { FormEvent, useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Card } from '@/Components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Textarea } from '@/Components/ui/textarea';
import {
  ArrowsClockwise,
  CheckCircle,
  ClockCounterClockwise,
  Eye,
  FileText,
  XCircle,
} from '@phosphor-icons/react';
import { format, isBefore, parseISO, startOfDay, subDays } from 'date-fns';
import { pt } from 'date-fns/locale';
import { toast } from 'sonner';
import type {
  FiscalDocumentRequest,
  FiscalDocumentRequestDocumentType,
  FiscalDocumentRequestPriority,
  FiscalDocumentRequestStatus,
} from './types';

type CreditReview = {
  paid_cents: number;
  allocated_cents: number;
  credit_cents: number;
  documents: { customer: string; nif: string; amount_cents: number; description: string }[];
  token: string;
};

type PaymentReceiptPlan = {
  request_id: string;
  approval_eligible: boolean;
  approval_token: string | null;
  approval_current: boolean;
  issue_enabled: boolean;
  issue_reapproval_required: boolean;
  issue_state: 'running' | 'retrying' | 'archive_pending' | 'needs_review' | 'completed' | null;
  customer: { name: string; tax_number: string } | null;
  total_received_cents: number;
  lines_total_cents: number;
  lines: { description: string; amount_cents: number; requested_article: string | null; classification_needs_confirmation: boolean }[];
  issues: string[];
};

const PAYMENT_PLAN_ISSUES: Record<string, string> = {
  payment_distribution_mismatch: 'A distribuição não corresponde ao valor recebido.',
  payment_evidence_needs_review: 'Confirmar o extrato ou comprovativo.',
  payment_reversed: 'O pagamento tem uma reversão.',
  undistributed_amount: 'Existe valor por distribuir.',
  already_documented_obligation: 'Uma obrigação já tem documento fiscal.',
  fiscal_request_missing_or_ambiguous: 'Existem obrigações sem pedido fiscal inequívoco.',
  obligation_allocation_needs_review: 'Conferir valor e associação da obrigação.',
  fiscal_classification_needs_confirmation: 'Confirmar a classificação contabilística dos artigos assinalados.',
  fiscal_recipient_or_document_needs_review: 'Confirmar destinatário fiscal e tipo de documento.',
};

type Filters = {
  status: string;
  documentType: string;
  provider: string;
  search: string;
};

type PaginationMeta = {
  currentPage: number;
  lastPage: number;
  total: number;
  perPage: number;
};

type FiscalDocumentsTabProps = {
  fiscalRequests: FiscalDocumentRequest[];
  focusedRequestId?: string;
  focusedRequest?: FiscalDocumentRequest | null;
};

const STATUS_LABELS: Record<FiscalDocumentRequestStatus, string> = {
  pending: 'Por tratar',
  in_progress: 'Em tratamento',
  issued: 'Recibo emitido',
  error_data: 'Erro de dados',
  cancelled: 'Cancelado/anulado',
  not_applicable: 'Nao aplicavel',
  api_error: 'Erro API',
};

const STATUS_BADGE_CLASSNAMES: Record<FiscalDocumentRequestStatus, string> = {
  pending: 'border-amber-200 bg-amber-50 text-amber-700',
  in_progress: 'border-sky-200 bg-sky-50 text-sky-700',
  issued: 'border-emerald-200 bg-emerald-50 text-emerald-700',
  error_data: 'border-rose-200 bg-rose-50 text-rose-700',
  cancelled: 'border-slate-200 bg-slate-100 text-slate-700',
  not_applicable: 'border-stone-200 bg-stone-100 text-stone-700',
  api_error: 'border-orange-200 bg-orange-50 text-orange-700',
};

const PRIORITY_LABELS: Record<FiscalDocumentRequestPriority, string> = {
  low: 'Baixa',
  normal: 'Normal',
  high: 'Alta',
  urgent: 'Urgente',
};

const PRIORITY_BADGE_CLASSNAMES: Record<FiscalDocumentRequestPriority, string> = {
  low: 'border-slate-200 bg-slate-100 text-slate-700',
  normal: 'border-sky-200 bg-sky-50 text-sky-700',
  high: 'border-amber-200 bg-amber-50 text-amber-700',
  urgent: 'border-rose-200 bg-rose-50 text-rose-700',
};

const DOCUMENT_TYPE_LABELS: Record<FiscalDocumentRequestDocumentType, string> = {
  invoice: 'Fatura',
  receipt: 'Recibo',
  invoice_receipt: 'Fatura-recibo',
  credit_note: 'Nota de credito',
  other: 'Outro',
};

const DEFAULT_FILTERS: Filters = {
  status: 'all',
  documentType: 'all',
  provider: 'all',
  search: '',
};

const DEFAULT_PAGINATION: PaginationMeta = {
  currentPage: 1,
  lastPage: 1,
  total: 0,
  perPage: 25,
};

function getCsrfToken() {
  const token = document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null;
  return token?.content || '';
}

function formatDate(value?: string | null, includeTime = false) {
  if (!value) return '—';

  const parsed = parseISO(value);
  if (Number.isNaN(parsed.getTime())) return value;

  return format(parsed, includeTime ? 'dd/MM/yyyy HH:mm' : 'dd/MM/yyyy', { locale: pt });
}

function formatCurrency(value?: number | string | null) {
  if (value === null || value === undefined || value === '') return '—';
  const amount = typeof value === 'number' ? value : Number(value);
  if (Number.isNaN(amount)) return '—';

  return new Intl.NumberFormat('pt-PT', {
    style: 'currency',
    currency: 'EUR',
  }).format(amount);
}

function getProviderLabel(provider?: string | null) {
  if (!provider) return '—';
  return provider === 'wintouch' ? 'Wintouch' : provider;
}

function getCustomerLabel(request: FiscalDocumentRequest) {
  return request.customer_name || request.user?.nome_completo || request.user?.name || 'Sem cliente';
}

function automaticIssueState(request: FiscalDocumentRequest): string | undefined {
  return (request.metadata?.automatic_issue as { state?: string } | undefined)?.state;
}

function archiveNeedsReview(request: FiscalDocumentRequest) {
  return request.status === 'issued' && (request.metadata?.receipt_archive as { state?: string } | undefined)?.state === 'needs_review';
}

function deliveryReview(request: FiscalDocumentRequest) {
  return request.status === 'issued' && (request.receipt_delivery_failed || ['needs_contact', 'needs_review'].includes((request.metadata?.receipt_delivery as { state?: string } | undefined)?.state ?? ''));
}

function getRequestStatusLabel(request: FiscalDocumentRequest) {
  if (deliveryReview(request)) return 'Recibo emitido — envio por resolver';
  if (archiveNeedsReview(request)) return 'Recibo emitido — original em falta';
  return request.status === 'pending' && automaticIssueState(request) === 'retrying' && !request.manual_credit_review
    ? 'A repetir automaticamente'
    : STATUS_LABELS[request.status];
}

function getRequestAlert(request: FiscalDocumentRequest) {
  if (deliveryReview(request)) return (request.metadata?.receipt_delivery as { state?: string } | undefined)?.state === 'needs_contact'
    ? 'Corrigir contacto; o sistema retoma automaticamente'
    : 'Confirmar original ou envio na Comunicação; não voltar a emitir';
  if (archiveNeedsReview(request)) return 'Confirmar e arquivar o original sem voltar a emitir';
  if (request.status === 'api_error' && automaticIssueState(request) === 'needs_review') {
    return 'Confirmar se o recibo foi emitido na Wintouch';
  }
  if (request.status === 'pending' && automaticIssueState(request) === 'retrying' && !request.manual_credit_review) {
    return null;
  }
  if (request.payment_total_review) return 'Conferir recibo pelo total do pagamento; não emitir parcelas isoladas';
  if (request.manual_credit_review && ['pending', 'in_progress', 'error_data', 'api_error'].includes(request.status)) {
    return 'Crédito ou excedente — validação manual obrigatória';
  }
  if (!(request.status === 'pending' || request.status === 'in_progress')) {
    return null;
  }

  const today = startOfDay(new Date());

  const effectiveDueAt = getEffectiveDueAt(request);

  if (effectiveDueAt) {
    const dueDate = parseISO(effectiveDueAt);
    if (!Number.isNaN(dueDate.getTime()) && isBefore(startOfDay(dueDate), today)) {
      return 'Atrasado';
    }
  }

  if (request.created_at) {
    const createdAt = parseISO(request.created_at);
    if (!Number.isNaN(createdAt.getTime()) && isBefore(createdAt, subDays(today, 5))) {
      return 'Por tratar ha +5 dias';
    }
  }

  return null;
}

function getEffectiveDueAt(request: FiscalDocumentRequest) {
  if (!request.due_at || request.metadata?.internal_due_at_explicit !== true) {
    return null;
  }

  const dueDate = parseISO(request.due_at);
  if (Number.isNaN(dueDate.getTime())) {
    return request.due_at;
  }

  if (request.paid_at) {
    const paidAt = parseISO(request.paid_at);
    if (!Number.isNaN(paidAt.getTime()) && isBefore(startOfDay(dueDate), startOfDay(paidAt))) {
      return null;
    }
  }

  return request.due_at;
}

async function parseJsonResponse(response: Response) {
  const contentType = response.headers.get('content-type') || '';
  if (contentType.includes('application/json')) {
    return response.json();
  }

  return response.text();
}

function getRequestOriginLabel(request: FiscalDocumentRequest) {
  if (request.invoice_id) {
    return request.description || 'Mensalidade';
  }

  if (request.financial_entry_id) {
    return request.description || 'Movimento de receita';
  }

  return 'Origem fiscal';
}

function normalizeStatusFilter(status: string): FiscalDocumentRequestStatus | 'all' {
  switch (status) {
    case 'por_tratar':
      return 'pending';
    case 'erro_dados':
      return 'error_data';
    case 'erro_api':
      return 'api_error';
    case 'recibo_emitido':
      return 'issued';
    case 'cancelado':
      return 'cancelled';
    default:
      return status as FiscalDocumentRequestStatus | 'all';
  }
}

interface ReceiptCustomerIdentity {
  name: string | null;
  nif: string | null;
  code?: string | null;
}

interface ReceiptCustomerCheck {
  status: string;
  message: string;
  identity_matches: boolean;
  clubos: ReceiptCustomerIdentity;
  request: ReceiptCustomerIdentity;
  wintouch: ReceiptCustomerIdentity[];
  checked_at: string;
}

interface TrialResult {
  role: string;
  recipient: string | null;
  self: string | null;
  connected: boolean;
  customer_check: ReceiptCustomerCheck;
  pdf: string;
  sent: boolean;
}

function ReceiptTrial({ id }: { id: string }) {
  const [result, setResult] = useState<TrialResult | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  async function run(action: 'preview' | 'self') {
    setBusy(true);
    setError('');
    setResult(null);
    try {
      const response = await fetch(route('financeiro.fiscal-document-requests.mark-issued', id), {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': getCsrfToken() },
        body: JSON.stringify({ receipt_trial: action }),
      });
      const data = await response.json();
      if (!response.ok) {
        setError([409, 422, 429].includes(response.status) ? data.message : 'Não foi possível testar este pedido.');
        return;
      }
      setResult(data);
    } catch {
      setError('Sem confirmação do servidor. Verifica antes de repetir.');
    } finally {
      setBusy(false);
    }
  }
  return (
    <div className="space-y-2 rounded-md border bg-blue-50 p-3 text-sm">
      <Button type="button" variant="outline" disabled={busy} onClick={() => run('preview')}>Testar sem emitir</Button>
      {busy && <p role="status">A processar…</p>}
      {result && <>
        <p>Wintouch · {result.connected ? 'Leitura confirmada' : 'Leitura não confirmada'}. PDF simulado pelo ClubOS. Nenhum recibo emitido.</p>
        <div className="space-y-2 rounded border bg-white p-3 text-slate-900">
          <p className="font-semibold">Conferência da identidade fiscal</p>
          <p role="status" className={result.customer_check.identity_matches ? 'text-green-700' : 'text-red-700'}>
            {result.customer_check.identity_matches ? 'Nome e NIF confirmados' : 'Emissão futura não autorizada'} · {result.customer_check.message}
          </p>
          <dl className="space-y-2">
            <div><dt className="font-medium">Ficha ClubOS</dt><dd className="break-words">{result.customer_check.clubos.name || 'Sem nome'} · NIF {result.customer_check.clubos.nif || 'em falta'}</dd></div>
            <div><dt className="font-medium">Dados guardados no pedido</dt><dd className="break-words">{result.customer_check.request.name || 'Sem nome'} · NIF {result.customer_check.request.nif || 'em falta'}</dd></div>
            {result.customer_check.wintouch.map((customer, i) => <div key={i}>
              <dt className="font-medium">Cliente Wintouch {customer.code || ''}</dt>
              <dd className="break-words">{customer.name || 'Sem nome'} · NIF {customer.nif || 'em falta'}</dd>
            </div>)}
          </dl>
          <p className="text-xs">Conferência por consulta de clientes. Morada e restantes dados ainda não validados; nenhum documento foi emitido.</p>
        </div>
        <p>Destinatário previsto · {result.role} {result.recipient}</p>
        <a className="block underline" download="teste-clubos.pdf" href={'data:application/pdf;base64,' + result.pdf}>Guardar PDF de teste</a>
        {result.self && <p>Caixa de teste · {result.self}</p>}
        {result.sent ? <p role="status">O servidor de email aceitou o teste.</p> :
          <Button type="button" disabled={busy || !result.self} onClick={() => run('self')}>Enviar teste só para mim</Button>}
      </>}
      {error && <p role="alert">{error}</p>}
    </div>
  );
}

export function FiscalDocumentsTab({ fiscalRequests: allRequests, focusedRequestId, focusedRequest }: FiscalDocumentsTabProps) {
  const period = useFinancePeriod();
  const fiscalRequests = useMemo(()=>(focusedRequestId ? (focusedRequest ? [focusedRequest] : []) : allRequests).filter(r=>{
    if (!['pending','in_progress','error_data','api_error'].includes(r.status)
        || r.issued_at || r.external_document_number?.trim() || r.external_document_id
        || r.invoice?.numero_recibo?.trim()) return false;
    const value = r.paid_at || r.created_at;
    return Boolean(focusedRequestId) || matchesPeriod(period, value && value.includes('T') ? lisbonToday(new Date(value)) : value);
  }),[allRequests,period,focusedRequestId,focusedRequest]);
  const [filters, setFilters] = useState<Filters>(DEFAULT_FILTERS);
  const [pagination, setPagination] = useState<PaginationMeta>(DEFAULT_PAGINATION);
  const [loading, setLoading] = useState(false);
  const [submitting, setSubmitting] = useState<string | null>(null);
  const [paymentPlan, setPaymentPlan] = useState<PaymentReceiptPlan | null>(null);
  const [creditReview, setCreditReview] = useState<{ id: string; preview: CreditReview } | null>(null);
  const [selectedRequest, setSelectedRequest] = useState<FiscalDocumentRequest | null>(null);
  const [detailsOpen, setDetailsOpen] = useState(false);
  const [issuedOpen, setIssuedOpen] = useState(false);
  const [cancelOpen, setCancelOpen] = useState(false);
  const [issuedForm, setIssuedForm] = useState({
    external_document_number: '',
    external_series: '',
    issued_at: format(new Date(), 'yyyy-MM-dd'),
    external_document_url: '',
    notes: '',
  });
  const [cancelReason, setCancelReason] = useState('');

  const providerOptions = useMemo(() => {
    const providers = new Set(['wintouch']);
    fiscalRequests.forEach((request) => {
      if (request.provider) providers.add(request.provider);
    });
    if (filters.provider !== 'all') providers.add(filters.provider);
    return Array.from(providers);
  }, [filters.provider, fiscalRequests]);

  const filteredRequests = useMemo(() => {
    const normalizedStatusFilter = normalizeStatusFilter(filters.status);
    const search = filters.search.trim().toLocaleLowerCase('pt-PT');

    return fiscalRequests.filter((request) => {
      if (normalizedStatusFilter !== 'all') {
        const matchesPendingGroup = normalizedStatusFilter === 'pending'
          ? request.status === 'pending' || request.status === 'in_progress'
          : false;

        if (!matchesPendingGroup && request.status !== normalizedStatusFilter) {
          return false;
        }
      }

      if (filters.documentType !== 'all' && request.document_type !== filters.documentType) {
        return false;
      }

      if (filters.provider !== 'all' && request.provider !== filters.provider) {
        return false;
      }

      if (!search) {
        return true;
      }

      const haystack = [
        getCustomerLabel(request),
        request.customer_tax_number,
        request.internal_reference,
        request.external_document_number,
        request.description,
        getRequestOriginLabel(request),
        request.invoice_id,
        request.financial_entry_id,
      ]
        .filter(Boolean)
        .join(' ')
        .toLocaleLowerCase('pt-PT');

      return haystack.includes(search);
    });
  }, [filters, fiscalRequests]);

  const paginatedRequests = useMemo(() => {
    const perPage = pagination.perPage || DEFAULT_PAGINATION.perPage;
    const lastPage = Math.max(1, Math.ceil(filteredRequests.length / perPage));
    const currentPage = Math.min(pagination.currentPage, lastPage);
    const start = (currentPage - 1) * perPage;

    return {
      items: filteredRequests.slice(start, start + perPage),
      currentPage,
      lastPage,
      total: filteredRequests.length,
      perPage,
    };
  }, [filteredRequests, pagination.currentPage, pagination.perPage]);

  useEffect(() => {
    setPagination((current) => {
      const next = {
        currentPage: Math.min(current.currentPage, paginatedRequests.lastPage),
        lastPage: paginatedRequests.lastPage,
        total: paginatedRequests.total,
        perPage: paginatedRequests.perPage,
      };

      if (
        current.currentPage === next.currentPage
        && current.lastPage === next.lastPage
        && current.total === next.total
        && current.perPage === next.perPage
      ) {
        return current;
      }

      return next;
    });
  }, [paginatedRequests.currentPage, paginatedRequests.lastPage, paginatedRequests.perPage, paginatedRequests.total]);

  const refreshFinanceiroData = () => {
    setLoading(true);
    router.reload({
      only: ['fiscalRequests', 'focusedFiscalRequest', 'faturas', 'mensalidadesFaturas', 'movimentosFinanceiros', 'dashboardData'],
      onFinish: () => setLoading(false),
    });
  };

  const handleFilterSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setPagination((current) => ({ ...current, currentPage: 1 }));
  };

  const handleResetFilters = async () => {
    setFilters(DEFAULT_FILTERS);
    setPagination((current) => ({ ...current, currentPage: 1 }));
  };

  const handleAction = async (
    actionKey: string,
    endpoint: string,
    payload: Record<string, unknown> | undefined,
    successMessage: string,
    onSuccess?: () => void,
    method = 'POST',
  ) => {
    setSubmitting(actionKey);

    try {
      const hasBody = method !== 'DELETE' && method !== 'GET';
      const response = await fetch(endpoint, {
        method,
        headers: {
          Accept: 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-TOKEN': getCsrfToken(),
          ...(hasBody ? { 'Content-Type': 'application/json' } : {}),
        },
        credentials: 'same-origin',
        ...(hasBody ? { body: JSON.stringify(payload ?? {}) } : {}),
      });

      const data = await parseJsonResponse(response);

      if (!response.ok) {
        let message = typeof data === 'string'
          ? data
          : data?.message || 'Nao foi possivel concluir a operacao.';

        if (typeof data !== 'string' && data?.errors) {
          const flattened = Object.values(data.errors).flat().join(' ');
          if (flattened) message = flattened;
        }

        throw new Error(message);
      }

      toast.success(successMessage);
      onSuccess?.();
      refreshFinanceiroData();
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Erro inesperado ao executar a acao.');
    } finally {
      setSubmitting(null);
    }
  };

  const summary = useMemo(() => {
    return fiscalRequests.reduce(
      (accumulator, request) => {
        accumulator[request.status] = (accumulator[request.status] || 0) + 1;
        return accumulator;
      },
      {
        pending: 0,
        in_progress: 0,
        error_data: 0,
        api_error: 0,
      } as Record<FiscalDocumentRequestStatus, number>
    );
  }, [fiscalRequests]);

  const openIssuedModal = (request: FiscalDocumentRequest) => {
    setSelectedRequest(request);
    setIssuedForm({
      external_document_number: request.external_document_number || '',
      external_series: request.external_series || '',
      issued_at: request.issued_at ? format(parseISO(request.issued_at), 'yyyy-MM-dd') : format(new Date(), 'yyyy-MM-dd'),
      external_document_url: request.external_document_url || '',
      notes: request.notes || '',
    });
    setIssuedOpen(true);
  };

  const openCancelModal = (request: FiscalDocumentRequest) => {
    setSelectedRequest(request);
    setCancelReason(request.last_error || '');
    setCancelOpen(true);
  };

  const openDetailsModal = (request: FiscalDocumentRequest) => {
    setSelectedRequest(request);
    setDetailsOpen(true);
  };

  const handleDeleteRequest = async (request: FiscalDocumentRequest) => {
    const confirmed = window.confirm('Apagar esta linha da fila fiscal? Esta acao remove o pedido pendente.');

    if (!confirmed) {
      return;
    }

    await handleAction(
      `request:${request.id}:delete`,
      route('financeiro.fiscal-document-requests.destroy', request.id),
      undefined,
      'Linha apagada com sucesso.',
      undefined,
      'DELETE',
    );
  };

  const openPaymentPlan = async (id: string) => {
    setSubmitting('payment-preview');
    try {
      const response = await fetch(route('financeiro.fiscal-document-requests.mark-in-progress', id), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'X-CSRF-TOKEN': getCsrfToken(),
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify({ payment_receipt_preview: true }),
      });
      const result = await parseJsonResponse(response);
      if (!response.ok) throw new Error(result?.errors?.payment_receipt_preview?.[0] || result?.message || 'Não foi possível preparar o pagamento.');
      setPaymentPlan({ ...result.data, request_id: id });
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Não foi possível preparar o pagamento.');
    } finally {
      setSubmitting(null);
    }
  };

  const approvePaymentPlan = async () => {
    if (!paymentPlan?.approval_eligible || !paymentPlan.approval_token || submitting) return;
    if (!window.confirm('Confirma a composição integral e a classificação fiscal dos artigos apresentados? Esta ação não emite nem envia o recibo.')) return;
    setSubmitting('payment-approve');
    try {
      const response = await fetch(route('financeiro.fiscal-document-requests.mark-in-progress', paymentPlan.request_id), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'X-CSRF-TOKEN': getCsrfToken(),
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify({ payment_receipt_preview: true, approve_group: true, token: paymentPlan.approval_token }),
      });
      const result = await parseJsonResponse(response);
      if (!response.ok) throw new Error(result?.errors?.payment_receipt_preview?.[0] || result?.message || 'Não foi possível confirmar a composição.');
      setPaymentPlan({ ...result.data, request_id: paymentPlan.request_id });
      toast.success('Composição fiscal confirmada. Nenhum documento foi emitido.');
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Não foi possível confirmar a composição.');
      setPaymentPlan(null);
    } finally {
      setSubmitting(null);
    }
  };

  const openCreditReview = async (id: string) => {
    setSubmitting('credit-preview');
    try {
      const response = await fetch(route('financeiro.fiscal-document-requests.mark-in-progress', id), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'X-CSRF-TOKEN': getCsrfToken(),
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify({ credit_review: 'preview' }),
      });
      const result = await parseJsonResponse(response);
      if (!response.ok) {
        throw new Error(result?.errors?.credit_review?.[0] || result?.message || 'Não foi possível validar o pagamento.');
      }
      setCreditReview({ id, preview: result.data });
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Não foi possível validar o pagamento.');
    } finally {
      setSubmitting(null);
    }
  };

  const renderRequestActions = (request: FiscalDocumentRequest, align: 'start' | 'end' = 'start') => {
    const hasExternalDocument = Boolean(request.external_document_number?.trim());
    const actionPrefix = `request:${request.id}`;

    return (
      <div className={`flex flex-wrap gap-2 ${align === 'end' ? 'justify-end' : ''}`}>
        {(request.id === focusedRequestId || request.payment_total_review || request.invoice?.tipo === 'material') && request.status !== 'issued' && !hasExternalDocument && (
          <Button type="button" size="sm" disabled={submitting !== null} onClick={() => void openPaymentPlan(request.id)}>
            Ver pagamento completo
          </Button>
        )}
        {request.manual_credit_review && !request.payment_total_review && request.status === 'pending' && !hasExternalDocument && (
          <Button type="button" size="sm" disabled={submitting !== null} onClick={() => void openCreditReview(request.id)}>
            Validar excedente
          </Button>
        )}
        {!hasExternalDocument ? (
          <Button type="button" size="sm" variant="outline" onClick={() => openIssuedModal(request)}>
            <CheckCircle size={16} className="mr-1.5" />
            Registar recibo Wintouch
          </Button>
        ) : null}

        {hasExternalDocument ? (
          <Button type="button" size="sm" variant="outline" onClick={() => openCancelModal(request)}>
            <XCircle size={16} className="mr-1.5" />
            Cancelar/anular
          </Button>
        ) : null}

        {!hasExternalDocument ? (
          <Button
            type="button"
            size="sm"
            variant="outline"
            disabled={submitting === `${actionPrefix}:delete`}
            onClick={() => void handleDeleteRequest(request)}
          >
            Apagar linha
          </Button>
        ) : null}

        <Button type="button" size="sm" variant="ghost" onClick={() => openDetailsModal(request)}>
          <Eye size={16} className="mr-1.5" />
          Ver
        </Button>
      </div>
    );
  };

  return (
    <div className="space-y-4">
      {focusedRequestId && <div className="flex flex-wrap items-center justify-between gap-2 rounded-md border p-3 text-sm">
        <p>{fiscalRequests.length ? 'Pedido selecionado no Dashboard. Apresentado independentemente do período financeiro.' : 'O pedido selecionado já não está pendente ou não foi encontrado.'}</p>
        <div className="flex flex-wrap gap-2">
          <Button type="button" size="sm" variant="outline" onClick={() => router.visit(route('dashboard', { mode: 'admin' }))}>Voltar ao Dashboard</Button>
          <Button type="button" size="sm" variant="outline" onClick={() => router.visit(route('financeiro.index', { tab: 'emissao-fiscal' }))}>Mostrar todos os pedidos</Button>
        </div>
      </div>}
      <Dialog open={paymentPlan !== null} onOpenChange={(open) => { if (!open && !submitting) setPaymentPlan(null); }}>
        <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>Recibo do pagamento completo</DialogTitle>
            <DialogDescription>Proposta de linhas para um único documento; ainda sem emissão.</DialogDescription>
          </DialogHeader>
          {paymentPlan && (
            <>
              <div className="flex items-center justify-between gap-2 text-sm"><span>Total recebido</span><strong>{formatCurrency(paymentPlan.total_received_cents / 100)}</strong></div>
              {paymentPlan.customer && <div className="text-sm">Destinatário: <strong>{paymentPlan.customer.name}</strong> · NIF {paymentPlan.customer.tax_number}</div>}
              <ul className="divide-y rounded-md border">
                {paymentPlan.lines.map((line, index) => (
                  <li key={index} className="space-y-1 p-3 text-sm">
                    <div className="flex justify-between gap-2"><strong>{line.description}</strong><strong>{formatCurrency(line.amount_cents / 100)}</strong></div>
                    <div className="text-muted-foreground">{line.requested_article ? 'Artigo proposto: ' + line.requested_article : 'Artigo por determinar'}{line.classification_needs_confirmation && !paymentPlan.approval_current ? ' — por confirmar' : ''}</div>
                  </li>
                ))}
              </ul>
              <div className="flex items-center justify-between gap-2 text-sm"><span>Total das linhas</span><strong>{formatCurrency(paymentPlan.lines_total_cents / 100)}</strong></div>
              {paymentPlan.issues.length > 0 && <ul className="list-disc space-y-1 pl-5 text-sm text-muted-foreground">{paymentPlan.issues.filter(issue => !paymentPlan.approval_current || issue !== 'fiscal_classification_needs_confirmation').map((issue) => <li key={issue}>{PAYMENT_PLAN_ISSUES[issue] ?? 'Confirmar os dados do pagamento.'}</li>)}</ul>}
              {paymentPlan.issue_reapproval_required ? <p className="text-sm font-medium text-destructive">Os dados mudaram antes da emissão. Nenhum recibo foi pedido à Wintouch. Reveja e confirme a composição para o sistema continuar automaticamente.</p> : paymentPlan.issue_state === 'archive_pending' ? <p className="text-sm font-medium">O fornecedor devolveu um documento. Aguarda validação e arquivo do original; não emita outro recibo.</p> : paymentPlan.issue_state === 'needs_review' ? <p className="text-sm font-medium text-destructive">Emissão por confirmar. Verifique se o recibo já existe na Wintouch antes de qualquer nova emissão.</p> : (paymentPlan.issue_state === 'running' || paymentPlan.issue_state === 'retrying') ? <p className="text-sm font-medium">Emissão em processamento. Não é necessária intervenção.</p> : paymentPlan.approval_current && <p className="text-sm font-medium">{paymentPlan.issue_enabled ? 'Composição confirmada. Aguarda emissão do documento único.' : 'Composição confirmada. A emissão automática ainda não está ativa.'}</p>}
              <DialogFooter>
                <Button type="button" variant="outline" disabled={!!submitting} onClick={() => setPaymentPlan(null)}>Fechar</Button>
                {paymentPlan.approval_eligible && !paymentPlan.approval_current && (!paymentPlan.issue_state || paymentPlan.issue_reapproval_required) && <Button type="button" disabled={!!submitting} onClick={() => void approvePaymentPlan()}>Confirmar composição</Button>}
              </DialogFooter>
            </>
          )}
        </DialogContent>
      </Dialog>
      <Dialog open={creditReview !== null} onOpenChange={(open) => { if (!open && !submitting) setCreditReview(null); }}>
        <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-lg">
          <DialogHeader>
            <DialogTitle>Validar pagamento com excedente</DialogTitle>
            <DialogDescription>Confirme a distribuição e o crédito. A validação não autoriza emitir um recibo parcial nem classificar o crédito como donativo.</DialogDescription>
          </DialogHeader>
          {creditReview && (
            <>
              <div className="grid gap-2 text-sm sm:grid-cols-3">
                <div>Pago <strong className="block">{formatCurrency(creditReview.preview.paid_cents / 100)}</strong></div>
                <div>Distribuído <strong className="block">{formatCurrency(creditReview.preview.allocated_cents / 100)}</strong></div>
                <div>Crédito <strong className="block">{formatCurrency(creditReview.preview.credit_cents / 100)}</strong></div>
              </div>
              <ul className="divide-y rounded-md border">
                {creditReview.preview.documents.map((doc, index) => (
                  <li key={index} className="space-y-1 p-3 text-sm">
                    <div className="flex flex-wrap justify-between gap-2"><strong>{doc.customer}</strong><strong>{formatCurrency(doc.amount_cents / 100)}</strong></div>
                    <div>NIF: {doc.nif}</div>
                    <div className="text-muted-foreground">{doc.description}</div>
                  </li>
                ))}
              </ul>
              <p className="text-sm text-muted-foreground">A aprovação valida a distribuição. A emissão fica bloqueada enquanto o documento fiscal não representar o pagamento total.</p>
              <DialogFooter>
                <Button type="button" variant="outline" disabled={submitting !== null} onClick={() => setCreditReview(null)}>Cancelar</Button>
                <Button type="button" disabled={submitting !== null} onClick={() => void handleAction(
                  'credit-approve',
                  route('financeiro.fiscal-document-requests.mark-in-progress', creditReview.id),
                  { credit_review: 'approve', token: creditReview.preview.token },
                  'Validação fiscal registada.',
                  () => setCreditReview(null),
                )}>Confirmar distribuição</Button>
              </DialogFooter>
            </>
          )}
        </DialogContent>
      </Dialog>
      <Card className="p-4 sm:p-5">
        <div className="flex flex-col gap-3">
          <div>
            <h2 className="text-sm font-semibold text-foreground">Emissão fiscal</h2>
            <p className="mt-1 text-xs text-muted-foreground">
              Pagamentos com recibo por registar e originais emitidos que precisam de revisão. Não volte a emitir um recibo já existente.
            </p>
          </div>

          <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-4">
            {Object.entries(summary).map(([status, total]) => (
              <div key={status} className="rounded-lg border bg-muted/30 px-3 py-2">
                <div className="text-[11px] text-muted-foreground">{STATUS_LABELS[status as FiscalDocumentRequestStatus]}</div>
                <div className="text-base font-semibold text-foreground">{total}</div>
              </div>
            ))}
          </div>
        </div>
      </Card>

      <Card className="p-4 sm:p-5">
        <form className="space-y-3" onSubmit={handleFilterSubmit}>
          <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
            <div className="space-y-1.5">
              <Label htmlFor="fiscal-status">Estado</Label>
              <Select value={filters.status} onValueChange={(value) => setFilters((current) => ({ ...current, status: value }))}>
                <SelectTrigger id="fiscal-status">
                  <SelectValue placeholder="Todos" />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">Todos</SelectItem>
                  {Object.entries(STATUS_LABELS).filter(([key]) => key in summary).map(([value, label]) => (
                    <SelectItem key={value} value={value}>{label}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="fiscal-document-type">Tipo documento</Label>
              <Select value={filters.documentType} onValueChange={(value) => setFilters((current) => ({ ...current, documentType: value }))}>
                <SelectTrigger id="fiscal-document-type">
                  <SelectValue placeholder="Todos" />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">Todos</SelectItem>
                  {Object.entries(DOCUMENT_TYPE_LABELS).map(([value, label]) => (
                    <SelectItem key={value} value={value}>{label}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="fiscal-provider">Provider</Label>
              <Select value={filters.provider} onValueChange={(value) => setFilters((current) => ({ ...current, provider: value }))}>
                <SelectTrigger id="fiscal-provider">
                  <SelectValue placeholder="Todos" />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="all">Todos</SelectItem>
                  {providerOptions.map((provider) => (
                    <SelectItem key={provider} value={provider}>{getProviderLabel(provider)}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="fiscal-search">Pesquisa livre</Label>
              <Input
                id="fiscal-search"
                value={filters.search}
                onChange={(event) => setFilters((current) => ({ ...current, search: event.target.value }))}
                placeholder="Cliente, NIF, referencia, numero externo..."
              />
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <Button type="submit" size="sm" disabled={loading}>
              <FileText size={16} className="mr-1.5" />
              Filtrar
            </Button>
            <Button type="button" size="sm" variant="outline" onClick={() => void handleResetFilters()} disabled={loading}>
              Limpar
            </Button>
            <Button type="button" size="sm" variant="outline" onClick={refreshFinanceiroData} disabled={loading}>
              <ArrowsClockwise size={16} className="mr-1.5" />
              Atualizar
            </Button>
          </div>
        </form>
      </Card>

      <Card className="overflow-hidden">
        {loading ? (
          <div className="px-4 py-10 text-sm text-muted-foreground">A carregar fila fiscal...</div>
        ) : paginatedRequests.items.length === 0 ? (
          <div className="px-4 py-10 text-sm text-muted-foreground">
            Nao existem documentos fiscais pendentes para os filtros selecionados.
          </div>
        ) : (
          <>
            <div className="space-y-3 p-4 xl:hidden">
              {paginatedRequests.items.map((request) => {
                const alert = getRequestAlert(request);

                return (
                  <div key={request.id} className="rounded-lg border bg-background p-4 shadow-sm">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div className="flex flex-wrap gap-2">
                        <Badge variant="outline" className={STATUS_BADGE_CLASSNAMES[request.status]}>
                          {getRequestStatusLabel(request)}
                        </Badge>
                        <Badge variant="outline" className={PRIORITY_BADGE_CLASSNAMES[request.priority]}>
                          {PRIORITY_LABELS[request.priority]}
                        </Badge>
                        {alert ? (
                          <Badge variant="outline" className="border-orange-200 bg-orange-50 text-orange-700">
                            <ClockCounterClockwise size={12} className="mr-1" />
                            {alert}
                          </Badge>
                        ) : null}
                      </div>
                      <div className="text-xs text-muted-foreground">{formatDate(request.created_at, true)}</div>
                    </div>

                    <div className="mt-4 grid gap-3 sm:grid-cols-2">
                      <DetailItem label="Cliente" value={getCustomerLabel(request)} multiline />
                      <DetailItem label="NIF" value={request.customer_tax_number || request.user?.nif || 'Sem NIF'} />
                      <DetailItem label="Origem" value={getRequestOriginLabel(request)} />
                      <DetailItem label="Tipo documento" value={DOCUMENT_TYPE_LABELS[request.document_type] || request.document_type} />
                      <DetailItem label="Valor" value={formatCurrency(request.amount)} />
                      <DetailItem label="Data pagamento" value={formatDate(request.paid_at)} />
                      <DetailItem label="Prazo interno" value={formatDate(getEffectiveDueAt(request))} />
                      <DetailItem label="Referencia interna" value={request.internal_reference || '—'} multiline />
                      <DetailItem label="Provider" value={getProviderLabel(request.provider)} />
                      <DetailItem label="Nº documento externo" value={request.external_document_number || '—'} multiline />
                    </div>

                    <div className="mt-4 border-t pt-3">
                      {renderRequestActions(request)}
                    </div>
                  </div>
                );
              })}
            </div>

            <div className="hidden xl:block">
              <Table className="table-fixed">
              <TableHeader>
                <TableRow>
                  <TableHead className="whitespace-normal">Estado</TableHead>
                  <TableHead className="whitespace-normal">Prioridade</TableHead>
                  <TableHead className="whitespace-normal">Cliente/Utilizador</TableHead>
                  <TableHead className="whitespace-normal">Origem</TableHead>
                  <TableHead className="whitespace-normal">Tipo documento</TableHead>
                  <TableHead className="whitespace-normal">Valor</TableHead>
                  <TableHead className="whitespace-normal">Data pagamento</TableHead>
                  <TableHead className="whitespace-normal">Prazo interno</TableHead>
                  <TableHead className="whitespace-normal">Referencia interna</TableHead>
                  <TableHead className="whitespace-normal">Nº documento externo</TableHead>
                  <TableHead className="whitespace-normal">Criado em</TableHead>
                  <TableHead className="text-right whitespace-normal">Acoes</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {paginatedRequests.items.map((request) => {
                  const alert = getRequestAlert(request);

                  return (
                    <TableRow key={request.id}>
                      <TableCell className="align-top whitespace-normal break-words">
                        <div className="flex flex-col gap-1">
                          <Badge variant="outline" className={STATUS_BADGE_CLASSNAMES[request.status]}>
                            {getRequestStatusLabel(request)}
                          </Badge>
                          {alert ? (
                            <Badge variant="outline" className="w-fit border-orange-200 bg-orange-50 text-orange-700">
                              <ClockCounterClockwise size={12} className="mr-1" />
                              {alert}
                            </Badge>
                          ) : null}
                        </div>
                      </TableCell>
                      <TableCell className="align-top whitespace-normal break-words">
                        <Badge variant="outline" className={PRIORITY_BADGE_CLASSNAMES[request.priority]}>
                          {PRIORITY_LABELS[request.priority]}
                        </Badge>
                      </TableCell>
                      <TableCell className="align-top whitespace-normal break-words">
                        <div className="max-w-[15rem]">
                          <div className="font-medium text-foreground break-words">{getCustomerLabel(request)}</div>
                          <div className="text-xs text-muted-foreground">{request.customer_tax_number || request.user?.nif || 'Sem NIF'}</div>
                        </div>
                      </TableCell>
                      <TableCell className="align-top whitespace-normal break-words">{getRequestOriginLabel(request)}</TableCell>
                      <TableCell className="align-top whitespace-normal break-words">{DOCUMENT_TYPE_LABELS[request.document_type] || request.document_type}</TableCell>
                      <TableCell className="align-top whitespace-normal break-words">{formatCurrency(request.amount)}</TableCell>
                      <TableCell className="align-top whitespace-normal break-words">{formatDate(request.paid_at)}</TableCell>
                      <TableCell className="align-top whitespace-normal break-words">{formatDate(getEffectiveDueAt(request))}</TableCell>
                      <TableCell className="align-top whitespace-normal break-words">
                        <div className="max-w-[12rem] text-sm text-foreground break-words">{request.internal_reference || '—'}</div>
                        <div className="text-xs text-muted-foreground">{getProviderLabel(request.provider)}</div>
                      </TableCell>
                      <TableCell className="align-top whitespace-normal break-words">{request.external_document_number || '—'}</TableCell>
                      <TableCell className="align-top whitespace-normal break-words">{formatDate(request.created_at, true)}</TableCell>
                      <TableCell className="align-top whitespace-normal break-words">
                        {renderRequestActions(request, 'end')}
                      </TableCell>
                    </TableRow>
                  );
                })}
              </TableBody>
              </Table>
            </div>
          </>
        )}

        <div className="flex flex-col gap-3 border-t px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between">
          <div className="text-muted-foreground">
            Pagina {paginatedRequests.currentPage} de {paginatedRequests.lastPage} · {paginatedRequests.total} registos
          </div>

          <div className="flex items-center gap-2">
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={loading || paginatedRequests.currentPage <= 1}
              onClick={() => setPagination((current) => ({ ...current, currentPage: Math.max(1, paginatedRequests.currentPage - 1) }))}
            >
              Anterior
            </Button>
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={loading || paginatedRequests.currentPage >= paginatedRequests.lastPage}
              onClick={() => setPagination((current) => ({ ...current, currentPage: Math.min(paginatedRequests.lastPage, paginatedRequests.currentPage + 1) }))}
            >
              Seguinte
            </Button>
          </div>
        </div>
      </Card>

      <Dialog open={issuedOpen} onOpenChange={setIssuedOpen}>
        <DialogContent className="max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Registar recibo Wintouch</DialogTitle>
            <DialogDescription>Para testar, usa apenas a caixa azul. Preenche os campos seguintes só se já emitiste o documento na Wintouch.</DialogDescription>
          </DialogHeader>
          {selectedRequest && <ReceiptTrial key={selectedRequest.id} id={selectedRequest.id} />}

          <div className="grid gap-3 py-2">
            <div className="space-y-1.5">
              <Label htmlFor="issued-number">Número do recibo Wintouch</Label>
              <Input
                id="issued-number"
                value={issuedForm.external_document_number}
                onChange={(event) => setIssuedForm((current) => ({ ...current, external_document_number: event.target.value }))}
              />
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label htmlFor="issued-series">Serie</Label>
                <Input
                  id="issued-series"
                  value={issuedForm.external_series}
                  onChange={(event) => setIssuedForm((current) => ({ ...current, external_series: event.target.value }))}
                />
              </div>

              <div className="space-y-1.5">
                <Label htmlFor="issued-date">Data emissao</Label>
                <Input
                  id="issued-date"
                  type="date"
                  value={issuedForm.issued_at}
                  onChange={(event) => setIssuedForm((current) => ({ ...current, issued_at: event.target.value }))}
                />
              </div>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="issued-url">URL/documento externo</Label>
              <Input
                id="issued-url"
                value={issuedForm.external_document_url}
                onChange={(event) => setIssuedForm((current) => ({ ...current, external_document_url: event.target.value }))}
              />
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="issued-notes">Notas</Label>
              <Textarea
                id="issued-notes"
                rows={4}
                value={issuedForm.notes}
                onChange={(event) => setIssuedForm((current) => ({ ...current, notes: event.target.value }))}
              />
            </div>
          </div>

          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setIssuedOpen(false)}>
              Fechar
            </Button>
            <Button
              type="button"
              disabled={!selectedRequest || !issuedForm.external_document_number.trim() || submitting === `request:${selectedRequest?.id}:issued`}
              onClick={() => {
                if (!selectedRequest) return;
                void handleAction(
                  `request:${selectedRequest.id}:issued`,
                  route('financeiro.fiscal-document-requests.mark-issued', selectedRequest.id),
                  {
                    external_document_number: issuedForm.external_document_number.trim(),
                    external_series: issuedForm.external_series.trim() || null,
                    issued_at: issuedForm.issued_at || null,
                    external_document_url: issuedForm.external_document_url.trim() || null,
                    notes: issuedForm.notes.trim() || null,
                    document_type: selectedRequest.document_type,
                  },
                  'Documento fiscal registado com sucesso.',
                  () => setIssuedOpen(false),
                );
              }}
            >
              Guardar documento
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={cancelOpen} onOpenChange={setCancelOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Cancelar/anular</DialogTitle>
            <DialogDescription>Indique o motivo do cancelamento/anulacao do documento fiscal.</DialogDescription>
          </DialogHeader>

          <div className="space-y-1.5 py-2">
            <Label htmlFor="cancel-reason">Motivo do cancelamento</Label>
            <Textarea
              id="cancel-reason"
              rows={4}
              value={cancelReason}
              onChange={(event) => setCancelReason(event.target.value)}
            />
          </div>

          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setCancelOpen(false)}>
              Fechar
            </Button>
            <Button
              type="button"
              variant="destructive"
              disabled={!selectedRequest || !cancelReason.trim() || submitting === `request:${selectedRequest?.id}:cancel`}
              onClick={() => {
                if (!selectedRequest) return;
                void handleAction(
                  `request:${selectedRequest.id}:cancel`,
                  route('financeiro.fiscal-document-requests.mark-cancelled', selectedRequest.id),
                  { reason: cancelReason.trim() },
                  'Pedido cancelado/anulado com sucesso.',
                  () => setCancelOpen(false),
                );
              }}
            >
              Confirmar anulacao
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={detailsOpen} onOpenChange={setDetailsOpen}>
        <DialogContent className="max-w-3xl">
          <DialogHeader>
            <DialogTitle>Detalhes do pedido fiscal</DialogTitle>
            <DialogDescription>Consulta operacional do pedido e das ligacoes internas associadas.</DialogDescription>
          </DialogHeader>

          {selectedRequest ? (
            <div className="grid gap-4 py-2 sm:grid-cols-2">
              <div className="space-y-3">
                <DetailItem label="Cliente" value={getCustomerLabel(selectedRequest)} />
                <DetailItem label="NIF" value={selectedRequest.customer_tax_number || selectedRequest.user?.nif || '—'} />
                <DetailItem label="Email" value={selectedRequest.customer_email || selectedRequest.user?.email || '—'} />
                <DetailItem label="Morada" value={selectedRequest.customer_address || selectedRequest.user?.morada || '—'} multiline />
                <DetailItem label="Valor" value={formatCurrency(selectedRequest.amount)} />
                <DetailItem label="Origem" value={getRequestOriginLabel(selectedRequest)} />
                <DetailItem label="Descricao" value={selectedRequest.description || '—'} multiline />
                <DetailItem label="Referencia interna" value={selectedRequest.internal_reference || '—'} />
              </div>

              <div className="space-y-3">
                <DetailItem
                  label="Fatura associada"
                  value={selectedRequest.invoice?.id
                    ? `${selectedRequest.invoice.id} · ${selectedRequest.invoice.numero_recibo || selectedRequest.invoice.referencia_pagamento || 'sem referencia'}`
                    : '—'}
                  multiline
                />
                <DetailItem
                  label="Extrato bancario associado"
                  value={(selectedRequest.bankStatement || selectedRequest.bank_statement)?.id
                    ? `${(selectedRequest.bankStatement || selectedRequest.bank_statement)?.id} · ${(selectedRequest.bankStatement || selectedRequest.bank_statement)?.referencia || (selectedRequest.bankStatement || selectedRequest.bank_statement)?.descricao || 'sem referencia'}`
                    : '—'}
                  multiline
                />
                <DetailItem
                  label="Conciliacao associada"
                  value={(selectedRequest.mapaConciliacao || selectedRequest.mapa_conciliacao)?.id
                    ? `${(selectedRequest.mapaConciliacao || selectedRequest.mapa_conciliacao)?.id} · ${formatCurrency((selectedRequest.mapaConciliacao || selectedRequest.mapa_conciliacao)?.valor_conciliado || null)}`
                    : '—'}
                  multiline
                />
                <DetailItem label="Notas" value={selectedRequest.notes || '—'} multiline />
                <DetailItem
                  label={selectedRequest.status === 'cancelled' ? 'Motivo do cancelamento' : 'Erro'}
                  value={selectedRequest.last_error || '—'}
                  multiline
                />
                <DetailItem label="Documento externo" value={selectedRequest.external_document_number || '—'} />
                <DetailItem label="URL externa" value={selectedRequest.external_document_url || '—'} multiline />
              </div>

              <div className="sm:col-span-2">
                <Label className="text-xs uppercase tracking-wide text-muted-foreground">Metadados</Label>
                <div className="mt-1 rounded-md border bg-muted/30 p-3 text-xs text-foreground">
                  <pre className="whitespace-pre-wrap break-all">
                    {selectedRequest.metadata ? JSON.stringify(selectedRequest.metadata, null, 2) : 'Sem metadados.'}
                  </pre>
                </div>
              </div>
            </div>
          ) : null}

          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setDetailsOpen(false)}>
              Fechar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

function DetailItem({ label, value, multiline = false }: { label: string; value: string; multiline?: boolean }) {
  return (
    <div>
      <Label className="text-xs uppercase tracking-wide text-muted-foreground">{label}</Label>
      <div className={multiline ? 'mt-1 whitespace-pre-wrap text-sm text-foreground' : 'mt-1 text-sm text-foreground'}>
        {value}
      </div>
    </div>
  );
}
