<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use App\Models\AccountCredit;
use App\Models\BankStatement;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Services\Financeiro\BankDescriptionParser;
use App\Services\Financeiro\MonthlyFeeSettingsService;
use App\Services\Members\MemberIdentityDisplayResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SeasonCarry
{
    public function __construct(private BankDescriptionParser $parser, private MemberIdentityDisplayResolver $names) {}

    private function months(string $description): array
    {
        $text = strtolower(trim(Str::ascii($description)));
        if ($text === 'mensalidade de julho em falta') {
            return ['2026-07'];
        }
        if (!preg_match('/^mensalidades? (dos meses|em falta|de 2025):\s*((?:0[1-7],\s*)*0[1-7])(?: em falta)?$/D', $text, $match)) {
            return [];
        }
        $year = $match[1] === 'de 2025' ? '2025' : '2026';
        $months = array_map(fn ($m) => $year.'-'.trim($m), explode(',', $match[2]));

        return count(array_unique($months)) === count($months) ? $months : [];
    }

    public function preview(array $archive): array
    {
        if (!$archive['carry']) {
            return ['carry' => [], 'token' => null];
        }
        $normalize = fn ($name) => $this->parser->normalizeAlias($name);
        $people = User::with('dadosPessoais')->get()->groupBy(fn ($u) => $normalize($this->names->displayName($u)));
        $byName = collect($archive['lines'])->groupBy(fn ($l) => $normalize($l['name']));
        $counts = collect($archive['carry'])->countBy(fn ($r) => $normalize($r['name']));
        $bank = BankStatement::where('valor', '>', 0)->whereDate('data_movimento', '>=', '2026-09-01')
            ->get()->groupBy(fn ($b) => $normalize($this->parser->extractAliasAfterDe((string) $b->descricao) ?? (string) $b->descricao));
        $rows = [];
        foreach ($archive['carry'] as $row) {
            $name = $normalize($row['name']);
            $users = $people->get($name, collect());
            $user = $users->count() === 1 ? $users->first() : null;
            $lines = $byName->get($name, collect())->where('month', '!=', 'inscrição');
            $months = $this->months((string) $row['description']);
            $rates = $lines->pluck('due')->filter()->unique();
            $rate = $rates->count() === 1 ? $rates->first() : 0;
            $payers = $lines->pluck('payer')->map($normalize)->filter()->unique();
            $families = $user ? DB::table('familia_user as m')->join('familias as f', 'm.familia_id', '=', 'f.id')
                ->where('f.ativo', true)->where('m.user_id', $user->id)->pluck('m.familia_id') : collect();
            $relatives = $families->isEmpty() ? collect() : DB::table('familia_user')->whereIn('familia_id', $families)->pluck('user_id');
            $aliases = $people->filter(fn ($members) => $members->pluck('id')->intersect($relatives)->isNotEmpty())->keys();
            $movements = $payers->concat([$name])->concat($aliases)->filter()->unique()->flatMap(fn ($payer) => $bank->get($payer, collect()))->unique('id');
            $bankCount = $movements->count();
            $bankAmount = $movements->sum(fn ($m) => (int) round($m->valor * 100));
            $expected = $rate * count($months);
            $remaining = [];
            $paid = $open = 0;
            $conflict = false;
            $credit = $row['amount'] > 0;
            $existing = $user ? Invoice::where('user_id', $user->id)->where('tipo', 'mensalidade')->get() : collect();
            $checkMonths = $credit && str_contains(strtolower((string) $row['description']), 'setembro e outubro')
                ? ['2026-09', '2026-10'] : $months;
            foreach ($checkMonths as $month) {
                $found = $existing->filter(fn ($fee) => $fee->mes === $month || $fee->data_fatura?->format('Y-m') === $month);
                if ($found->isEmpty()) {
                    $remaining[] = $month;
                    continue;
                }
                $fee = $found->first();
                $value = (int) round($fee->valor_pago * 100);
                $balance = (int) round($fee->valor_em_aberto * 100);
                if ($found->count() !== 1 || $fee->mes !== $month || $fee->oculta || $value < 0 || $balance < 0
                    || $value + $balance !== (int) round($fee->valor_total * 100)
                    || (!$credit && (int) round($fee->valor_total * 100) !== $rate)) {
                    $conflict = true;
                    continue;
                }
                $paid += $value;
                $open += $balance;
            }
            $reason = match (true) {
                $credit => 'Adiantamento · conferir distribuição familiar e pagamentos posteriores',
                !$months => 'Confirmar meses e ano',
                $months[0] < '2025-09' => 'Época 2024/25 · validar no ano de origem',
                $counts[$name] !== 1 || $lines->pluck('row')->unique()->count() !== 1 || $rate <= 0 => 'Confirmar tarifa e titular no Excel',
                $expected !== -$row['amount'] => 'Os meses indicados somam '.number_format($expected / 100, 2, ',', ' ').' €',
                !$user || !str_contains($name, ' ') => 'Identificação do atleta por confirmar',
                $lines->whereIn('month', $months)->contains(fn ($l) => $l['receipt'] || $l['paid']) => 'Já existe pagamento ou recibo no Excel',
                $conflict => 'Verificar mensalidades existentes',
                !$remaining => 'Mensalidades já registadas',
                !$existing->contains(fn ($fee) => $fee->mes === '2026-09' && !$fee->oculta) => 'Confirmar inscrição de setembro',
                $existing->contains(fn ($fee) => !$fee->mes && !$fee->data_fatura) => 'Verificar mensalidades sem período',
                $bankCount > 0 => 'Conferir transferências do ordenante',
                $payers->count() !== 1 => 'Confirmar ordenante',
                Payment::where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('family_id', $families))->confirmed()->whereDate('payment_date', '>=', '2026-09-01')->exists()
                    || AccountCredit::where(fn ($q) => $q->where('user_id', $user->id)->orWhereIn('family_id', $families))->where('remaining_amount', '>', 0)->exists() => 'Conferir pagamentos ou créditos existentes',
                default => null,
            };
            $plan = $reason === null ? ['owner' => $user->id, 'months' => $remaining, 'rate' => $rate] : null;
            $rows[] = $row + compact('plan', 'reason', 'paid', 'open', 'bankCount', 'bankAmount');
        }

        return ['carry' => $rows, 'token' => collect($rows)->contains(fn ($r) => $r['plan'] !== null)
            ? hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)) : null];
    }

    public function apply(string $token, string $run, string $actor): int
    {
        return DB::transaction(function () use ($token, $run, $actor) {
            $setting = DB::table('wintouch_settings')->lockForUpdate()->find(1);
            abort_unless($setting?->encrypted_key && DB::table('wintouch_sync_runs')->where('id', $run)
                ->where('enterprise_id', $setting->enterprise_id)->where('resource', 'product_documents')->whereNotNull('completed_at')->exists(), 409);
            $archive = SeasonHistory::load($setting->enterprise_id);
            abort_unless($archive, 409);
            $owners = collect($this->preview($archive)['carry'])->pluck('plan.owner')->filter();
            abort_if($owners->isEmpty(), 409);
            User::whereIn('id', $owners)->orderBy('id')->lockForUpdate()->get();
            Invoice::whereIn('user_id', $owners)->orderBy('id')->lockForUpdate()->get();
            $fresh = $this->preview($archive);
            abort_unless($fresh['token'] && hash_equals($fresh['token'], $token), 409);
            $created = 0;
            foreach ($fresh['carry'] as $row) {
                if (!($plan = $row['plan'])) {
                    continue;
                }
                foreach ($plan['months'] as $month) {
                    $date = Carbon::parse($month.'-01');
                    $amount = $plan['rate'] / 100;
                    $fee = Invoice::create([
                        'user_id' => $plan['owner'], 'tipo' => 'mensalidade', 'mes' => $month, 'oculta' => false,
                        'data_fatura' => $date, 'data_emissao' => $date,
                        'data_vencimento' => app(MonthlyFeeSettingsService::class)->resolveDueDate($date),
                        'valor_total' => $amount, 'valor_pago' => 0, 'valor_em_aberto' => $amount,
                        'estado_pagamento' => 'vencido', 'observacoes' => 'Transição Excel 2627 · linha '.$row['row'].' · '.$actor,
                    ]);
                    $fee->items()->create(['descricao' => 'Mensalidade '.$month, 'quantidade' => 1,
                        'valor_unitario' => $amount, 'total_linha' => $amount, 'imposto_percentual' => 0]);
                    $created++;
                }
            }

            return $created;
        });
    }
}
