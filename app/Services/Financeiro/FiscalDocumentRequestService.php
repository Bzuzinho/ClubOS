<?php

namespace App\Services\Financeiro;

use App\Models\FiscalDocumentRequest;
use App\Models\Invoice;
use App\Services\Members\MemberFiscalDataResolver;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FiscalDocumentRequestService
{
    public const INVOICE_STATUS_CHANGE_BLOCK_MESSAGE = 'Esta fatura já tem documento fiscal emitido. Para reabrir é necessário anular/cancelar o documento fiscal.';

    public const DELETE_WITH_DOCUMENT_MESSAGE = 'Nao e possivel apagar um pedido com documento fiscal externo registado. Deve ser cancelado/anulado.';

    public const CANCEL_WITHOUT_DOCUMENT_MESSAGE = 'So e possivel cancelar/anular pedidos com documento fiscal externo registado.';

    public function __construct(
        private readonly MemberFiscalDataResolver $memberFiscalDataResolver,
        private readonly FiscalDocumentRequestGuardService $guard,
    ) {}

    public function findActiveForInvoice($invoice, ?string $provider = null, ?string $documentType = null): ?FiscalDocumentRequest
    {
        $invoiceId = $invoice instanceof Invoice ? $invoice->id : $invoice;

        $query = FiscalDocumentRequest::query()
            ->where('invoice_id', $invoiceId)
            ->where('provider', $provider ?? config('fiscal.provider', FiscalDocumentRequest::PROVIDER_WINTOUCH))
            ->whereIn('status', [
                FiscalDocumentRequest::STATUS_PENDING,
                FiscalDocumentRequest::STATUS_IN_PROGRESS,
                FiscalDocumentRequest::STATUS_ISSUED,
            ]);

        if ($documentType !== null) {
            $query->where('document_type', $documentType);
        }

        return $query->latest('created_at')->first();
    }

    public function syncInvoicePaymentStatus(Invoice $invoice, ?string $previousStatus = null, array $options = []): ?FiscalDocumentRequest
    {
        $invoice = $invoice->loadMissing(['user', 'items']);

        if ($invoice->estado_pagamento === 'pago' && ($invoice->receipt_import_item_id || filled($invoice->numero_recibo) || $invoice->recibo_emitido_em)) {
            return null;
        }

        if ($invoice->estado_pagamento === 'pago') {
            return $this->createFromInvoice($invoice, $options);
        }

        if ($previousStatus === 'pago') {
            $this->deletePendingForInvoice($invoice);
        }

        return null;
    }

    public function ensureInvoiceStatusCanChangeFromPaid(Invoice $invoice, ?string $nextStatus): void
    {
        if ($invoice->getOriginal('estado_pagamento') !== 'pago' || $nextStatus === 'pago') {
            return;
        }

        if ($this->invoiceHasRegisteredDocument($invoice) && ! $this->invoiceFiscalReversalIsComplete($invoice)) {
            throw ValidationException::withMessages([
                'estado_pagamento' => self::INVOICE_STATUS_CHANGE_BLOCK_MESSAGE,
            ]);
        }
    }

    public function invoiceFiscalReversalIsComplete(Invoice $invoice): bool
    {
        $registeredOriginals = FiscalDocumentRequest::query()
            ->where('invoice_id', $invoice->id)
            ->where('document_type', '!=', FiscalDocumentRequest::DOCUMENT_TYPE_CREDIT_NOTE)
            ->where(function ($query): void {
                $query->whereNotNull('external_document_number')->where('external_document_number', '!=', '')
                    ->orWhereNotNull('external_document_id')->where('external_document_id', '!=', '');
            })
            ->get();

        if ($registeredOriginals->isEmpty() || $registeredOriginals->contains(
            fn (FiscalDocumentRequest $request): bool => $request->status !== FiscalDocumentRequest::STATUS_CANCELLED,
        )) {
            return false;
        }

        return FiscalDocumentRequest::query()
            ->where('invoice_id', $invoice->id)
            ->where('document_type', FiscalDocumentRequest::DOCUMENT_TYPE_CREDIT_NOTE)
            ->where('status', FiscalDocumentRequest::STATUS_ISSUED)
            ->where(function ($query): void {
                $query->whereNotNull('external_document_number')->where('external_document_number', '!=', '')
                    ->orWhereNotNull('external_document_id')->where('external_document_id', '!=', '');
            })
            ->exists();
    }

    public function invoiceHasRegisteredDocument($invoice): bool
    {
        $invoiceId = $invoice instanceof Invoice ? $invoice->id : $invoice;

        if (Invoice::query()->whereKey($invoiceId)->whereNotNull('receipt_import_item_id')->exists()) {
            return true;
        }

        return FiscalDocumentRequest::query()
            ->where('invoice_id', $invoiceId)
            ->where(function ($query): void {
                $query
                    ->where(function ($numberQuery): void {
                        $numberQuery
                            ->whereNotNull('external_document_number')
                            ->where('external_document_number', '!=', '');
                    })
                    ->orWhere(function ($idQuery): void {
                        $idQuery
                            ->whereNotNull('external_document_id')
                            ->where('external_document_id', '!=', '');
                    });
            })
            ->exists();
    }

    public function deletePendingForInvoice($invoice): int
    {
        $invoiceId = $invoice instanceof Invoice ? $invoice->id : $invoice;

        return FiscalDocumentRequest::query()
            ->where('invoice_id', $invoiceId)
            ->where('status', '!=', FiscalDocumentRequest::STATUS_CANCELLED)
            ->where(function ($query): void {
                $query
                    ->whereNull('external_document_number')
                    ->orWhere('external_document_number', '');
            })
            ->where(function ($query): void {
                $query
                    ->whereNull('external_document_id')
                    ->orWhere('external_document_id', '');
            })
            ->delete();
    }

    public function cancelUnissuedForInvoice(Invoice $invoice, string $reason, ?string $userId = null): int
    {
        $requests = FiscalDocumentRequest::query()
            ->where('invoice_id', $invoice->id)
            ->where('document_type', '!=', FiscalDocumentRequest::DOCUMENT_TYPE_CREDIT_NOTE)
            ->where(function ($query): void {
                $query->whereNull('external_document_number')->orWhere('external_document_number', '');
            })
            ->where(function ($query): void {
                $query->whereNull('external_document_id')->orWhere('external_document_id', '');
            })
            ->where('status', '!=', FiscalDocumentRequest::STATUS_CANCELLED)
            ->lockForUpdate()
            ->get();

        foreach ($requests as $request) {
            $request->forceFill([
                'status' => FiscalDocumentRequest::STATUS_CANCELLED,
                'handled_by' => $userId,
                'handled_at' => now(),
                'last_error' => $reason,
                'metadata' => array_merge((array) $request->metadata, [
                    'cancelled_without_external_document' => true,
                    'cancelled_at' => now()->toIso8601String(),
                ]),
            ])->save();
        }

        return $requests->count();
    }

    public function createCreditNoteForInvoice(
        Invoice $invoice,
        FiscalDocumentRequest $originalRequest,
        array $options = [],
    ): FiscalDocumentRequest {
        if (! $this->requestHasRegisteredDocument($originalRequest)) {
            throw ValidationException::withMessages([
                'request' => 'A nota de crédito só pode reverter um documento fiscal externo já registado.',
            ]);
        }

        return $this->createFromInvoice($invoice, array_merge($options, [
            'provider' => $originalRequest->provider,
            'document_type' => FiscalDocumentRequest::DOCUMENT_TYPE_CREDIT_NOTE,
            'amount' => round((float) $invoice->valor_total, 2),
            'internal_reference' => 'NC-'.$originalRequest->external_document_number,
            'metadata' => array_merge((array) ($options['metadata'] ?? []), [
                'reverses_fiscal_document_request_id' => $originalRequest->id,
                'reverses_external_document_number' => $originalRequest->external_document_number,
                'invoice_payment_status' => $invoice->estado_pagamento,
            ]),
        ]));
    }

    public function deleteRequest(FiscalDocumentRequest $request): void
    {
        if ($this->requestHasRegisteredDocument($request)) {
            throw ValidationException::withMessages([
                'request' => self::DELETE_WITH_DOCUMENT_MESSAGE,
            ]);
        }

        $request->delete();
    }

    public function createFromReconciliation($reconciliation, array $options = []): ?FiscalDocumentRequest
    {
        $invoiceId = data_get($reconciliation, 'fatura_id')
            ?? data_get($reconciliation, 'invoice_id');

        if (!$invoiceId) {
            return null;
        }

        $invoice = Invoice::query()->with(['user', 'items'])->find($invoiceId);

        if (!$invoice) {
            return null;
        }

        return $this->createFromInvoice($invoice, array_merge([
            'bank_statement_id' => data_get($reconciliation, 'extrato_id')
                ?? data_get($reconciliation, 'bank_statement_id'),
            'mapa_conciliacao_id' => data_get($reconciliation, 'id'),
            'financial_entry_id' => data_get($reconciliation, 'lancamento_id')
                ?? data_get($reconciliation, 'financial_entry_id'),
            'amount' => data_get($reconciliation, 'valor_conciliado'),
        ], $options));
    }

    public function createFromInvoice($invoice, array $options = []): FiscalDocumentRequest
    {
        $resolvedInvoice = $invoice instanceof Invoice
            ? $invoice->loadMissing(['user', 'items'])
            : Invoice::query()->with(['user', 'items'])->findOrFail($invoice);

        $provider = $options['provider'] ?? config('fiscal.provider', FiscalDocumentRequest::PROVIDER_WINTOUCH);
        $documentType = $options['document_type'] ?? FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT;

        if ($resolvedInvoice->receipt_import_item_id && $documentType !== FiscalDocumentRequest::DOCUMENT_TYPE_CREDIT_NOTE) {
            throw ValidationException::withMessages(['invoice_id' => 'Esta operação já tem um recibo importado.']);
        }

        $existingRequest = $this->findActiveForInvoice($resolvedInvoice, $provider, $documentType);

        if ($existingRequest) {
            return $existingRequest;
        }

        if ($documentType !== FiscalDocumentRequest::DOCUMENT_TYPE_CREDIT_NOTE
            && (filled($resolvedInvoice->numero_recibo) || $resolvedInvoice->recibo_emitido_em)) {
            throw ValidationException::withMessages(['invoice_id' => 'Já existe um recibo nesta mensalidade.']);
        }

        $reusableRequest = FiscalDocumentRequest::query()
            ->where('invoice_id', $resolvedInvoice->id)
            ->where('provider', $provider)
            ->where('document_type', $documentType)
            ->whereIn('status', [
                FiscalDocumentRequest::STATUS_ERROR_DATA,
                FiscalDocumentRequest::STATUS_API_ERROR,
            ])
            ->latest('created_at')
            ->first();

        $basePayload = $this->buildInvoicePayload($resolvedInvoice);
        $payload = array_merge(
            $basePayload,
            Arr::except($options, ['provider', 'document_type'])
        );
        // Caller-supplied fiscal descriptions must never overwrite operational facts.
        $payload['metadata'] = array_merge(
            $basePayload['metadata'],
            (array) ($options['metadata'] ?? []),
            ['operational_snapshot' => $basePayload['metadata']['operational_snapshot']]
        );

        $payload['invoice_id'] = $resolvedInvoice->id;
        $payload['user_id'] = $payload['user_id'] ?? $resolvedInvoice->user_id;
        $payload['provider'] = $provider;
        $payload['document_type'] = $documentType;
        $payload['priority'] = $payload['priority'] ?? FiscalDocumentRequest::PRIORITY_NORMAL;
        $payload['metadata'] = array_merge((array) ($payload['metadata'] ?? []), [
            'internal_due_at_explicit' => array_key_exists('due_at', $options) && filled($options['due_at']),
        ]);

        [$status, $lastError] = $this->resolveInitialStatus($payload, $options['status'] ?? null);

        $payload['status'] = $status;
        $payload['last_error'] = $payload['last_error'] ?? $lastError;

        if ($reusableRequest) {
            $reusableRequest->fill($payload);
            $reusableRequest->save();

            return $reusableRequest->refresh();
        }

        return FiscalDocumentRequest::create($payload);
    }

    public function markInProgress(FiscalDocumentRequest $request, ?string $userId = null): FiscalDocumentRequest
    {
        $request->fill([
            'status' => FiscalDocumentRequest::STATUS_IN_PROGRESS,
            'handled_by' => $userId,
            'handled_at' => now(),
        ]);
        $request->save();

        return $request->refresh();
    }

    public function markIssued(FiscalDocumentRequest $request, array $data, ?string $userId = null): FiscalDocumentRequest
    {
        $issuedAt = !empty($data['issued_at']) ? Carbon::parse($data['issued_at']) : now();

        return DB::transaction(function () use ($request, $data, $userId, $issuedAt): FiscalDocumentRequest {
            $lockedRequest = FiscalDocumentRequest::query()
                ->whereKey($request->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->ensureExistingDocumentIdentityMatches($lockedRequest, $data);

            $lockedInvoice = null;

            if ($lockedRequest->invoice_id) {
                $lockedInvoice = Invoice::query()
                    ->whereKey($lockedRequest->invoice_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    ($data['document_type'] ?? $lockedRequest->document_type) !== FiscalDocumentRequest::DOCUMENT_TYPE_CREDIT_NOTE
                    && filled($lockedInvoice->numero_recibo)
                    && $lockedInvoice->numero_recibo !== $data['external_document_number']
                ) {
                    throw ValidationException::withMessages([
                        'external_document_number' => 'A fatura ja tem um numero de recibo diferente registado.',
                    ]);
                }
            }

            $lockedRequest->fill([
                'status' => FiscalDocumentRequest::STATUS_ISSUED,
                'document_type' => $data['document_type'] ?? $lockedRequest->document_type,
                'external_document_number' => $data['external_document_number'],
                'external_document_id' => $data['external_document_id'] ?? $lockedRequest->external_document_id,
                'external_document_url' => $data['external_document_url'] ?? $lockedRequest->external_document_url,
                'external_series' => $data['external_series'] ?? $lockedRequest->external_series,
                'notes' => $data['notes'] ?? $lockedRequest->notes,
                'issued_at' => $issuedAt,
                'issued_by' => $userId,
                'handled_by' => $userId,
                'handled_at' => now(),
                'last_error' => null,
            ]);
            $lockedRequest->save();

            if (
                $lockedInvoice
                && ($data['document_type'] ?? $lockedRequest->document_type) !== FiscalDocumentRequest::DOCUMENT_TYPE_CREDIT_NOTE
            ) {
                $lockedInvoice->forceFill([
                    'numero_recibo' => $data['external_document_number'],
                    'recibo_emitido_em' => $issuedAt->toDateString(),
                ])->save();
            }

            return $lockedRequest->refresh();
        });
    }

    /**
     * Records an externally issued receipt and its private PDF without creating or changing any payment.
     * An already issued document may gain its first PDF but its fiscal identity cannot be changed.
     */
    public function attachMaterialSaleReceipt(
        FiscalDocumentRequest $request,
        array $data,
        \Illuminate\Http\UploadedFile $file,
        ?string $userId = null,
    ): FiscalDocumentRequest {
        $path = null;
        $disk = \Illuminate\Support\Facades\Storage::disk('local');

        try {
            return DB::transaction(function () use ($request, $data, $file, $userId, $disk, &$path): FiscalDocumentRequest {
                $locked = FiscalDocumentRequest::query()->lockForUpdate()->findOrFail($request->id);
                $invoice = Invoice::query()->lockForUpdate()->findOrFail($locked->invoice_id);

                if ($invoice->tipo !== 'material'
                    || !in_array($invoice->origem_tipo, MaterialSaleService::ORIGINS, true)
                    || $invoice->estado_pagamento !== 'pago'
                    || !in_array($locked->document_type, ['receipt', 'invoice_receipt'], true)
                    || !in_array($locked->status, ['pending', 'in_progress', 'error_data', 'api_error', 'issued'], true)
                    || filled($invoice->recibo_pdf_path) || $invoice->receipt_import_item_id
                    || (filled($invoice->numero_recibo) && $invoice->numero_recibo !== $data['external_document_number'])
                    || ($locked->status === 'issued' && ($locked->external_document_number !== $data['external_document_number']
                        || $invoice->numero_recibo !== $data['external_document_number']))) {
                    throw ValidationException::withMessages([
                        'receipt_pdf' => 'Só é possível anexar o primeiro PDF do recibo correspondente a uma venda de material paga.',
                    ]);
                }

                $this->ensureExistingDocumentIdentityMatches($locked, $data);
                $path = $disk->putFile('receipts/material-sales', $file);
                if (!$path) {
                    throw ValidationException::withMessages(['receipt_pdf' => 'Não foi possível guardar o PDF.']);
                }

                if ($locked->status !== 'issued') {
                    // Ignore client-supplied changes to the type, provider or external identity.
                    $locked = $this->markIssued($locked, [
                        'external_document_number' => $data['external_document_number'],
                        'issued_at' => $data['issued_at'] ?? null,
                    ], $userId);
                }

                $invoice->forceFill(['recibo_pdf_path' => $path])->save();

                return $locked->refresh();
            });
        } catch (\Throwable $exception) {
            if ($path) {
                $disk->delete($path);
            }
            throw $exception;
        }
    }

    public function markCancelled(FiscalDocumentRequest $request, ?string $reason = null, ?string $userId = null): FiscalDocumentRequest
    {
        if (! $this->requestHasRegisteredDocument($request)) {
            throw ValidationException::withMessages([
                'request' => self::CANCEL_WITHOUT_DOCUMENT_MESSAGE,
            ]);
        }

        $request->fill([
            'status' => FiscalDocumentRequest::STATUS_CANCELLED,
            'handled_by' => $userId,
            'handled_at' => now(),
            'last_error' => $reason,
        ]);
        $request->save();

        return $request->refresh();
    }

    public function requestHasRegisteredDocument(FiscalDocumentRequest $request): bool
    {
        return $this->guard->hasRegisteredDocument($request);
    }

    public function markErrorData(FiscalDocumentRequest $request, string $error, ?string $notes = null, ?string $userId = null): FiscalDocumentRequest
    {
        $request->fill([
            'status' => FiscalDocumentRequest::STATUS_ERROR_DATA,
            'handled_by' => $userId,
            'handled_at' => now(),
            'last_error' => $error,
            'notes' => $notes ?? $request->notes,
        ]);
        $request->save();

        return $request->refresh();
    }

    private function buildInvoicePayload(Invoice $invoice): array
    {
        $user = $invoice->user;
        $fiscalData = $user
            ? $this->memberFiscalDataResolver->resolve($user)
            : [
                'nome' => null,
                'nif' => null,
                'morada' => null,
                'codigo_postal' => null,
                'localidade' => null,
            ];

        $lineItems = $invoice->items
            ->map(fn ($item) => [
                'description' => $item->descricao,
                'quantity' => (int) $item->quantidade,
                'unit_price' => round((float) $item->valor_unitario, 2),
                'line_total' => round((float) $item->total_linha, 2),
                'tax_rate' => round((float) $item->imposto_percentual, 2),
            ])
            ->values()
            ->all();
        $description = trim((string) ($invoice->observacoes ?: $invoice->items
            ->pluck('descricao')
            ->filter()
            ->implode('; ')));

        return [
            'user_id' => $invoice->user_id,
            'amount' => $invoice->valor_total,
            'paid_at' => $invoice->data_pagamento,
            'due_at' => null,
            'customer_name' => $fiscalData['nome'],
            'customer_tax_number' => $fiscalData['nif'],
            'customer_email' => $user?->email,
            'customer_address' => $this->resolveAddress($fiscalData),
            'description' => $description !== '' ? $description : 'Pedido de documento fiscal pendente.',
            'internal_reference' => $invoice->referencia_pagamento ?: $invoice->id,
            'cost_center_id' => $invoice->centro_custo_id,
            'metadata' => [
                'invoice_type' => $invoice->tipo,
                'invoice_payment_status' => $invoice->estado_pagamento,
                'invoice_issue_date' => optional($invoice->data_emissao)?->toDateString(),
                'line_items' => $lineItems,
                'operational_snapshot' => FiscalOperationalSnapshot::capture(
                    (string) $invoice->id,
                    $invoice->tipo,
                    $lineItems,
                    $description
                ),
            ],
        ];
    }

    private function ensureExistingDocumentIdentityMatches(FiscalDocumentRequest $request, array $data): void
    {
        if (
            filled($request->external_document_number)
            && $request->external_document_number !== $data['external_document_number']
        ) {
            throw ValidationException::withMessages([
                'external_document_number' => 'O pedido fiscal ja tem um numero de documento externo diferente registado.',
            ]);
        }

        if (
            filled($request->external_document_id)
            && array_key_exists('external_document_id', $data)
            && filled($data['external_document_id'])
            && $request->external_document_id !== $data['external_document_id']
        ) {
            throw ValidationException::withMessages([
                'external_document_id' => 'O pedido fiscal ja tem um identificador externo diferente registado.',
            ]);
        }
    }

    private function resolveAddress(array $fiscalData): ?string
    {
        $streetAddress = isset($fiscalData['morada'])
            ? trim((string) $fiscalData['morada'])
            : '';

        $postalLocalityLine = trim((string) implode(' ', array_filter([
            isset($fiscalData['codigo_postal']) ? trim((string) $fiscalData['codigo_postal']) : '',
            isset($fiscalData['localidade']) ? trim((string) $fiscalData['localidade']) : '',
        ])));

        $addressParts = array_filter([$streetAddress, $postalLocalityLine]);

        return ! empty($addressParts)
            ? implode("\n", $addressParts)
            : null;
    }

    private function resolveInitialStatus(array $payload, ?string $requestedStatus = null): array
    {
        if ($requestedStatus) {
            return [$requestedStatus, $payload['last_error'] ?? null];
        }

        $criticalMissing = [];
        $warnings = [];

        if (blank($payload['customer_name'] ?? null)) {
            $criticalMissing[] = 'Nome do cliente em falta.';
        }

        if (blank($payload['customer_tax_number'] ?? null)) {
            $criticalMissing[] = 'NIF do cliente em falta.';
        }

        if (blank($payload['customer_address'] ?? null)) {
            $warnings[] = 'Morada fiscal em falta.';
        }

        if (blank($payload['customer_email'] ?? null)) {
            $warnings[] = 'Email do cliente em falta.';
        }

        if ($criticalMissing !== []) {
            return [FiscalDocumentRequest::STATUS_ERROR_DATA, implode(' ', $criticalMissing)];
        }

        if ($warnings !== []) {
            return [FiscalDocumentRequest::STATUS_PENDING, implode(' ', $warnings)];
        }

        return [FiscalDocumentRequest::STATUS_PENDING, null];
    }
}
