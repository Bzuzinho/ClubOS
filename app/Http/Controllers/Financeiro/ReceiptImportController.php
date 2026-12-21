<?php

namespace App\Http\Controllers\Financeiro;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\ReceiptImportBatch;
use App\Models\ReceiptImportItem;
use App\Models\User;
use App\Services\Financeiro\PaidReceiptLinkService;
use App\Services\Financeiro\ReceiptCommitService;
use App\Services\Financeiro\ReceiptImportService;
use App\Services\Financeiro\ReceiptMatchingService;
use App\Services\Members\MemberIdentityDisplayResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ReceiptImportController extends Controller
{
    public function __construct(
        private readonly PaidReceiptLinkService $paidLinks,
        private readonly ReceiptImportService $receiptImportService,
        private readonly ReceiptMatchingService $receiptMatchingService,
        private readonly ReceiptCommitService $receiptCommitService,
        private readonly MemberIdentityDisplayResolver $identityResolver,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', ReceiptImportBatch::class);

        $data = $request->validate([
            'recovery' => ['sometimes', 'boolean'],
            'cross' => ['sometimes', 'boolean'],
            'observe' => ['sometimes', 'boolean'],
            'status' => ['nullable', 'string', 'max:30'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'batch_id' => ['nullable', 'uuid', 'exists:receipt_import_batches,id'],
            'paid_user_id' => ['sometimes', 'uuid'],
            'include_options' => ['nullable', 'boolean'],
        ]);

        if (($data['observe'] ?? false) || ($data['recovery'] ?? false)) {
            abort_unless(app(\App\Services\AccessControl\AdministratorAuthority::class)->isAdministrator($request->user()), 403);
            $service = ($data['recovery'] ?? false)
                ? \App\Services\Financeiro\RecoveryObservation::class
                : \App\Services\Financeiro\Wintouch\DocumentObservation::class;
            $report = app($service)
                ->report($data['from'] ?? null, $data['to'] ?? null);

            if (!empty($data['cross']) && !empty($data['observe']) && empty($data['recovery'])) {
                $report = app(\App\Services\Financeiro\Wintouch\ReceiptCrossCheck::class)
                    ->analyse($report, $data['from'] ?? null, $data['to'] ?? null);
                $matched = collect($report['rows'])->whereNotNull('plan')->pluck('plan.bank');
                $covered = collect($report['rows'])->whereNotNull('plan')->pluck('plan.invoices')->flatten();
                $recovery = app(\App\Services\Financeiro\RecoveryObservation::class)
                    ->report($data['from'] ?? null, $data['to'] ?? null);
                $report['pending'] = collect($recovery['items'])
                    ->reject(fn ($item) => $item['kind'] === 'bank' ? $matched->contains($item['id']) : $covered->contains($item['id']))
                    ->values();
            }

            return response()->json($report)->header('Cache-Control', 'private, no-store');
        }

        if (isset($data['paid_user_id'])) {
            $this->authorize('create', ReceiptImportBatch::class);
            $this->paidLinks->authorize($request->user());

            return response()->json(['invoices' => $this->paidLinks->candidates($data['paid_user_id'])]);
        }

        $query = ReceiptImportBatch::query()
            ->with([
                'creator:id,nome_completo,name',
                'committer:id,nome_completo,name',
                'items.user:id,nome_completo,numero_socio,nif',
                'items.invoice:id,user_id,mes,tipo,valor_total,valor_em_aberto,estado_pagamento,numero_recibo',
                'items.bankStatement:id,data_movimento,descricao,valor,conciliado,valor_conciliado,valor_por_conciliar,conciliacao_status,conta',
            ])
            ->when(!empty($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->orderByDesc('created_at')->orderByDesc('id');

        if (!empty($data['batch_id'])) {
            $query->whereKey($data['batch_id']);
        } else {
            if (isset($data['from'], $data['to'])) {
                $query->whereHas('items', fn ($items) => $items->where(fn ($q) => $q
                    ->whereNull('recibo_emitido_em')
                    ->orWhere(fn ($d) => $d->whereDate('recibo_emitido_em', '>=', $data['from'])
                        ->whereDate('recibo_emitido_em', '<=', $data['to']))));
            }
            $totalBatches = (clone $query)->count();
            $query->forPage($data['page'] ?? 1, 10);
        }

        $batches = $query->get()->map(fn (ReceiptImportBatch $batch) => $this->serializeBatch($batch));

        $payload = [
            'batches' => $batches,
            'total_batches' => $totalBatches ?? $batches->count(),
            'latest_batch_id' => $batches->first()['id'] ?? null,
        ];

        if ((bool) ($data['include_options'] ?? false)) {
            $payload['users'] = User::query()
                ->with('dadosPessoais:id,user_id,nome_completo')
                ->select('id', 'numero_socio', 'name')
                ->orderByRaw('COALESCE(nome_completo, name)')
                ->get()
                ->map(fn (User $user): array => [
                    'id' => $user->id,
                    'numero_socio' => $user->numero_socio,
                    'nome_completo' => $this->identityResolver->displayName($user),
                ])
                ->values()
                ->all();

            $payload['families'] = \App\Models\Familia::query()->where('ativo', true)
                ->with('members:id')->get(['id', 'nome'])
                ->map(fn ($family) => [
                    'id' => $family->id, 'name' => $family->nome, 'members' => $family->members->modelKeys(),
                ]);

            $payload['invoices'] = Invoice::query()
                ->select('id', 'user_id', 'tipo', 'mes', 'valor_total', 'valor_em_aberto', 'estado_pagamento')
                ->whereIn('estado_pagamento', ['pendente', 'vencido', 'parcial'])
                ->orderByDesc('data_vencimento')
                ->get()
                ->map(function (Invoice $invoice): array {
                    return [
                        'id' => $invoice->id,
                        'user_id' => $invoice->user_id,
                        'tipo' => $invoice->tipo,
                        'mes' => $invoice->mes,
                        'valor_total' => (float) $invoice->valor_total,
                        'valor_em_aberto' => $invoice->valor_em_aberto !== null ? (float) $invoice->valor_em_aberto : null,
                        'estado_pagamento' => $invoice->estado_pagamento,
                    ];
                })
                ->values()
                ->all();
        }

        return response()->json($payload);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', ReceiptImportBatch::class);

        $data = $request->validate([
            'pdf_file' => ['nullable', 'file', 'mimetypes:application/pdf', 'max:10240', 'prohibits:zip_file'],
            'zip_file' => ['nullable', 'file', 'mimetypes:application/zip,application/x-zip-compressed'],
            'use_pending_directory' => ['nullable', 'boolean'],
            'pending_directory' => ['nullable', 'string', 'max:255'],
        ]);

        $actor = $request->user();
        $usePendingDirectory = (bool) ($data['use_pending_directory'] ?? false);
        $zipFile = $request->file('zip_file');

        if (! $usePendingDirectory && $zipFile === null && !$request->hasFile('pdf_file')) {
            throw ValidationException::withMessages([
                'pdf_file' => ['nullable', 'file', 'mimetypes:application/pdf', 'max:10240', 'prohibits:zip_file'],
            'zip_file' => 'Envie um PDF ou um ZIP, ou selecione a pasta pendente.',
            ]);
        }

        if ($usePendingDirectory) {
            $batch = $this->receiptImportService->createBatchFromPendingDirectory(
                $data['pending_directory'] ?? null,
                $actor,
            );
        } elseif ($pdf = $request->file('pdf_file')) {
            $batch = $this->receiptImportService->createBatchFromPayloads([
                ['name' => pathinfo($pdf->getClientOriginalName(), PATHINFO_FILENAME).'.pdf', 'contents' => $pdf->get()],
            ], $actor);
        } else {
            $batch = $this->receiptImportService->createBatchFromZip(
                $zipFile,
                $actor,
            );
        }

        return response()->json([
            'batch' => $this->serializeBatch($batch),
        ], 201);
    }

    public function updateItem(Request $request, ReceiptImportItem $item): JsonResponse
    {
        $this->authorize('update', $item);

        $data = $request->validate([
            'user_id' => ['nullable', 'uuid', 'exists:users,id'],
            'family_id' => ['nullable', 'uuid', 'exists:familias,id'],
            'amounts' => ['sometimes', 'array', 'max:50'],
            'amounts.*' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'link_paid' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1500'],
            'invoice_ids' => ['sometimes', 'array', 'list', 'max:50'],
            'invoice_ids.*' => ['required', 'uuid', 'distinct', 'exists:invoices,id'],
            'invoice_id' => ['nullable', 'uuid', 'exists:invoices,id'],
            'bank_statement_id' => ['nullable', 'uuid', 'exists:bank_statements,id'],
            'numero_recibo' => ['nullable', 'string', 'max:255'],
            'recibo_emitido_em' => ['nullable', 'date'],
            'reviewed_amount' => ['sometimes', 'required', 'decimal:0,2', 'gt:0', 'max:99999999.99', 'numeric'],
            'rematch' => ['nullable', 'boolean'],
        ]);

        if (!empty($data['link_paid']) || ($item->metadata['link_paid'] ?? false)) {
            $this->paidLinks->authorize($request->user());
        }
        if (!empty($data['link_paid'])) {
            if (count($data['invoice_ids'] ?? []) !== 1) {
                throw ValidationException::withMessages(['invoice_ids' => 'Escolha uma única operação paga.']);
            }
        }
        $data['reviewed_by'] = $request->user()->id;
        $item = $this->receiptMatchingService->rematchItem($item, $data);

        return response()->json([
            'item' => $this->serializeItem($item->fresh(['user', 'invoice', 'bankStatement'])),
        ]);
    }

    public function commit(Request $request, ReceiptImportBatch $batch): JsonResponse
    {
        $this->authorize('commit', $batch);

        $data = $request->validate([
            'reviews' => ['sometimes', 'array'],
            'reviews.*' => ['string', 'size:64'],
            'link_ids' => ['sometimes', 'array', 'list'],
            'link_ids.*' => ['uuid', 'distinct'],
            'send_group_ids' => ['sometimes', 'array', 'list'],
            'send_group_ids.*' => ['uuid', 'distinct'],
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['uuid', 'exists:receipt_import_items,id'],
        ]);

        $batch = $this->receiptCommitService->commitItems($batch, $data['item_ids'], $request->user(), $data['link_ids'] ?? [], $data['reviews'] ?? null, $data['send_group_ids'] ?? []);

        foreach (['financeiro:index', 'financeiro:fiscal_requests', 'financeiro:faturas'] as $key) {
            \Illuminate\Support\Facades\Cache::forget($key);
        }

        return response()->json([
            'batch' => $this->serializeBatch($batch),
        ]);
    }

    public function preview(Request $request, ReceiptImportItem $item)
    {
        $this->authorize('view', $item);

        abort_unless(Storage::disk('local')->exists($item->storage_path), 404);

        $absolutePath = storage_path('app/'.$item->storage_path);
        $headers = ['Content-Type' => 'application/pdf'];

        if ($request->boolean('download')) {
            return response()->download($absolutePath, $item->file_name, $headers);
        }

        return response()->file($absolutePath, $headers);
    }

    private function serializeBatch(ReceiptImportBatch $batch): array
    {
        return [
            'id' => $batch->id,
            'source_type' => $batch->source_type,
            'source_name' => $batch->source_name,
            'source_path' => $batch->source_path,
            'status' => $batch->status,
            'items_count' => (int) $batch->items_count,
            'processed_count' => (int) $batch->processed_count,
            'imported_count' => (int) $batch->imported_count,
            'notes' => $batch->notes,
            'created_at' => optional($batch->created_at)?->toIso8601String(),
            'committed_at' => optional($batch->committed_at)?->toIso8601String(),
            'creator' => $batch->creator ? [
                'id' => $batch->creator->id,
                'nome_completo' => $batch->creator->nome_completo ?? $batch->creator->name,
            ] : null,
            'committer' => $batch->committer ? [
                'id' => $batch->committer->id,
                'nome_completo' => $batch->committer->nome_completo ?? $batch->committer->name,
            ] : null,
            'items' => $batch->items->map(fn (ReceiptImportItem $item) => $this->serializeItem($item))->values()->all(),
        ];
    }

    private function serializeItem(ReceiptImportItem $item): array
    {
        $linkPaid = $item->metadata['link_paid'] ?? false;
        $available = $item->bankStatement?->availableForReceipt() ?? 0.0;
        $ready = (float) $item->valor > 0 && $item->user_id && $item->invoice_id && ($linkPaid ? $item->recibo_emitido_em : $available >= (float) $item->valor) && $item->numero_recibo
            && !in_array($item->status, [ReceiptImportItem::STATUS_DUPLICATE, ReceiptImportItem::STATUS_FAILED, ReceiptImportItem::STATUS_IMPORTED], true);

        return [
            'id' => $item->id,
            'batch_id' => $item->batch_id,
            'user_id' => $item->user_id,
            'invoice_id' => $item->invoice_id,
            'family_id' => $item->metadata['family_id'] ?? null,
            'owners' => $item->metadata['owners'] ?? [],
            'amounts' => $item->metadata['amounts'] ?? [],
            'review_hash' => $item->reviewHash(),
            'link_paid' => $linkPaid,
            'paid_group' => $item->metadata['paid_group'] ?? null,
            'notes' => $item->metadata['review_notes'] ?? null,
            'invoice_ids' => $item->metadata['invoice_ids'] ?? array_values(array_filter([$item->invoice_id])),
            'bank_statement_id' => $item->bank_statement_id,
            'status' => $item->status,
            'display_status' => $item->status === ReceiptImportItem::STATUS_IMPORTED ? 'imported' : ($ready ? 'ready' : $item->status),
            'confidence_score' => (float) $item->confidence_score,
            'file_name' => $item->file_name,
            'storage_path' => $item->storage_path,
            'numero_recibo' => $item->numero_recibo,
            'recibo_emitido_em' => optional($item->recibo_emitido_em)?->toDateString(),
            'valor' => $item->valor !== null ? (float) $item->valor : null,
            'extracted_name' => $item->extracted_name,
            'extracted_nif' => $item->extracted_nif,
            'extracted_member_number' => $item->extracted_member_number,
            'extracted_email' => $item->extracted_email,
            'extracted_period_label' => $item->extracted_period_label,
            'match_candidates' => $item->match_candidates,
            'failure_reason' => $item->failure_reason,
            'is_ready' => $ready,
            'preview_url' => route('financeiro.receipt-imports.items.preview', $item),
            'user' => $item->user ? [
                'id' => $item->user->id,
                'nome_completo' => $item->user->nome_completo,
                'numero_socio' => $item->user->numero_socio,
                'nif' => $item->user->nif,
            ] : null,
            'invoice' => $item->invoice ? [
                'id' => $item->invoice->id,
                'tipo' => $item->invoice->tipo,
                'mes' => $item->invoice->mes,
                'valor_total' => (float) $item->invoice->valor_total,
                'valor_em_aberto' => (float) ($item->invoice->valor_em_aberto ?? $item->invoice->valor_total),
                'estado_pagamento' => $item->invoice->estado_pagamento,
                'numero_recibo' => $item->invoice->numero_recibo,
            ] : null,
            'bank_statement' => $item->bankStatement ? [
                'id' => $item->bankStatement->id,
                'data_movimento' => optional($item->bankStatement->data_movimento)?->toDateString(),
                'descricao' => $item->bankStatement->descricao,
                'valor' => (float) $item->bankStatement->valor,
                'conta' => $item->bankStatement->conta,
                'valor_conciliado' => (float) ($item->bankStatement->valor_conciliado ?? 0),
                'valor_por_conciliar' => $available,
                'conciliacao_status' => $item->bankStatement->conciliacao_status,
            ] : null,
        ];
    }
}