<?php

namespace App\Services\Logistica;

use App\Models\LogisticsRequest;
use App\Models\User;
use App\Services\Financeiro\MaterialSaleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceLogisticsRequestAction
{
    public function __construct(
        private readonly LogisticsRequestCostCenterResolver $costCenterResolver,
        private readonly MaterialSaleService $sales,
    ) {
    }

    public function execute(LogisticsRequest $request, array $payload = [], ?User $actor = null): LogisticsRequest
    {
        return DB::transaction(function () use ($request, $payload, $actor) {
            $request = LogisticsRequest::query()
                ->whereKey($request->id)
                ->lockForUpdate()
                ->with(['items', 'requester'])
                ->firstOrFail();

            if (!in_array($request->status, ['approved', 'invoiced', 'delivered'], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Apenas requisições aprovadas ou entregues podem ser faturadas.',
                ]);
            }

            if (empty($request->requester_user_id)) {
                throw ValidationException::withMessages([
                    'requester_user_id' => 'A requisição não tem utilizador associado para faturação.',
                ]);
            }

            $issueDate = $payload['data_emissao'] ?? now()->toDateString();
            $dueDate = $payload['data_vencimento'] ?? now()->addDays(15)->toDateString();
            $centroCustoId = $this->costCenterResolver->resolveForRequester($request->requester_user_id);

            $invoice = $this->sales->prepare('logistics_request', $request->id, $request->financial_invoice_id, [
                'user_id' => $request->requester_user_id,
                'data_fatura' => $issueDate,
                'data_emissao' => $issueDate,
                'data_vencimento' => $dueDate,
                'valor_total' => $request->total_amount,
                'centro_custo_id' => $centroCustoId,
                'observacoes' => $payload['observacoes'] ?? 'Venda de material por requisição logística.',
            ], $request->items->map(fn ($item) => [
                'descricao' => $item->article_name_snapshot,
                'quantidade' => $item->quantity,
                'valor_unitario' => $item->unit_price,
                'total_linha' => $item->line_total,
                'produto_id' => $item->article_id,
            ]));

            $request->update([
                'status' => $request->status === 'delivered' ? 'delivered' : 'invoiced',
                'financial_invoice_id' => $invoice->id,
            ]);

            $this->sales->publish($invoice);

            return $request->fresh(['items', 'financialInvoice', 'requester']);
        });
    }
}
