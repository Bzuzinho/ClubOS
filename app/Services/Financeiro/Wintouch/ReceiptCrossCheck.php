<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use App\Models\BankStatement;
use App\Models\FiscalDocumentRequest;
use App\Models\Invoice;
use App\Services\Financeiro\BankDescriptionParser;
use Illuminate\Support\Carbon;

final class ReceiptCrossCheck
{
    /** Attach independent document evidence to the bank engine. No posting in this pass. */
    public function analyse(array $report, ?string $from, ?string $to): array
    {
        $archive = isset($report['enterprise']) ? SeasonHistory::load($report['enterprise']) : null;
        $historyData = $archive ? SeasonHistory::group($archive) : null;
        $parser = app(BankDescriptionParser::class);
        $paid = FiscalDocumentRequest::withTrashed()->whereNotNull('external_document_id')
            ->pluck('status', 'external_document_id');
        $fees = Invoice::where('tipo', 'mensalidade')->with(['user:id,name', 'fiscalDocumentRequests'])
            ->get()->groupBy(fn ($fee) => $fee->user_id.'|'.$fee->mes);
        $bank = BankStatement::where('valor', '>', 0)
            ->when($from, fn ($q) => $q->whereDate('data_movimento', '>=', Carbon::parse($from)->subDays(31))
                ->whereDate('data_movimento', '<=', Carbon::parse($to)->addDays(31)))
            ->with(['suggestions', 'payments.allocations.invoice', 'payments.allocations.financialEntry'])->get();
        $openingSeason = ($report['enterpriseCode'] ?? '') === '0653';
        $opening = $openingSeason ? OpeningEvidence::hints($bank, $report['numberCounts'] ?? []) : [];
        $payers = $bank->mapWithKeys(fn ($s) => [$s->id => $parser->normalizeAlias(
            $parser->extractAliasAfterDe((string) $s->descricao) ?? $s->descricao
        )]);
        $rows = [];
        $claims = [];
        $refresh = [];
        foreach ($report['documents'] as $d) {
            if ($d['resource'] !== 'product_documents') {
                continue;
            }
            $id = $d['id'];
            $isReceipt = in_array(strtoupper((string) $d['type']), ['FATREC', 'FR'], true);
            $past = $isReceipt && !$d['category'] ? ($historyData['receipts'][$d['number']] ?? null) : null;
            $historic = $past ? SeasonHistory::check($past, $d, ($report['numberCounts'][$d['number']] ?? 0) === 1) : null;
            $previous = $openingSeason && $isReceipt && !$d['category']
                && str_starts_with((string) $d['date'], '2026-09-')
                && (int) $d['number'] >= 1641 && (int) $d['number'] <= 1685;
            $fresh = $d['detailAt'] && $d['detailAt'] >= now()->subMinutes(30)->timestamp;
            $registered = $paid->has($id);
            if ($isReceipt && !$fresh && !$registered && !$d['category']) {
                $refresh[] = $id;
            }
            $names = collect([$d['client'], ...$d['holders']])->map(fn ($n) => $parser->normalizeAlias($n))
                ->filter(fn ($n) => str_contains($n, ' '));
            $owners = array_unique([...$d['owners'], ...$d['relatedIds']]);
            $matches = [];
            $exact = [];
            $links = [];
            $months = collect($d['lines'])->flatMap(fn ($line) => DocumentObservation::months($line))->unique()->values();
            $registration = $months->count() === 1 && str_ends_with($months->first(), '-09')
                && count($d['lines']) === 2 && collect($d['lines'])->filter(fn ($line) =>
                    preg_match('/^inscricao(?: (?:anual|da epoca|de setembro))?$/', strtolower(trim(\Illuminate\Support\Str::ascii($line)))))->count() === 1;
            $targets = [];
            $missing = [];
            $multiple = false;
            foreach ($months as $month) {
                $options = collect($owners)->flatMap(fn ($owner) => $fees->get($owner.'|'.$month, collect()));
                if ($options->count() !== 1) {
                    $multiple = $multiple || $options->count() > 1;
                    $missing[] = $month;
                } else {
                    $targets[] = $options->first();
                }
            }
            if (!$previous && !$historic && $d['date'] && !$registered && $isReceipt && !$d['category']) {
                $date = Carbon::parse($d['date'])->startOfDay();
                foreach ($bank as $s) {
                    if (isset($opening[$s->id])) {
                        continue;
                    }
                    $days = abs($s->data_movimento->diffInDays($date, false));
                    if ($days > 31) {
                        continue;
                    }
                    $direct = $names->containsStrict($payers[$s->id]);
                    $suggested = $s->suggestions->where('status', 'suggested')->whereIn('user_id', $owners)->isNotEmpty();
                    $allocated = $s->payments->where('status', 'confirmed')->flatMap(fn ($payment) => $payment->allocations)
                        ->where('status', 'confirmed')->contains(fn ($part) => in_array($part->invoice?->user_id ?? $part->financialEntry?->user_id, $owners, true));
                    if (!$direct && !$suggested && !$allocated) {
                        continue;
                    }
                    $cents = (int) round($s->valor * 100);
                    $equal = $d['paymentCents'] === $cents;
                    $matches[] = ['id' => $s->id, 'date' => $s->data_movimento->toDateString(),
                        'description' => $s->descricao, 'cents' => $cents, 'equal' => $equal,
                        'evidence' => $direct ? 'Nome do ordenante' : ($allocated ? 'Pagamento do agregado' : 'Sugestão bancária'),
                        'reconciled' => (bool) $s->conciliado];
                    if ($equal || $d['paymentCents'] === null) {
                        $claims['bank'.$s->id][] = $id;
                    }
                    if ($direct && $equal && $days <= 7 && $s->conciliado && !$s->suggestions->contains('status', 'rejected')
                        && ($proof = $this->paidProof($s, $targets, $d, $registration))) {
                        $links[$s->id] = $proof;
                        $exact[] = $s;
                    } elseif (!$s->conciliado && $direct && $equal && $days <= 7 && (int) round($s->valor_conciliado * 100) === 0 && (int) round($s->availableForReceipt() * 100) === $cents
                        && !$s->payments->contains('status', 'confirmed') && !$s->suggestions->contains('status', 'rejected')) {
                        $exact[] = $s;
                    }
                }
            }
            $restore = null;
            if ($isReceipt && !$d['category']) {
                foreach ($months as $month) {
                    foreach ($owners as $owner) {
                        $claims['period'.$owner.'|'.$month][] = $id;
                    }
                }
            }
            if (!$registered && $d['date'] && count($exact) === 1 && !$exact[0]->conciliado
                && count($d['owners']) === 1 && count($missing) === 1 && !$multiple && !$targets
                && count($d['lines']) === 1 && $months->count() === 1 && $d['paymentCents'] > 0
                && DocumentObservation::singleMonthlyLine($d['lines'][0])) {
                $year = (int) substr($d['date'], 0, 4) - (substr($d['date'], 5, 2) < '09' ? 1 : 0);
                $month = $missing[0];
                $owner = $d['owners'][0];
                $history = $fees->get($owner.'|'.$year.'-09', collect());
                if ($month >= ($year - 1).'-09' && $month <= $year.'-07'
                    && $history->count() === 1 && !$history->first()->oculta
                    && (int) round($history->first()->valor_total * 100) === $d['paymentCents']
                    && !$exact[0]->suggestions->contains('status', 'suggested')
                    && !Invoice::whereIn('user_id', $owners)->where('tipo', 'mensalidade')
                        ->whereBetween('data_fatura', [$month.'-01', Carbon::parse($month.'-01')->endOfMonth()])->exists()
                    && !Invoice::where('numero_recibo', $d['number'])->exists()
                    && !FiscalDocumentRequest::withTrashed()->where('external_document_number', $d['number'])->exists()) {
                    $restore = ['owner' => $owner, 'month' => $month, 'reference' => $history->first()->id];
                    $targets[] = $this->historicalFee($restore, $d['paymentCents'], $id);
                    $missing = [];
                }
            }
            $ids = collect($targets)->pluck('id')->filter()->sort()->values()->all();
            $total = collect($targets)->sum(fn ($f) => (int) round($f->valor_em_aberto * 100));
            $link = count($exact) === 1 ? ($links[$exact[0]->id] ?? null) : null;
            if ($link) {
                $total = $d['paymentCents'];
            }
            $ineligible = collect($targets)->contains(fn ($f) => $f->oculta || $f->valor_pago > 0
                || !in_array($f->estado_pagamento, ['pendente', 'vencido'], true)
                || $f->numero_recibo || $f->receipt_import_item_id || $f->recibo_emitido_em || $f->recibo_pdf_path
                || $f->fiscalDocumentRequests->isNotEmpty() || !in_array($f->user_id, $d['owners'], true));
            $conflict = count($exact) === 1 && $exact[0]->suggestions->where('status', 'suggested')
                ->contains(fn ($s) => collect($s->suggested_allocations)->pluck('invoice_id')->sort()->values()->all() !== $ids);
            if (!$registered && $isReceipt && !$d['category']) {
                foreach ($ids as $invoice) {
                    $claims['fee'.$invoice][] = $id;
                }
            }
            $reason = match (true) {
                $registered => $paid[$id] === 'issued' ? 'Registado no ClubOS' : 'Verificar estado fiscal anterior',
                (bool) $d['category'] => 'Evento · '.$d['category'],
                $historic !== null => $historic['reason'] ?? 'Histórico conferido no Excel',
                $previous => 'Época 2025/26 · consultar a repartição do Excel nas sugestões bancárias',
                !$isReceipt => 'Outro documento comercial',
                !$d['date'] || !$d['number'] => 'Verificar data ou número',
                !$fresh => 'Falta obter o detalhe individual',
                !empty($d['cancelled']) => 'Wintouch assinalou anulação ou eliminação',
                $d['blocked'] => 'A Wintouch devolveu linhas sem descrição suficiente',
                $d['status'] !== 'review' => 'Verificar recibo existente ou número repetido',
                !$d['paymentCents'] => 'Valor não confirmado pela Wintouch',
                count($d['owners']) !== 1 => 'Confirmar titular pelo NIF',
                !$months->count() => 'Mês não identificado no recibo',
                $multiple => 'Várias mensalidades no agregado',
                count($missing) > 0 => 'Sem mensalidade no agregado · '.implode(', ', $missing),
                $registration && !$link => 'Setembro · conferir a mensalidade e o movimento de inscrição de 20 € em separado',
                $ineligible && !$link => 'Verificar titular, saldo ou documento anterior',
                count($targets) !== $months->count() || $months->contains(fn ($m) => substr($m, 5) === '08' || $m > substr($d['date'], 0, 7)) => 'Verificar período de referência',
                !$matches => 'Sem transferência identificada em 31 dias',
                count(array_filter($matches, fn ($m) => $m['equal'])) !== 1 || count($exact) !== 1 || $conflict => 'Verificar transferência, valor ou sugestão anterior',
                $total !== $d['paymentCents'] => 'Saldo das mensalidades difere do recibo',
                !$registration && (count($d['lines']) !== $months->count() || collect($d['lines'])->contains(fn ($line) => count(DocumentObservation::months($line)) !== 1))
                    => 'Verificar linhas mistas ou agrupadas',
                !$link && !app(\App\Services\Financeiro\BankReconciliationSuggestionService::class)
                    ->receiptCandidate($exact[0], collect($targets), historicalMonth: $restore['month'] ?? null) => 'O motor bancário requer revisão',
                default => null,
            };
            $rows[$id] = [
                'id' => $id, 'series' => $d['series'], 'type' => $d['type'], 'number' => $d['number'], 'date' => $d['date'],
                'client' => $d['client'], 'cents' => $d['paymentCents'], 'lines' => $d['lines'],
                'historic' => $historic, 'matches' => $matches, 'reason' => $reason, 'months' => $months->all(),
                'fees' => collect($targets)->map(fn ($f) => ['name' => $f->user?->name, 'month' => $f->mes,
                    'status' => $f->estado_pagamento, 'cents' => (int) round($f->valor_em_aberto * 100)])->all(),
                'plan' => $reason === null ? ['restore' => $restore, 'link' => $link, 'bank' => $exact[0]->id, 'invoices' => $ids, 'amount' => $total] : null,
            ];
        }
        foreach ($claims as $group) {
            if (count($group) > 1) {
                foreach ($group as $id) {
                    if ($rows[$id]['plan']) {
                        $rows[$id]['plan'] = null;
                        $rows[$id]['reason'] = 'Mais de um recibo para a mesma transferência ou mensalidade';
                    }
                }
            }
        }

        $plans = collect($rows)->whereNotNull('plan')->sortKeys();
        $fingerprint = hash('sha256', json_encode($plans->all(), JSON_THROW_ON_ERROR));

        $fiscal = FiscalDocumentRequest::whereIn('bank_statement_id', $bank->modelKeys())
            ->whereIn('status', ['pending', 'error_data', 'issued', 'in_progress'])
            ->get()->groupBy('bank_statement_id')->map(fn ($requests) => $requests->map(fn ($r) => [
                'status' => $r->status, 'number' => $r->external_document_number,
                'cents' => (int) round($r->amount * 100), 'kind' => $r->invoice_id ? 'Mensalidade ou fatura' : 'Movimento',
            ])->values());

        $historySummary = $historyData ? app(SeasonCarry::class)->preview($archive) + [
            'unread' => $historyData['unread'],
            'missing' => count($historyData['missing']), 'receipts' => count($historyData['receipts']),
        ] : null;

        return ['opening' => $opening, 'history' => $historySummary, 'fiscal' => $fiscal, 'fingerprint' => $fingerprint, 'rows' => array_values($rows), 'run' => $report['documentRun'], 'refresh' => $refresh];
    }

    private function historicalFee(array $restore, int $cents, string $document): Invoice
    {
        $month = $restore['month'];
        return new Invoice([
            'tipo' => 'mensalidade', 'user_id' => $restore['owner'], 'mes' => $month,
            'data_vencimento' => app(\App\Services\Financeiro\MonthlyFeeSettingsService::class)->resolveDueDate(Carbon::parse($month.'-01')),
            'data_fatura' => $month.'-01', 'data_emissao' => $month.'-01',
            'valor_total' => $cents / 100, 'valor_em_aberto' => $cents / 100, 'valor_pago' => 0,
            'oculta' => false, 'estado_pagamento' => 'pendente',
            'observacoes' => 'Recuperação histórica Wintouch · '.$document,
        ]);
    }

    private function paidProof(BankStatement $bank, array $targets, array $doc, bool $registration): ?array
    {
        $money = static fn ($value) => (int) round((float) $value * 100);
        $amount = $doc['paymentCents'];
        $payment = ($bank->payments->count() === 1 ? $bank->payments->first() : null);
        if (!$payment || $payment->status !== 'confirmed' || $money($payment->amount) !== $amount
            || $money($bank->valor_conciliado) !== $amount || $money($payment->unallocated_amount) !== 0
            || $money($payment->allocated_amount) !== $amount || !$targets || $payment->allocations->count() !== count($targets) + (int) $registration) {
            return null;
        }
        $proof = [];
        foreach ($targets as $fee) {
            $allocation = $payment->allocations->where('invoice_id', $fee->id)->first();
            $request = $fee->fiscalDocumentRequests->first();
            $paid = $money($fee->valor_pago);
            if (!$allocation || $allocation->status !== 'confirmed' || $allocation->financial_entry_id
                || $paid <= 0 || $money($allocation->amount) !== $paid || $money($fee->valor_total) !== $paid
                || $money($fee->valor_em_aberto) !== 0 || $fee->estado_pagamento !== 'pago' || $fee->oculta
                || $fee->numero_recibo || $fee->recibo_emitido_em || $fee->receipt_import_item_id || $fee->recibo_pdf_path
                || !in_array($fee->user_id, $doc['owners'], true) || $fee->fiscalDocumentRequests->count() !== 1 || !$request
                || !in_array($request->status, ['pending', 'error_data'], true)
                || $request->document_type !== FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT
                || $money($request->amount) !== $paid || $request->external_document_id || $request->external_document_number
                || $request->issued_at || $fee->paymentAllocations()->confirmed()->count() !== 1) {
                return null;
            }
            $proof[$fee->id] = [$allocation->id, $request->id, $paid];
        }

        $signup = null;
        if ($registration) {
            $part = $payment->allocations->first(fn ($a) => !$a->invoice_id && $a->financial_entry_id);
            $entry = $part?->financialEntry;
            $fee = $targets[0];
            if (!$entry || $entry->user_id !== $fee->user_id || $entry->tipo !== 'receita' || $entry->estado !== 'pago'
                || $part->status !== 'confirmed' || $money($part->amount) !== 2000 || $money($entry->valor) !== 2000
                || $money($entry->valor_pago) !== 2000 || $money($entry->valor_em_aberto) !== 0
                || substr((string) $entry->data, 0, 7) !== $fee->mes
                || !preg_match('/^inscricao(?: anual| da epoca| de setembro)?$/', strtolower(trim(\Illuminate\Support\Str::ascii((string) $entry->descricao))))
                || $entry->paymentAllocations()->confirmed()->count() !== 1) {
                return null;
            }
            $requests = FiscalDocumentRequest::withTrashed()->where('financial_entry_id', $entry->id)->get();
            $signup = $requests->first();
            if ($requests->count() !== 1 || $signup->trashed() || $signup->invoice_id || $signup->user_id !== $fee->user_id
                || $signup->bank_statement_id !== $bank->id || !in_array($signup->status, ['pending', 'error_data'], true)
                || $signup->document_type !== FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT || $money($signup->amount) !== 2000
                || $signup->external_document_id || $signup->external_document_number || $signup->issued_at) {
                return null;
            }
        }

        return array_sum(array_column($proof, 2)) + ($signup ? 2000 : 0) === $amount
            ? ['payment' => $payment->id, 'proof' => $proof, 'signup' => $signup?->id, 'entry' => $signup?->financial_entry_id] : null;
    }

    public function apply(array $data, \App\Models\User $actor): array
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($data, $actor) {
            \Illuminate\Support\Facades\DB::table('wintouch_settings')->lockForUpdate()->find(1);
            $snapshot = app(DocumentObservation::class)->report($data['from'], $data['to']);
            abort_unless($snapshot['documentRun'] === $data['run'], 409, 'O índice mudou. Atualize a análise.');
            $preview = $this->analyse($snapshot, $data['from'], $data['to']);
            $batch = collect($preview['rows'])->whereNotNull('plan');
            abort_if($batch->isEmpty() || $preview['refresh'], 409, 'A análise precisa de ser atualizada.');
            $banks = BankStatement::whereIn('id', $batch->pluck('plan.bank'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $restores = $batch->pluck('plan.restore')->filter();
            if ($restores->isNotEmpty()) {
                \App\Models\User::whereIn('id', $restores->pluck('owner'))->orderBy('id')->lockForUpdate()->get();
                Invoice::whereIn('id', $restores->pluck('reference'))->orderBy('id')->lockForUpdate()->get();
            }
            $fees = Invoice::whereIn('id', $batch->pluck('plan.invoices')->flatten())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $links = $batch->filter(fn ($row) => $row['plan']['link']);
            if ($links->isNotEmpty()) {
                \App\Models\Payment::whereIn('id', $links->pluck('plan.link.payment'))->orderBy('id')->lockForUpdate()->get();
                $entryIds = $links->pluck('plan.link.entry')->filter();
                if ($entryIds->isNotEmpty()) {
                    \App\Models\FinancialEntry::whereIn('id', $entryIds)->orderBy('id')->lockForUpdate()->get();
                    \App\Models\PaymentAllocation::whereIn('financial_entry_id', $entryIds)->orderBy('id')->lockForUpdate()->get();
                    FiscalDocumentRequest::whereIn('financial_entry_id', $entryIds)->orderBy('id')->lockForUpdate()->get();
                }
                $invoiceIds = $links->pluck('plan.invoices')->flatten();
                \App\Models\PaymentAllocation::whereIn('invoice_id', $invoiceIds)->orderBy('id')->lockForUpdate()->get();
                FiscalDocumentRequest::whereIn('invoice_id', $invoiceIds)->orderBy('id')->lockForUpdate()->get();
            }
            $check = $this->analyse(app(DocumentObservation::class)->report($data['from'], $data['to']), $data['from'], $data['to']);
            abort_unless(!$check['refresh'] && hash_equals($check['fingerprint'], $data['fingerprint'])
                && hash_equals($preview['fingerprint'], $check['fingerprint']), 409, 'Os dados mudaram. Atualize a análise.');
            foreach ($batch as $row) {
                $bank = $banks->get($row['plan']['bank']);
                $targets = $fees->only($row['plan']['invoices']);
                if ($restore = $row['plan']['restore']) {
                    abort_if(Invoice::where('user_id', $restore['owner'])->where('tipo', 'mensalidade')
                        ->where('mes', $restore['month'])->exists(), 409);
                    $new = $this->historicalFee($restore, $row['cents'], $row['id']);
                    $new->saveOrFail();
                    $new->items()->create(['descricao' => $row['lines'][0], 'quantidade' => 1,
                        'valor_unitario' => $new->valor_total, 'total_linha' => $new->valor_total, 'imposto_percentual' => 0]);
                    $targets->push($new);
                }
                abort_unless($bank && count($targets) === count($row['plan']['invoices']) + (int) (bool) $restore
                    && ($row['plan']['link'] || app(\App\Services\Financeiro\BankReconciliationSuggestionService::class)
                        ->receiptCandidate($bank, $targets, $actor, $row['number'], $restore['month'] ?? null)), 409);
                $requests = collect();
                foreach ($targets as $fee) {
                    $requests->push($fee->fiscalDocumentRequests()->sole());
                    abort_unless($fee->fresh()->estado_pagamento === 'pago' && $bank->fresh()->conciliado, 409);
                }
                if ($row['plan']['link']['signup'] ?? null) {
                    $requests->push(FiscalDocumentRequest::findOrFail($row['plan']['link']['signup']));
                }
                foreach ($requests as $request) {
                    app(\App\Services\Financeiro\FiscalDocumentRequestService::class)->markIssued($request, [
                        'external_document_number' => $row['number'], 'external_document_id' => $row['id'],
                        'external_series' => $row['series'], 'issued_at' => $row['date'],
                        'document_type' => FiscalDocumentRequest::DOCUMENT_TYPE_INVOICE_RECEIPT,
                    ], $actor->id);
                }
            }

            return ['confirmed' => $batch->count(), 'linked' => $links->count(), 'restored' => $restores->count(), 'settled' => $fees->count() + $restores->count() - $links->pluck('plan.invoices')->flatten()->count()];
        });
    }
}
