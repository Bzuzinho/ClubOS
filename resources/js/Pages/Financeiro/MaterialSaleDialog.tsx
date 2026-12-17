import { useState } from 'react';
import { Button } from '@/Components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';
import { router } from '@inertiajs/react';
import { format } from 'date-fns';
import { toast } from 'sonner';
import { fetchFinanceiro } from './request';
import type { MovimentoFinanceiro, PaymentMethod } from './types';

const euro = (value: number | null | undefined) => new Intl.NumberFormat('pt-PT', { style: 'currency', currency: 'EUR' }).format(Number(value ?? 0));

export function MaterialSaleDialog({ sale, paymentMethods, onClose, onChanged }: {
  sale: MovimentoFinanceiro;
  paymentMethods: PaymentMethod[];
  onClose: () => void;
  onChanged: () => void;
}) {
  const material = sale.material_sale!;
  const request = material.fiscal_request;
  const manualMethods = paymentMethods.filter(method => method.ativo && !method.requer_linha_bancaria);
  const [method, setMethod] = useState(manualMethods[0]?.codigo ?? '');
  const [amount, setAmount] = useState(String(sale.valor_em_aberto ?? 0));
  const [date, setDate] = useState(format(new Date(), 'yyyy-MM-dd'));
  const [receiptDate, setReceiptDate] = useState(request?.issued_at?.slice(0, 10) ?? format(new Date(), 'yyyy-MM-dd'));
  const [receipt, setReceipt] = useState(sale.numero_recibo ?? request?.external_document_number ?? '');
  const [pdf, setPdf] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const isPaid = sale.estado_pagamento === 'pago';
  const open = Number(sale.valor_em_aberto ?? 0);
  const canPay = open > 0 && sale.estado_pagamento !== 'cancelado';
  const numericAmount = Number(amount);
  const validPayment = !!method && !!date && Number.isFinite(numericAmount) && numericAmount > 0 && numericAmount <= open && Math.abs(numericAmount * 100 - Math.round(numericAmount * 100)) < 0.00001;

  const run = async (action: () => Promise<unknown>, message: string) => {
    if (busy) return;
    setBusy(true);
    try {
      await action();
      toast.success(message);
      onChanged();
      onClose();
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Não foi possível concluir a operação.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={value => { if (!value && !busy) onClose(); }}>
      <DialogContent className="max-w-xl max-h-[85dvh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Venda de equipamento</DialogTitle>
          <DialogDescription>{sale.user_name || sale.nome_manual || 'Venda de material'} · {material.origin_label}</DialogDescription>
        </DialogHeader>
        <div className="grid grid-cols-3 gap-2 rounded-md border p-3 text-sm">
          <div>Total<div className="font-semibold">{euro(sale.valor_total)}</div></div>
          <div>Pago<div className="font-semibold">{euro(sale.valor_pago)}</div></div>
          <div>Em aberto<div className="font-semibold">{euro(open)}</div></div>
        </div>
        <div className="divide-y rounded-md border">
          {material.items.map(item => (
            <div key={item.id} className="flex items-start justify-between gap-3 p-3 text-sm">
              <div className="min-w-0 break-words">{item.description}<div className="text-xs text-muted-foreground">{item.quantity} × {euro(item.unit_price)}</div></div>
              <span className="shrink-0 font-medium">{euro(item.total)}</span>
            </div>
          ))}
        </div>
        <div className="text-sm space-y-1">
          <div>Emissão: {sale.data_emissao} · Vencimento: {sale.data_vencimento}</div>
          {sale.observacoes && <p className="break-words text-muted-foreground">{sale.observacoes}</p>}
          {material.origin_url && <Button variant="outline" onClick={() => router.visit(material.origin_url!)} disabled={busy}>Abrir origem / editar ou apagar</Button>}
          <p className="text-xs text-muted-foreground">As correções e a eliminação são feitas na origem. Se houver pagamento ou recibo, a eliminação direta é bloqueada.</p>
        </div>
        {canPay && <section className="space-y-3 border-t pt-3">
          <h3 className="font-medium">Registar pagamento manual</h3>
          {manualMethods.length > 0 ? <>
            <div className="grid grid-cols-2 gap-3">
              <div><Label htmlFor="sale-payment-amount">Valor (€)</Label><Input id="sale-payment-amount" type="number" step="0.01" min="0.01" max={open} value={amount} onChange={event => setAmount(event.target.value)} /></div>
              <div><Label htmlFor="sale-payment-date">Data</Label><Input id="sale-payment-date" type="date" value={date} onChange={event => setDate(event.target.value)} /></div>
            </div>
            <Label>Método de pagamento</Label>
            <Select value={method} onValueChange={setMethod}><SelectTrigger aria-label="Método de pagamento"><SelectValue /></SelectTrigger><SelectContent>{manualMethods.map(option => <SelectItem key={option.id} value={option.codigo}>{option.nome}</SelectItem>)}</SelectContent></Select>
            <Button disabled={busy || !validPayment} onClick={() => run(() => fetchFinanceiro(route('financeiro.payments.allocate'), {
              method: 'POST', body: { amount: numericAmount, payment_date: date, method, allocations: [{ invoice_id: sale.invoice_id, amount: numericAmount }] }, fallbackMessage: 'Erro ao registar pagamento',
            }), 'Pagamento registado.')}>Confirmar pagamento</Button>
          </> : <p className="text-sm text-muted-foreground">Não existem métodos manuais ativos.</p>}
          <p className="text-xs text-muted-foreground">Para pagamentos bancários, utilize Financeiro → Banco.</p>
        </section>}
        <section className="space-y-3 border-t pt-3">
          <h3 className="font-medium">Recibo</h3>
          {sale.numero_recibo && <p className="text-sm">N.º {sale.numero_recibo}</p>}
          {material.receipt_url ? <Button variant="outline" asChild><a href={material.receipt_url}>Descarregar PDF</a></Button> : isPaid && request ? <>
            <div><Label htmlFor="sale-receipt-number">Número do recibo já emitido</Label><Input id="sale-receipt-number" value={receipt} readOnly={Boolean(sale.numero_recibo || request.external_document_number)} onChange={event => setReceipt(event.target.value)} /></div>
            {request.status !== 'issued' && <div><Label htmlFor="sale-receipt-date">Data de emissão</Label><Input id="sale-receipt-date" type="date" value={receiptDate} onChange={event => setReceiptDate(event.target.value)} /></div>}
            <div><Label htmlFor="sale-receipt-pdf">PDF do recibo (até 10 MB)</Label><Input id="sale-receipt-pdf" accept="application/pdf,.pdf" type="file" onChange={event => setPdf(event.target.files?.[0] ?? null)} /></div>
            <Button disabled={busy || !receipt.trim() || !pdf || !receiptDate} onClick={() => run(() => {
              const form = new FormData();
              form.append('external_document_number', receipt.trim());
              if (request.status !== 'issued') form.append('issued_at', receiptDate);
              if (pdf) form.append('receipt_pdf', pdf);
              return fetchFinanceiro(route('financeiro.fiscal-document-requests.mark-issued', request.id), { method: 'POST', body: form, fallbackMessage: 'Erro ao anexar recibo' });
            }, 'Recibo anexado.')}>Anexar recibo emitido</Button>
            <p className="text-xs text-muted-foreground">Apenas para recibos efetivamente emitidos no sistema fiscal. Não cria outro pagamento.</p>
          </> : <p className="text-sm text-muted-foreground">{isPaid ? 'Consulte a Emissão Fiscal ou a Importação de Recibos para regularizar o documento.' : 'O recibo fica disponível após a liquidação integral.'}</p>}
        </section>
        <DialogFooter><Button variant="outline" onClick={onClose} disabled={busy}>Fechar</Button></DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
