<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Services\AccessControl\AdministratorAuthority;
use App\Services\AccessControl\ResolveCurrentUserType;
use App\Services\Eventos\EventComponentCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ExternalEntryController extends Controller
{
    private function areas(Event $event): array
    {
        $user = request()->user();
        abort_unless(app(AdministratorAuthority::class)->isAdministrator($user) || app(ResolveCurrentUserType::class)($user) !== null, 403);

        return $event->componentes ?? EventComponentCatalog::legacy($event);
    }

    public function index(Event $event)
    {
        $areas = $this->areas($event);
        $kinds = [];
        if (in_array('clubes', $areas, true)) {
            $kinds[] = 'club';
        }
        if (in_array('inscricoes', $areas, true)) {
            $kinds[] = 'athlete';
        }
        $entries = DB::table('external_event_entries as e')->join('external_parties as p', 'p.id', '=', 'e.party_id')->where('e.event_id', $event->id)
            ->orderBy('p.name')->get(['e.id', 'e.party_id', 'e.club_id', 'e.cancelled_at', 'p.name', 'p.kind', 'p.reference']);

        return response()->json(['entries' => $entries, 'parties' => DB::table('external_parties')->whereIn('kind', $kinds)->orderBy('name')->get(['id', 'name', 'reference', 'kind']),
            'admin' => app(AdministratorAuthority::class)->isAdministrator(request()->user())])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Event $event)
    {
        $this->areas($event);
        $data = $request->validate([
            'kind' => 'required|in:club,athlete', 'party_id' => 'nullable|uuid', 'club_id' => 'nullable|uuid',
            'name' => 'required_without:party_id|nullable|string|max:150', 'reference' => 'nullable|string|max:50',
            'action' => 'required|in:register,cancel,restore,transfer',
        ]);

        return DB::transaction(function () use ($data, $event, $request) {
            $event = Event::lockForUpdate()->findOrFail($event->id);
            $areas = $this->areas($event);
            $club = $data['kind'] === 'club';
            $action = $data['action'];
            abort_unless(in_array($club ? 'clubes' : 'inscricoes', $areas, true), 422, 'Área desativada.');
            $entries = DB::table('external_event_entries')->where('event_id', $event->id);
            $id = $data['party_id'] ?? null;
            if (! $id) {
                abort_unless($action === 'register', 422);
                $name = Str::squish($data['name']);
                $ref = Str::upper(Str::squish($data['reference'] ?? ''));
                $hash = hash('sha256', $data['kind'].'|'.($ref !== '' ? 'ref:'.$ref : 'name:'.Str::lower($name)));
                $id = (string) Str::uuid();
                $created = DB::table('external_parties')->insertOrIgnore(['id' => $id, 'name' => $name, 'kind' => $data['kind'], 'reference' => $ref ?: null, 'identity_hash' => $hash, 'created_at' => now(), 'updated_at' => now()]);
                if (! $created) {
                    throw ValidationException::withMessages(['name' => 'A ficha já existe. Selecione-a na lista. Para homónimos, indique uma referência distinta.']);
                }
            }
            abort_unless(DB::table('external_parties')->where('id', $id)->where('kind', $data['kind'])->exists(), 422);
            $query = (clone $entries)->where('party_id', $id);
            $current = $query->first();
            $audit = ['updated_at' => now(), 'updated_by' => $request->user()->id];
            if ($action === 'cancel') {
                abort_unless($current && ! $current->cancelled_at, 422);
                abort_if((clone $entries)->whereNull('cancelled_at')->where('club_id', $id)->exists(), 422, 'Reatribua ou cancele os atletas deste clube primeiro.');
                $this->checkDocuments($current->id);
                $query->update($audit + ['cancelled_at' => now()]);
            } else {
                $parent = $data['club_id'] ?? null;
                if ($parent) {
                    abort_if($club || ! in_array('clubes', $areas, true) || ! (clone $entries)->join('external_parties as p', 'p.id', '=', 'party_id')->where('p.kind', 'club')->where('party_id', $parent)->whereNull('cancelled_at')->exists(), 422, 'Escolha um clube ativo neste evento.');
                }
                $values = $audit + ['club_id' => $parent, 'cancelled_at' => null];
                if ($action === 'register') {
                    abort_if($current !== null, 422, 'Já existe uma inscrição nesta edição. Use a lista para a alterar ou reativar.');
                    $entries->insert($values + ['id' => (string) Str::uuid(), 'party_id' => $id, 'event_id' => $event->id, 'created_at' => now()]);
                } else {
                    abort_unless($current && ($action === 'restore' ? $current->cancelled_at : (! $club && ! $current->cancelled_at)), 422);
                    $this->checkDocuments($current->id);
                    $query->update($values);
                }
            }

            return $this->index($event);
        });
    }

    private function checkDocuments(string $id): void
    {
        abort_if(DB::table('external_entry_receipts')->where('entry_id', $id)->exists(), 422, 'Reveja primeiro a receita associada.');
        abort_if(DB::table('event_document_links')->where('entry_id',$id)->exists(),422,'Reveja primeiro o documento associado.');
    }
}
