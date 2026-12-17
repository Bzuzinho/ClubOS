<?php

namespace App\Http\Controllers\Financeiro;

use App\Http\Controllers\Controller;
use App\Models\BankReconciliationSuggestion;
use App\Models\BankStatement;
use App\Models\Invoice;
use App\Models\Movement;
use App\Models\Payment;
use App\Services\Financeiro\BankReconciliationSuggestionService;
use App\Services\Financeiro\CurrentAccountService;
use App\Services\Financeiro\FinancialSettlementService;
use App\Services\Financeiro\ReconciliationAliasService;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BankReconciliationSuggestionController extends Controller
{
    public function __construct(
        private readonly BankReconciliationSuggestionService $suggestionService,
        private readonly CurrentAccountService $currentAccountService,
        private readonly FinancialSettlementService $financialSettlementService,
        private readonly ReconciliationAliasService $reconciliationAliasService,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bank_statement_id' => ['nullable', 'exists:bank_statements,id'],
            'user_id' => ['nullable', 'exists:users,id'],
            'family_id' => ['nullable', 'exists:familias,id'],
            'status' => ['nullable', 'string', 'max:20'],
            'search' => ['nullable', 'string'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $perPage = (int) ($data['per_page'] ?? 25);
        $search = trim((string) ($data['search'] ?? ''));
        $operator = $this->searchOperator();

        $paginator = BankReconciliationSuggestion::query()
            ->with([
                'bankStatement:id,data_movimento,descricao,referencia,valor,conta,conciliado,valor_conciliado,valor_por_conciliar,conciliacao_status',
                'user:id,nome_completo,name,numero_socio,nif',
                'family:id,nome',
                'confirmedBy:id,nome_completo',
                'rejectedBy:id,nome_completo',
            ])
            ->when(!empty($data['bank_statement_id']), fn ($query) => $query->where('bank_statement_id', $data['bank_statement_id']))
            ->when(!empty($data['user_id']), fn ($query) => $query->where('user_id', $data['user_id']))
            ->when(!empty($data['family_id']), fn ($query) => $query->where('family_id', $data['family_id']))
            ->when(!empty($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->when($search !== '', function ($query) use ($search, $operator) {
                $query->where(function ($nestedQuery) use ($search, $operator): void {
                    $nestedQuery
                        ->where('explanation', $operator, "%{$search}%")
                        ->orWhereHas('bankStatement', function ($statementQuery) use ($search, $operator): void {
                            $statementQuery
                                ->where('descricao', $operator, "%{$search}%")
                                ->orWhere('referencia', $operator, "%{$search}%");
                        })
                        ->orWhereHas('user', function ($userQuery) use ($search, $operator): void {
                            $userQuery
                                ->where('nome_completo', $operator, "%{$search}%")
                                ->orWhere('name', $operator, "%{$search}%")
                                ->orWhere('numero_socio', $operator, "%{$search}%");
                        });
                });
            })
            ->orderByDesc('score')
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $paginator->setCollection(
            $paginator->getCollection()->map(fn (BankReconciliationSuggestion $suggestion): array => $this->decorateSuggestion($suggestion))
        );

        return response()->json($paginator);
    }

    private function searchOperator(): string
    {
        return DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
    }

    private function invalidateFinanceiroSuggestionCaches(): void
    {
        Cache::forget('financeiro:index');
        Cache::forget('financeiro:extratos');
    }

    public function generateForBankStatement(Request $request, BankStatement $bankStatement): JsonResponse
    {
        $data = $request->validate([
            'force_regeneration' => ['nullable', 'boolean'],
        ]);

        $suggestions = $this->suggestionService->generateForBankStatement($bankStatement, [
            'force_regeneration' => (bool) ($data['force_regeneration'] ?? false),
        ]);
        $this->invalidateFinanceiroSuggestionCaches();

        return response()->json([
            'suggestions' => $suggestions
                ->map(fn (BankReconciliationSuggestion $suggestion): array => $this->decorateSuggestion($suggestion))
                ->values(),
            'generated_count' => $suggestions->count(),
        ]);
    }

    public function applyReceipts(Request $request): JsonResponse
    {
        abort_unless(app(\App\Services\AccessControl\AdministratorAuthority::class)->isAdministrator($request->user()), 403);
        $data = $request->validate([
            'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'run' => 'required|uuid', 'fingerprint' => 'required|string|size:64',
        ]);
        $result = app(\App\Services\Financeiro\Wintouch\ReceiptCrossCheck::class)->apply($data, $request->user());
        $this->invalidateFinanceiroSuggestionCaches();
        foreach (['faturas', 'fiscal_requests', 'conciliacoes', 'lancamentos'] as $key) {
            Cache::forget('financeiro:'.$key);
        }

        return response()->json($result);
    }

    public function generate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'account' => ['nullable', 'string', 'max:255'],
            'min_amount' => ['nullable', 'numeric'],
            'max_amount' => ['nullable', 'numeric'],
        ]);

        $query = BankStatement::query()
            ->where('valor', '!=', 0)
            ->where(function ($nestedQuery) {
                $nestedQuery
                    ->where('conciliado', false)
                    ->orWhere('conciliacao_status', 'partial')
                    ->orWhereNull('conciliacao_status');
            });

        if (!empty($data['date_from'])) {
            $query->whereDate('data_movimento', '>=', $data['date_from']);
        }

        if (!empty($data['date_to'])) {
            $query->whereDate('data_movimento', '<=', $data['date_to']);
        }

        if (!empty($data['account'])) {
            $query->where('conta', $data['account']);
        }

        if (isset($data['min_amount'])) {
            $query->whereRaw('ABS(valor) >= ?', [abs((float) $data['min_amount'])]);
        }

        if (isset($data['max_amount'])) {
            $query->whereRaw('ABS(valor) <= ?', [abs((float) $data['max_amount'])]);
        }

        $summary = [
            'analyzed_count' => 0,
            'suggestions_created' => 0,
            'high_confidence_count' => 0,
            'unmatched_count' => 0,
            'errors' => 0,
        ];

        $query->orderByDesc('data_movimento')
            ->chunkById(100, function ($statements) use (&$summary): void {
                foreach ($statements as $statement) {
                    if (!$this->suggestionService->shouldAutoGenerateForBankStatement($statement)) {
                        continue;
                    }

                    $summary['analyzed_count']++;

                    try {
                        $suggestions = $this->suggestionService->generateForBankStatement($statement);
                        $summary['suggestions_created'] += $suggestions->count();
                        $summary['high_confidence_count'] += $suggestions
                            ->filter(fn (BankReconciliationSuggestion $suggestion) => in_array($suggestion->confidence_label, [
                                BankReconciliationSuggestion::CONFIDENCE_VERY_HIGH,
                                BankReconciliationSuggestion::CONFIDENCE_HIGH,
                            ], true))
                            ->count();

                        if ($suggestions->isEmpty()) {
                            $summary['unmatched_count']++;
                        }
                    } catch (\Throwable $exception) {
                        $summary['errors']++;
                    }
                }
            });

        $this->invalidateFinanceiroSuggestionCaches();

        return response()->json([
            'generated_count' => $summary['suggestions_created'],
            'summary' => $summary,
        ]);
    }

    public function confirm(Request $request, BankReconciliationSuggestion $suggestion): JsonResponse
    {
        $data = $request->validate([
            'create_credit' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
            'credit_user_id' => ['nullable', 'exists:users,id'],
            'credit_family_id' => ['nullable', 'exists:familias,id'],
            'invoices' => ['nullable', 'array'],
            'invoices.*.invoice_id' => ['required', 'exists:invoices,id'],
            'invoices.*.amount' => ['required', 'numeric', 'gt:0'],
            'invoices.*.notes' => ['nullable', 'string'],
            'movements' => ['nullable', 'array'],
            'movements.*.movement_id' => ['required', 'exists:movements,id'],
            'movements.*.amount' => ['required', 'numeric', 'gt:0'],
            'movements.*.centro_custo_id' => ['nullable', 'exists:cost_centers,id'],
            'movements.*.notes' => ['nullable', 'string'],
            'financial_entries' => ['nullable', 'array'],
            'financial_entries.*.financial_entry_id' => ['required', 'exists:financial_entries,id'],
            'financial_entries.*.amount' => ['required', 'numeric', 'gt:0'],
            'financial_entries.*.notes' => ['nullable', 'string'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.invoice_id' => ['required_with:allocations', 'exists:invoices,id'],
            'allocations.*.amount' => ['required_with:allocations', 'numeric', 'gt:0'],
            'allocations.*.notes' => ['nullable', 'string'],
        ]);

        $hasCustomAllocations = !empty($data['invoices'])
            || !empty($data['movements'])
            || !empty($data['financial_entries'])
            || !empty($data['allocations']);

        if ($hasCustomAllocations) {
            $suggestion = $suggestion->fresh(['bankStatement', 'user.families', 'family']);

            if (!$suggestion || $suggestion->status !== BankReconciliationSuggestion::STATUS_SUGGESTED) {
                throw ValidationException::withMessages([
                    'suggestion' => 'A sugestao ja nao esta disponivel para confirmacao.',
                ]);
            }

            $bankStatement = $suggestion->bankStatement?->fresh();
            if (!$bankStatement || $this->isBankStatementFullyReconciled($bankStatement)) {
                throw ValidationException::withMessages([
                    'bank_statement' => 'A linha bancaria ja se encontra totalmente conciliada.',
                ]);
            }

            if ((float) $bankStatement->valor < 0) {
                $movementAllocations = collect($data['movements'] ?? [])->values();
                if ($movementAllocations->count() !== 1) {
                    throw ValidationException::withMessages([
                        'movements' => 'Escolha uma unica despesa para associar a esta saida bancaria.',
                    ]);
                }

                $movementAllocation = $movementAllocations->first();
                $eligibleMovementIds = collect((array) $suggestion->suggested_allocations)
                    ->pluck('movement_id')
                    ->filter()
                    ->unique();

                if (!$eligibleMovementIds->contains($movementAllocation['movement_id'])) {
                    throw ValidationException::withMessages([
                        'movements' => 'A despesa escolhida nao pertence a esta sugestao.',
                    ]);
                }

                $movement = Movement::query()->findOrFail($movementAllocation['movement_id']);
                $settlement = $this->financialSettlementService->settleExpenseMovement(
                    $bankStatement,
                    $movement,
                    [
                        'payment_date' => optional($bankStatement->data_movimento)?->toDateString() ?? now()->toDateString(),
                        'method' => 'transferencia',
                        'reference' => $bankStatement->referencia,
                        'description' => $bankStatement->descricao,
                        'notes' => $movementAllocation['notes'] ?? $suggestion->explanation,
                        'created_by' => $request->user()?->id,
                        'source' => Payment::SOURCE_RECONCILIATION,
                        'suggestion_id' => $suggestion->id,
                        'suggestion_score' => $suggestion->score,
                        'map_rule' => 'expense_assisted_allocation',
                        'map_metadata' => [
                            'manual_allocation' => true,
                            'expense_reconciliation' => true,
                            'suggestion_id' => $suggestion->id,
                            'score' => (int) $suggestion->score,
                        ],
                    ],
                );

                $this->suggestionService->finalizeConfirmedSuggestion(
                    $suggestion,
                    $request->user(),
                    $movement->user_id,
                    $movement->user?->families()->value('familias.id'),
                    $bankStatement,
                    false,
                );

                return $this->paymentResponse(
                    $settlement['payment']->fresh(),
                    [],
                    0,
                    [
                        'suggestion_confirmed' => true,
                        'assisted_allocation' => true,
                        'expense_reconciliation' => true,
                        'affected_payment_count' => 1,
                    ],
                );
            }

            $assistedContext = $this->suggestionService->buildAssistedAllocationContext($suggestion);
            $eligibleInvoiceIds = collect((array) data_get($assistedContext, 'eligible_invoices', []))
                ->pluck('id')
                ->filter()
                ->values();
            $requestedInvoiceIds = collect($data['invoices'] ?? $data['allocations'] ?? [])
                ->pluck('invoice_id')
                ->filter()
                ->unique()
                ->values();

            if ($requestedInvoiceIds->isNotEmpty()) {
                $manuallySelectedOpenInvoiceIds = $this->currentAccountService
                    ->openDebtInvoicesQuery()
                    ->whereIn('invoices.id', $requestedInvoiceIds)
                    ->get()
                    ->map(fn (Invoice $invoice): Invoice => $this->currentAccountService->normalizeInvoiceFinancialAmounts($invoice))
                    ->filter(fn (Invoice $invoice): bool => (float) ($invoice->valor_em_aberto ?? 0) > 0.009)
                    ->pluck('id')
                    ->map(fn ($invoiceId): string => (string) $invoiceId)
                    ->values();
                $invalidRequestedInvoiceIds = $requestedInvoiceIds
                    ->map(fn ($invoiceId): string => (string) $invoiceId)
                    ->diff($manuallySelectedOpenInvoiceIds);

                if ($invalidRequestedInvoiceIds->isNotEmpty()) {
                    throw ValidationException::withMessages([
                        'invoices' => 'Uma ou mais faturas escolhidas manualmente ja nao sao dividas em aberto elegiveis.',
                    ]);
                }

                $eligibleInvoiceIds = $eligibleInvoiceIds
                    ->merge($manuallySelectedOpenInvoiceIds)
                    ->unique()
                    ->values();
            }
            $eligibleMovementIds = collect((array) data_get($assistedContext, 'eligible_movements', []))
                ->pluck('id')
                ->filter()
                ->all();

            $allocationResult = $this->processAllocations(
                $bankStatement,
                $data,
                $request->user(),
                [
                    'map_rule' => 'suggestion_assisted_allocation',
                    'map_metadata' => [
                        'manual_allocation' => true,
                        'suggestion_id' => $suggestion->id,
                        'score' => (int) $suggestion->score,
                        'matched_rules' => (array) ($suggestion->matched_rules ?? []),
                    ],
                    'notes_fallback' => $suggestion->explanation,
                    'eligible_invoice_ids' => $eligibleInvoiceIds->all(),
                    'eligible_movement_ids' => $eligibleMovementIds,
                    'require_explicit_credit_target' => true,
                ],
            );

            $this->suggestionService->finalizeConfirmedSuggestion(
                $suggestion,
                $request->user(),
                $allocationResult['resolved_user_id'],
                $allocationResult['resolved_family_id'],
                $bankStatement,
            );

            return $this->paymentResponse(
                $allocationResult['payment']->fresh(),
                $allocationResult['invoice_ids'],
                $allocationResult['fiscal_requests_before'],
                [
                    'suggestion_confirmed' => true,
                    'assisted_allocation' => true,
                    'affected_payment_count' => $allocationResult['affected_payment_count'],
                ],
            );
        }

        $invoiceIds = collect((array) $suggestion->suggested_allocations)
            ->pluck('invoice_id')
            ->filter()
            ->unique()
            ->values();
        $fiscalRequestsBefore = DB::table('fiscal_document_requests')
            ->whereIn('invoice_id', $invoiceIds)
            ->count();

        $payment = $this->suggestionService->confirmSuggestion($suggestion, $request->user(), [
            'create_credit' => (bool) ($data['create_credit'] ?? false),
            'notes' => $data['notes'] ?? null,
        ]);

        return $this->paymentResponse($payment, $invoiceIds->all(), $fiscalRequestsBefore, [
            'suggestion_confirmed' => true,
        ]);
    }

    public function reject(Request $request, BankReconciliationSuggestion $suggestion): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string'],
        ]);

        $this->suggestionService->rejectSuggestion($suggestion, $request->user(), $data['reason'] ?? null);

        return response()->json([
            'suggestion' => $suggestion->fresh(['bankStatement', 'user', 'family']),
        ]);
    }

    public function clearRejection(Request $request, BankReconciliationSuggestion $suggestion): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string'],
        ]);

        if ($suggestion->status !== BankReconciliationSuggestion::STATUS_REJECTED) {
            throw ValidationException::withMessages([
                'suggestion' => 'A sugestao selecionada nao esta rejeitada.',
            ]);
        }

        $metadata = (array) ($suggestion->metadata ?? []);
        $clearLog = (array) data_get($metadata, 'rejection_clears', []);
        $clearLog[] = [
            'cleared_at' => now()->toIso8601String(),
            'cleared_by' => $request->user()?->id,
            'reason' => $data['reason'] ?? null,
            'previous_rejected_at' => optional($suggestion->rejected_at)->toIso8601String(),
            'previous_rejected_by' => $suggestion->rejected_by,
            'previous_rejection_reason' => $suggestion->rejection_reason,
        ];

        $suggestion->update([
            'status' => BankReconciliationSuggestion::STATUS_EXPIRED,
            'rejected_by' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
            'metadata' => array_merge($metadata, [
                'rejection_clears' => $clearLog,
                'last_rejection_cleared_at' => now()->toIso8601String(),
                'last_rejection_cleared_by' => $request->user()?->id,
            ]),
        ]);

        return response()->json([
            'suggestion' => $this->decorateSuggestion($suggestion->fresh(['bankStatement', 'user', 'family', 'rejectedBy'])),
            'rejection_cleared' => true,
        ]);
    }

    public function allocate(Request $request, BankStatement $bankStatement): JsonResponse
    {
        $data = $request->validate([
            'create_credit' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
            'credit_user_id' => ['nullable', 'exists:users,id'],
            'credit_family_id' => ['nullable', 'exists:familias,id'],
            'invoices' => ['nullable', 'array'],
            'invoices.*.invoice_id' => ['required', 'exists:invoices,id'],
            'invoices.*.amount' => ['required', 'numeric', 'gt:0'],
            'invoices.*.notes' => ['nullable', 'string'],
            'movements' => ['nullable', 'array'],
            'movements.*.movement_id' => ['required', 'exists:movements,id'],
            'movements.*.amount' => ['required', 'numeric', 'gt:0'],
            'movements.*.centro_custo_id' => ['nullable', 'exists:cost_centers,id'],
            'movements.*.notes' => ['nullable', 'string'],
            'financial_entries' => ['nullable', 'array'],
            'financial_entries.*.financial_entry_id' => ['required', 'exists:financial_entries,id'],
            'financial_entries.*.amount' => ['required', 'numeric', 'gt:0'],
            'financial_entries.*.notes' => ['nullable', 'string'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.invoice_id' => ['required_with:allocations', 'exists:invoices,id'],
            'allocations.*.amount' => ['required_with:allocations', 'numeric', 'gt:0'],
            'allocations.*.notes' => ['nullable', 'string'],
        ]);

        $allocationResult = DB::transaction(function () use ($bankStatement, $data, $request): array {
            $result = $this->processAllocations(
                $bankStatement,
                $data,
                $request->user(),
                [
                    'map_rule' => 'manual_bank_allocation',
                    'map_metadata' => [
                        'manual_allocation' => true,
                    ],
                    'notes_fallback' => null,
                    'require_explicit_credit_target' => true,
                ],
            );

            $this->reconciliationAliasService->learnFromConfirmedPayment(
                $bankStatement->fresh(),
                $result['payment']->fresh(),
                $request->user()?->id,
            );

            return $result;
        });

        return $this->paymentResponse($allocationResult['payment'], $allocationResult['invoice_ids'], $allocationResult['fiscal_requests_before'], [
            'manual_allocation' => true,
            'affected_payment_count' => $allocationResult['affected_payment_count'],
        ]);
    }

    /**
     * @return array{
     *   payment: Payment,
     *   invoice_ids: array<int, string>,
     *   fiscal_requests_before: int,
     *   affected_payment_count: int,
     *   resolved_user_id: ?string,
     *   resolved_family_id: ?string
     * }
     */
    private function processAllocations(BankStatement $bankStatement, array $data, ?User $actor, array $options = []): array
    {
        $invoiceAllocations = collect($data['invoices'] ?? $data['allocations'] ?? [])
            ->map(fn (array $allocation) => [
                'invoice_id' => $allocation['invoice_id'],
                'amount' => round(abs((float) $allocation['amount']), 2),
                'notes' => $allocation['notes'] ?? null,
            ])
            ->values()
            ->all();

        $movementAllocations = collect($data['movements'] ?? [])
            ->map(fn (array $allocation) => [
                'movement_id' => $allocation['movement_id'],
                'amount' => round(abs((float) $allocation['amount']), 2),
                'centro_custo_id' => $allocation['centro_custo_id'] ?? null,
                'notes' => $allocation['notes'] ?? null,
            ])
            ->values()
            ->all();

        $financialEntryAllocations = collect($data['financial_entries'] ?? [])
            ->map(fn (array $allocation) => [
                'financial_entry_id' => $allocation['financial_entry_id'],
                'amount' => round(abs((float) $allocation['amount']), 2),
                'notes' => $allocation['notes'] ?? null,
            ])
            ->values()
            ->all();

        if ($invoiceAllocations === [] && $movementAllocations === [] && $financialEntryAllocations === []
            && !(bool) ($data['create_credit'] ?? false)) {
            throw ValidationException::withMessages([
                'allocations' => 'Indique pelo menos uma alocacao de fatura ou movimento.',
            ]);
        }

        $eligibleInvoiceIds = collect((array) ($options['eligible_invoice_ids'] ?? []))
            ->filter()
            ->values();
        if ($eligibleInvoiceIds->isNotEmpty()) {
            $requestedInvoiceIds = collect($invoiceAllocations)->pluck('invoice_id')->filter()->values();
            $invalidInvoiceIds = $requestedInvoiceIds->diff($eligibleInvoiceIds);

            if ($invalidInvoiceIds->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'invoices' => 'Existem faturas fora do contexto elegivel da sugestao.',
                ]);
            }
        }

        $eligibleMovementIds = collect((array) ($options['eligible_movement_ids'] ?? []))
            ->filter()
            ->values();
        if (array_key_exists('eligible_movement_ids', $options)) {
            $requestedMovementIds = collect($movementAllocations)->pluck('movement_id')->filter()->values();
            $invalidMovementIds = $requestedMovementIds->diff($eligibleMovementIds);

            if ($invalidMovementIds->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'movements' => 'Existem movimentos fora do contexto elegivel da sugestao.',
                ]);
            }
        }

        $statementAvailableAmount = round(max((float) ($bankStatement->valor_por_conciliar ?? abs((float) $bankStatement->valor)), 0), 2);
        $requestedTotal = round(
            collect($invoiceAllocations)->sum('amount') + collect($movementAllocations)->sum('amount'),
            2,
        );
        $requestedTotal = round(
            $requestedTotal + collect($financialEntryAllocations)->sum('amount'),
            2,
        );

        if ($requestedTotal - $statementAvailableAmount > 0.009) {
            throw ValidationException::withMessages([
                'allocations' => 'As alocacoes excedem o valor disponivel da linha bancaria.',
            ]);
        }

        $createCredit = (bool) ($data['create_credit'] ?? false);
        $creditUserId = $data['credit_user_id'] ?? null;
        $creditFamilyId = $data['credit_family_id'] ?? null;
        $creditTargetProvided = !empty($creditUserId) || !empty($creditFamilyId);

        if (!empty($creditUserId) && !empty($creditFamilyId)) {
            throw ValidationException::withMessages([
                'create_credit' => 'Escolha apenas um destino explicito para o credito: utilizador ou familia.',
            ]);
        }

        $remainingAmount = round($statementAvailableAmount - $requestedTotal, 2);
        $requireExplicitCreditTarget = (bool) ($options['require_explicit_credit_target'] ?? false);
        if ($createCredit && $requireExplicitCreditTarget && !$creditTargetProvided && $remainingAmount > 0.009) {
            throw ValidationException::withMessages([
                'create_credit' => 'O credito excedente exige user_id ou family_id explicito.',
            ]);
        }

        $invoiceIds = collect($invoiceAllocations)->pluck('invoice_id')->unique()->values();
        $fiscalRequestsBefore = DB::table('fiscal_document_requests')
            ->whereIn('invoice_id', $invoiceIds)
            ->count();
        $hasInvoices = $invoiceAllocations !== [];
        $hasMovements = $movementAllocations !== [];

        $resolvedUserId = $creditUserId;
        $resolvedFamilyId = $creditFamilyId;
        $mapRule = (string) ($options['map_rule'] ?? 'manual_bank_allocation');
        $mapMetadata = (array) ($options['map_metadata'] ?? ['manual_allocation' => true]);
        $notes = $data['notes'] ?? ($options['notes_fallback'] ?? null);

        $mixedAllocations = array_merge(
            $invoiceAllocations,
            $financialEntryAllocations,
            collect($movementAllocations)->map(fn (array $allocation): array => [
                'movement_id' => $allocation['movement_id'],
                'amount' => $allocation['amount'],
                'centro_custo_id' => $allocation['centro_custo_id'] ?? null,
                'notes' => $allocation['notes'] ?? null,
                'metadata' => ['movement_id' => $allocation['movement_id']],
            ])->all(),
        );

        $payment = $this->financialSettlementService->settleMixedAllocations($bankStatement, $mixedAllocations, [
            'method' => 'transferencia',
            'reference' => $bankStatement->referencia,
            'description' => $bankStatement->descricao,
            'notes' => $notes,
            'create_credit' => $createCredit,
            'created_by' => $actor?->id,
            'source' => Payment::SOURCE_RECONCILIATION,
            'user_id' => $creditUserId,
            'family_id' => $creditFamilyId,
            'map_rule' => $mapRule,
            'map_metadata' => $mapMetadata,
        ]);

        $resolvedUserId = $payment->user_id ?? $resolvedUserId;
        $resolvedFamilyId = $payment->family_id ?? $resolvedFamilyId;

        return [
            'payment' => $payment->fresh(),
            'invoice_ids' => $invoiceIds->all(),
            'fiscal_requests_before' => $fiscalRequestsBefore,
            'affected_payment_count' => 1,
            'resolved_user_id' => $resolvedUserId,
            'resolved_family_id' => $resolvedFamilyId,
        ];
    }

    private function decorateSuggestion(BankReconciliationSuggestion $suggestion): array
    {
        $payload = $suggestion->toArray();
        $movementIds = collect((array) ($suggestion->suggested_allocations ?? []))
            ->pluck('movement_id')
            ->filter()
            ->unique()
            ->values();
        $movements = $movementIds->isEmpty()
            ? collect()
            : Movement::query()
                ->with(['user:id,nome_completo,name', 'supplier:id,nome,nif', 'centroCusto:id,nome'])
                ->whereIn('id', $movementIds)
                ->get()
                ->keyBy('id');

        $payload['suggested_allocations'] = collect((array) ($suggestion->suggested_allocations ?? []))
            ->map(function (array $allocation) use ($movements): array {
                $movement = !empty($allocation['movement_id'])
                    ? $movements->get($allocation['movement_id'])
                    : null;

                if ($movement) {
                    $allocation['movement'] = [
                        'id' => $movement->id,
                        'user_id' => $movement->user_id,
                        'user_name' => $movement->user?->nome_completo ?: $movement->user?->name,
                        'supplier_id' => $movement->supplier_id,
                        'supplier_name' => $movement->supplier?->nome,
                        'nome_manual' => $movement->nome_manual,
                        'categoria' => $movement->categoria,
                        'observacoes' => $movement->observacoes,
                        'valor_total' => round(abs((float) $movement->valor_total), 2),
                        'data_emissao' => optional($movement->data_emissao)?->toDateString(),
                        'data_vencimento' => optional($movement->data_vencimento)?->toDateString(),
                        'centro_custo_id' => $movement->centro_custo_id,
                        'centro_custo_name' => $movement->centroCusto?->nome,
                    ];
                }

                return $allocation;
            })
            ->values()
            ->all();
        $isExpenseSuggestion = data_get($suggestion->metadata, 'target_type') === 'expense_movement'
            || (float) ($suggestion->bankStatement?->valor ?? 0) < 0;
        $payload['assisted_allocation_context'] = $isExpenseSuggestion
            ? null
            : $this->suggestionService->buildAssistedAllocationContext($suggestion);
        $payload['is_directly_reconcilable'] = (int) $suggestion->score === 100
            && round((float) $suggestion->unallocated_amount, 2) <= 0.009
            && collect((array) $suggestion->suggested_allocations)->isNotEmpty();

        return $payload;
    }

    private function isBankStatementFullyReconciled(BankStatement $bankStatement): bool
    {
        if ($bankStatement->conciliacao_status === 'reconciled') {
            return true;
        }

        return (bool) $bankStatement->conciliado
            && round(abs((float) ($bankStatement->valor_por_conciliar ?? 0)), 2) <= 0.009;
    }

    private function paymentResponse(Payment $payment, array $invoiceIds, int $fiscalRequestsBefore, array $summary = []): JsonResponse
    {
        $updatedInvoices = Invoice::query()
            ->whereIn('id', $invoiceIds)
            ->orderBy('data_emissao', 'desc')
            ->get();
        $updatedBankStatement = $payment->bankStatement?->fresh();
        $activeFiscalRequests = DB::table('fiscal_document_requests')
            ->whereIn('invoice_id', $invoiceIds)
            ->whereIn('status', ['pending', 'in_progress', 'issued', 'error_data', 'api_error'])
            ->count();

        return response()->json([
            'payment' => $payment->load([
                'allocations.invoice',
                'allocations.financialEntry',
                'credits',
                'bankStatement',
            ]),
            'invoices' => $updatedInvoices,
            'bank_statement' => $updatedBankStatement,
            'summary' => array_merge([
                'all_paid' => $updatedInvoices->isNotEmpty() && $updatedInvoices->every(fn (Invoice $invoice) => $invoice->estado_pagamento === 'pago'),
                'has_partial_invoice' => $updatedInvoices->contains(fn (Invoice $invoice) => $invoice->estado_pagamento === 'parcial'),
                'created_credit' => $payment->credits()->exists(),
                'bank_statement_reconciled' => $updatedBankStatement?->conciliado ?? false,
                'bank_statement_partial' => ($updatedBankStatement?->conciliacao_status ?? null) === 'partial',
                'active_fiscal_requests' => $activeFiscalRequests,
                'new_fiscal_requests' => max($activeFiscalRequests - $fiscalRequestsBefore, 0),
                'affected_invoice_count' => $updatedInvoices->count(),
            ], $summary),
        ]);
    }
}
