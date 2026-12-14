<?php

declare(strict_types=1);

namespace App\Services\Eventos;

use App\Models\Event;
use App\Models\FinancialEntry;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ExternalEntryFinance
{
    private function cents(?string $value): int
    {
        return (int) str_replace('.', '', $value ?? '0.00');
    }

    public function eligible(): Builder
    {
        return FinancialEntry::query()->where('tipo', 'receita')->where('valor', '>', 0)
            ->whereNull('user_id')->whereNull('fatura_id')
            ->where(fn ($q) => $q->whereNull('origem_tipo')->orWhereNotIn('origem_tipo', ['payment_allocation', 'account_credit']))
            ->where(fn ($q) => $q->whereNull('payment_id')->orWhereHas('payment', fn ($p) => $p->where('status', Payment::STATUS_CONFIRMED)->whereNull('cancelled_at')))
            ->whereIn('estado', ['pago', 'parcial', 'pago_parcial'])
            ->where(fn ($q) => $q->where('valor_pago', '>', 0)->orWhere(fn ($q) => $q->where('estado', 'pago')->whereNull('valor_pago')));
    }

    private function receipt(FinancialEntry $entry): array
    {
        return ['id' => $entry->id, 'date' => $entry->data->toDateString(), 'description' => $entry->descricao, 'reference' => $entry->documento_ref,
            'amount' => $this->cents($entry->valor_pago ?? $entry->valor)];
    }

    public function report(Event $event, ?string $search): array
    {
        $rates = ['base' => $this->cents($event->taxa_inscricao), 'races' => $this->cents($event->custo_inscricao_por_prova),
            'starts' => $this->cents($event->custo_inscricao_por_salto), 'relays' => $this->cents($event->custo_inscricao_estafeta)];
        $entries = DB::table('external_event_entries as e')->join('external_parties as p', 'p.id', '=', 'e.party_id')
            ->where('e.event_id', $event->id)->whereNull('e.cancelled_at')->orderBy('p.name')
            ->get(['e.id', 'e.club_id', 'e.party_id', 'p.kind', 'p.name', 'p.reference', 'e.races', 'e.starts', 'e.relays']);
        $teams = $entries->whereNotNull('club_id')->groupBy('club_id');
        $links = DB::table('external_entry_receipts')->whereIn('entry_id', $entries->pluck('id'))->get();
        $payments = $this->eligible()->whereIn('id', $links->pluck('financial_entry_id'))->get()->keyBy('id');
        $byEntry = $links->groupBy('entry_id');
        $company = DB::table('wintouch_settings')->whereNotNull('encrypted_key')->value('enterprise_id');
        $docs = DB::table('event_document_links')->where('event_id', $event->id)->where('category', 'inscricao')->where('enterprise_id', $company)->get()->countBy('entry_id');
        $rows = [];
        foreach ($entries->whereNull('club_id') as $payer) {
            $club = $payer->kind === 'club';
            $members = $club ? ($teams[$payer->party_id] ?? collect()) : collect([$payer]);
            $missing = ($club && $members->isEmpty()) || ($club && $rates['relays'] > 0 && $payer->relays === null);
            $expected = $rates['base'] * $members->count() + ($club ? $rates['relays'] * ($payer->relays ?? 0) : 0);
            foreach ($members as $member) {
                foreach (['races', 'starts'] as $key) {
                    $missing = $missing || ($rates[$key] > 0 && $member->$key === null);
                    $expected += $rates[$key] * ($member->$key ?? 0);
                }
            }
            $receipts = [];
            $paid = 0;
            foreach ($byEntry[$payer->id] ?? [] as $link) {
                $payment = $payments[$link->financial_entry_id] ?? null;
                $receipt = $payment ? $this->receipt($payment) : null;
                $paid += $receipt['amount'] ?? 0;
                $receipts[] = ['link' => $link->id, 'receipt' => $receipt];
            }
            $rows[] = ['id' => $payer->id, 'name' => $payer->name, 'reference' => $payer->reference, 'club' => $club, 'members' => $members->values(),
                'relays' => $payer->relays, 'expected' => $expected, 'paid' => $paid, 'incomplete' => $missing, 'receipts' => $receipts, 'documents' => $docs[$payer->id] ?? 0];
        }
        $candidates = [];
        if ($search !== null) {
            $candidates = $this->eligible()->whereNotExists(fn ($q) => $q->from('external_entry_receipts')->whereColumn('financial_entry_id', 'financial_entries.id'))
                ->where(fn ($q) => $q->where('documento_ref', $search)->orWhereLike('descricao', '%'.$search.'%'))
                ->latest('data')->limit(30)->get()->map(fn ($entry) => $this->receipt($entry));
        }

        return compact('rows','rates','candidates');
    }
}
