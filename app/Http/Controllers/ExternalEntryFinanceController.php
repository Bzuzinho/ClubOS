<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Services\AccessControl\AdministratorAuthority;
use App\Services\Eventos\EventComponentCatalog;
use App\Services\Eventos\ExternalEntryFinance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ExternalEntryFinanceController extends Controller
{
    private function guard(Event $event): void
    {
        abort_unless(app(AdministratorAuthority::class)->isAdministrator(request()->user()), 403);
        abort_if(array_diff(['financeiro', 'inscricoes'], $event->componentes ?? EventComponentCatalog::legacy($event)) !== [], 422, 'Ative Financeiro e Inscrições.');
    }

    public function index(Event $event, Request $request, ExternalEntryFinance $service)
    {
        $this->guard($event);
        $search = $request->validate(['search' => 'nullable|string|min:2|max:80'])['search'] ?? null;

        return response()->json($service->report($event, $search))->header('Cache-Control', 'private, no-store');
    }

    public function store(Event $event, Request $request, ExternalEntryFinance $service)
    {
        $this->guard($event);
        $data = $request->validate(['action' => 'required|in:counts,link,unlink', 'entry' => 'required|uuid',
            'payment' => 'required_if:action,link|uuid', 'link' => 'required_if:action,unlink|uuid']);
        DB::transaction(function () use ($data, $event, $request, $service) {
            $event = Event::lockForUpdate()->findOrFail($event->id);
            $this->guard($event);
            $query = DB::table('external_event_entries')->where('event_id', $event->id)->whereNull('cancelled_at')->where('id', $data['entry']);
            $entry = $query->firstOrFail();
            if ($data['action'] === 'counts') {
                $club = DB::table('external_parties')->where('id', $entry->party_id)->value('kind') === 'club';
                $rule = 'required|integer|min:0|max:9999';
                $counts = $request->validate($club ? ['relays' => $rule] : ['races' => $rule, 'starts' => $rule]);
                $query->update($counts + ['updated_at' => now(), 'updated_by' => $request->user()->id]);

                return;
            }
            abort_if($entry->club_id !== null, 422, 'Associe a receita ao clube.');
            $links = DB::table('external_entry_receipts');
            if ($data['action'] === 'unlink') {
                abort_unless($links->where('entry_id', $entry->id)->where('id', $data['link'])->delete(), 404);

                return;
            }
            $payment = $service->eligible()->lockForUpdate()->findOrFail($data['payment']);
            abort_unless($links->insertOrIgnore(['id' => (string) Str::uuid(), 'entry_id' => $entry->id, 'financial_entry_id' => $payment->id,
                'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]), 409, 'Receita já associada.');
        });

        return response()->noContent();
    }
}
