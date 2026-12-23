<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\FiscalDocumentRequest;
use App\Models\Payment;
use App\Models\PaymentAllocation;

/** Dashboard projection of the canonical payment review state, never a second queue. */
final class GroupedFiscalReviewOverview
{
    public function read(int $page = 1): array
    {
        $payments = Payment::query()->confirmed()
            ->whereNotNull('bank_statement_id')
            ->whereNull('metadata->receipt_import_item_id')
            ->where('metadata->grouped_fiscal_issue->state', 'needs_review')
            ->with(['user:id,name,nome_completo', 'family:id,nome', 'bankStatement:id,data_movimento'])
            ->orderBy('payment_date')->orderBy('id')
            ->paginate(5, ['*'], 'fiscal_review_page', max(1, $page));

        $allocations = PaymentAllocation::query()->confirmed()->whereIn('payment_id', $payments->pluck('id'))
            ->whereNotNull('invoice_id')->get(['payment_id', 'invoice_id'])->groupBy('payment_id');
        $requests = FiscalDocumentRequest::query()->whereIn('invoice_id', $allocations->flatten(1)->pluck('invoice_id')->unique())
            ->where('provider', FiscalDocumentRequest::PROVIDER_WINTOUCH)
            ->whereIn('document_type', ['receipt', 'invoice_receipt'])
            ->whereIn('status', ['pending', 'in_progress', 'error_data', 'api_error'])
            ->whereNull('issued_at')->whereNull('external_document_id')
            ->where(fn ($query) => $query->whereNull('external_document_number')->orWhere('external_document_number', ''))
            ->orderBy('id')->get(['id', 'invoice_id', 'bank_statement_id'])->groupBy('invoice_id');

        $items = $payments->getCollection()->map(function (Payment $payment) use ($allocations, $requests): array {
            $request = $allocations->get($payment->id, collect())->pluck('invoice_id')
                ->flatMap(fn ($id) => $requests->get($id, collect()))
                ->filter(fn ($row) => ! $row->bank_statement_id || $row->bank_statement_id === $payment->bank_statement_id)
                ->sortBy('id')->first();
            $issue = data_get($payment->metadata, 'grouped_fiscal_issue', []);
            $reason = $issue['reason'] ?? null;
            $beforeSubmission = $reason === 'approval_changed_before_submission' && ($issue['attempts'] ?? null) === 0
                && blank($issue['key'] ?? null) && blank($issue['token'] ?? null) && blank($issue['fingerprint'] ?? null);
            [$title, $why, $action] = match (true) {
                $beforeSubmission => ['Composição fiscal alterada', 'Os dados mudaram antes do pedido de emissão.', 'Rever e confirmar a composição. O sistema retoma a emissão quando autorizada.'],
                $reason === 'archive_unavailable' => ['Original fiscal por arquivar', 'Não foi possível arquivar o documento após as tentativas previstas.', 'Verificar o original existente. Não emitir outro recibo.'],
                $reason === 'original_or_approval_mismatch' => ['Documento fiscal divergente', 'O documento devolvido não corresponde à composição aprovada ou os dados mudaram.', 'Conferir o documento e o pagamento antes de qualquer emissão.'],
                default => ['Emissão por confirmar', 'Não foi possível confirmar a conclusão da emissão em segurança.', 'Verificar se o recibo já existe na Wintouch. Não emitir outro sem confirmação.'],
            };

            return [
                'payment_id' => $payment->id,
                'title' => $title,
                'entity' => $payment->family?->nome ?? $payment->user?->nome_completo ?? $payment->user?->name ?? 'Titular por identificar',
                'amount_cents' => (int) round((float) $payment->amount * 100),
                'date' => $payment->payment_date?->toDateString(),
                'reason' => $why,
                'action' => $action,
                'priority' => $beforeSubmission ? 'normal' : 'urgent',
                'url' => $request
                    ? route('financeiro.index', ['tab' => 'emissao-fiscal', 'fiscal_request' => $request->id])
                    : route('financeiro.index', ['tab' => 'banco', 'bank_statement_id' => $payment->bank_statement_id, 'bank_date' => $payment->bankStatement?->data_movimento?->toDateString()]),
            ];
        })->values()->all();

        return [
            'total' => $payments->total(),
            'items' => $items,
            'previous_url' => $payments->currentPage() > 1 ? route('dashboard', ['mode' => 'admin', 'fiscal_review_page' => $payments->currentPage() - 1]) : null,
            'next_url' => $payments->hasMorePages() ? route('dashboard', ['mode' => 'admin', 'fiscal_review_page' => $payments->currentPage() + 1]) : null,
        ];
    }
}
