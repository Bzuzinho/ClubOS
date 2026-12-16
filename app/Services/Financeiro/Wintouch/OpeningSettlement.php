<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use App\Models\{AccountCredit, BankStatement, FinancialEntry, Invoice, Payment, User};
use App\Services\Financeiro\{AccountCreditService, FinancialSettlementService, MonthlyFeeSettingsService};
use App\Services\Members\MemberIdentityDisplayResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OpeningSettlement
{
    // Folha 2627, com as retificações do clube. Nomes normalizados em resumo SHA-256.
    private const USERS = [
        16 => '798bfdc684b02d77e2a7335d2e673c9504b3b52b8fcf6093981f54c065a3a11b',
        28 => '0ec8f92c737e9f57f7c26130eed6e7baf66fcbc4cc1e40703b60326ea453b0c4',
        41 => '122fd31a386e99563e36bad5758a827a7a1988178cb5b0040eb4a21ed2248c00',
        43 => '22ee79249f1d4140e20ccf437ebf2b6f84b739c7c58eab8b1978a89ab1d4913c',
        47 => 'cf0e7f1894ba5ac15c308a6c042141fe2d10a08fdf4b79f4aec12fed1983e7c7',
        59 => '216852dbd40f9323eee5e79f32bb796ffd11eb88da62278e5af16c6d5c2a3e8f',
        25 => '0e0734a2d7e4da896ac0b3dbce5276e8df96286911a85e896a061ec4e3b25e20',
        2 => '9533f9565fd03303334adbb662c2bf75b13762db24e0fdc7992d016619e58b74',
        74 => 'c902f16ff2a677f50f4d154b91a0bb56426318de84a115c06e9ca13de32d98b0',
        1091 => '7ed2ab410218449b84c7aebc9f6de29c25a74207a83088395981a9cd9691b58c',
    ];

    public const DEBTS = [
        16 => [2026, 5, 25], 28 => [2025, 3, 25], 41 => [2026, 7, 25],
        43 => [2026, 1, 30], 47 => [2026, 5, 25], 59 => [2026, 5, 25],
    ];

    public function apply(string $actor): array
    {
        return DB::transaction(function () use ($actor) {
            $settings = DB::table('wintouch_settings')->lockForUpdate()->find(1);
            abort_unless($settings?->enterprise_code === '0653', 409);
            $names = app(MemberIdentityDisplayResolver::class);
            $people = User::with('dadosPessoais')->get()->groupBy(fn ($u) =>
                hash('sha256', strtolower(trim(Str::ascii($names->displayName($u))))));
            $users = [];
            foreach (self::USERS as $line => $hash) {
                $matches = $people->get($hash, collect());
                if ($matches->count() === 1) {
                    $users[$line] = $matches->first()->id;
                }
            }
            User::whereIn('id', array_values($users))->orderBy('id')->lockForUpdate()->get();
            $rows = BankStatement::whereBetween('data_movimento', ['2026-09-01', '2026-09-30'])
                ->orderBy('id')->lockForUpdate()->get()->groupBy(fn ($s) => OpeningEvidence::key($s));
            $result = [];
            foreach (OpeningEvidence::ROWS as $key => [$line, $expected, $refs, $part]) {
                if (!$part) {
                    continue;
                }
                $group = $rows->get($key, collect());
                $s = $group->first();
                $before = [1075 => 4500, 1086 => 5000, 1091 => 3000][$line] ?? 0;
                $tag = 'Transição 25/26 · Conciliação '.$line;
                if ($group->count() !== 1 || (int) round($s->valor * 100) !== $expected) {
                    $result[] = $line.' · verificar extrato';
                    continue;
                }
                if ((int) round($s->valor_conciliado * 100) !== $before
                    || (int) round($s->availableForReceipt() * 100) !== $expected - $before) {
                    $result[] = $line.' · sem alteração';
                    continue;
                }
                $this->step($result, (string) $line, function () use ($s, $part, $actor, $tag, $line, $users, $before) {
                    $options = ['created_by' => $actor, 'map_rule' => 'opening_2526', 'notes' => $tag,
                        'map_metadata' => ['opening_row' => $line], 'allocated_at' => $s->data_movimento];
                    $service = app(FinancialSettlementService::class);
                    if ($line === 1091) {
                        abort_unless(isset($users[1091]), 409);
                        $fees = Invoice::where('tipo', 'mensalidade')->where('user_id', $users[1091])
                            ->whereBetween('mes', ['2026-02','2026-07'])->lockForUpdate()->get();
                        abort_unless($fees->count() === 6 && $fees->pluck('mes')->unique()->count() === 6
                            && $fees->every(fn ($f) => !$f->oculta && (float) $f->valor_total === 30.0
                                && (float) $f->valor_em_aberto === 30.0 && !$f->fiscalDocumentRequests()->exists()), 409);
                        $service->settleMixedAllocations($s, $fees->map(fn ($f) => ['invoice_id' => $f->id,
                            'amount' => 30, 'notes' => $tag])->all(), $options + ['opening_settlement' => $this]);
                    } else {
                        $entry = FinancialEntry::firstOrCreate(['origem_tipo' => 'opening_2526', 'origem_id' => $s->id], [
                            'tipo' => 'receita', 'categoria' => 'Liquidação da época anterior', 'descricao' => $tag,
                            'origem_modulo' => 'financeiro', 'data' => $s->data_movimento, 'bank_statement_id' => $s->id,
                            'valor' => $part / 100, 'valor_pago' => 0, 'valor_em_aberto' => $part / 100,
                            'centro_custo_id' => $s->centro_custo_id, 'estado' => 'pendente',
                        ]);
                        abort_unless((int) round($entry->valor_em_aberto * 100) === $part, 409);
                        $service->settleFinancialEntries([['financial_entry_id' => $entry->id, 'amount' => $part / 100]],
                            $options + ['bank_statement_id' => $s->id, 'amount' => $s->valor, 'payment_date' => $s->data_movimento,
                                'description' => $s->descricao, 'source' => Payment::SOURCE_BANK_STATEMENT]);
                    }
                    abort_unless((int) round($s->fresh()->valor_conciliado * 100) === $before + $part, 409);
                    return ($part / 100).' € conciliados';
                });
            }
            foreach (self::DEBTS as $line => [$year, $first, $rate]) {
                $this->step($result, '2627/'.$line, function () use ($line, $year, $first, $rate, $users, $actor) {
                    abort_unless(isset($users[$line]), 409, 'ficha por identificar');
                    $created = 0;
                    foreach (range($first, 7) as $month) {
                        $date = Carbon::createMidnightDate($year, $month, 1);
                        $period = $date->format('Y-m');
                        $existing = Invoice::where('user_id', $users[$line])->where('tipo','mensalidade')
                            ->where(fn ($q) => $q->where('mes', $period)->orWhereBetween('data_fatura', [$date, $date->copy()->endOfMonth()]))
                            ->lockForUpdate()->get();
                        if ($existing->isNotEmpty()) {
                            abort_unless($existing->count() === 1 && $existing->first()->mes === $period
                                && (float) $existing->first()->valor_total === (float) $rate, 409);
                            continue;
                        }
                        $fee = Invoice::create(['user_id' => $users[$line], 'tipo' => 'mensalidade', 'mes' => $period,
                            'oculta' => false, 'data_fatura' => $date, 'data_emissao' => $date,
                            'data_vencimento' => app(MonthlyFeeSettingsService::class)->resolveDueDate($date),
                            'valor_total' => $rate, 'valor_pago' => 0, 'valor_em_aberto' => $rate,
                            'estado_pagamento' => 'vencido', 'observacoes' => 'Transição 2627 · linha '.$line.' · '.$actor]);
                        $fee->items()->create(['descricao' => 'Mensalidade '.$period, 'quantidade' => 1,
                            'valor_unitario' => $rate, 'total_linha' => $rate, 'imposto_percentual' => 0]);
                        $created += $rate;
                    }
                    return $created.' € novos em dívida';
                });
            }
            foreach ([25 => [25, 25, '2026-10'], 2 => [35, 35, '2026-10'], 74 => [35, 30, '2026-09']] as $line => [$total, $amount, $month]) {
                $this->step($result, 'Crédito '.$line, function () use ($users, $line, $total, $amount, $month, $actor) {
                    abort_unless(isset($users[$line]), 409, 'ficha por identificar');
                    $uid = $users[$line];
                    $tag = 'Transição 25/26 · crédito '.$line;
                    if (AccountCredit::withTrashed()->where('description', $tag)->exists()) {
                        return 'já registado';
                    }
                    abort_if(AccountCredit::where('user_id',$uid)->where('remaining_amount','>',0)->where('status','!=','cancelled')->exists(),409);
                    $fee = Invoice::where('user_id',$uid)->where('tipo','mensalidade')->where('mes',$month)->lockForUpdate()->sole();
                    abort_unless(!$fee->oculta && (float) $fee->valor_total === (float) $amount
                        && (float) $fee->valor_em_aberto === (float) $amount && !$fee->fiscalDocumentRequests()->exists(),409);
                    if ($line !== 74) {
                        $sep = Invoice::where('user_id',$uid)->where('tipo','mensalidade')->where('mes','2026-09')->sole();
                        abort_unless((float) $sep->valor_pago === (float) $amount, 409);
                    }
                    $credit = AccountCredit::create(['user_id'=>$uid, 'amount'=>$total, 'remaining_amount'=>$total,
                        'source'=>AccountCredit::SOURCE_MANUAL_ADJUSTMENT, 'status'=>AccountCredit::STATUS_AVAILABLE,
                        'description'=>$tag, 'created_by'=>$actor]);
                    app(AccountCreditService::class)->applyToInvoice($credit, $fee, $amount,
                        ['created_by'=>$actor,'applied_at'=>$month.'-01','metadata'=>['origin'=>$tag]]);
                    $fee->refresh();
                    abort_unless($fee->estado_pagamento === 'pago',409);
                    $fee->forceFill(['data_pagamento'=>$month.'-01','pagamento_observacoes'=>$tag])->save();
                    return $amount.' € aplicados · '.($total-$amount).' € disponíveis';
                });
            }
            return $result;
        });
    }

    private function step(array &$result, string $label, callable $work): void
    {
        try {
            $result[] = $label.' · '.DB::transaction($work);
        } catch (\Throwable $e) {
            report($e);
            $reason = $e instanceof \Illuminate\Database\QueryException ? 'BD '.$e->getCode() : class_basename($e);
            $result[] = $label.' · '.($e->getMessage() === 'ficha por identificar' ? $e->getMessage() : 'rever ('.$reason.')');
        }
    }
}
