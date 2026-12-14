<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Services\AccessControl\AdministratorAuthority;
use App\Services\Eventos\EventComponentCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EventDocumentController extends Controller
{
    private function enterprise(): string
    {
        abort_unless(app(AdministratorAuthority::class)->isAdministrator(request()->user()), 403);
        $setting = DB::table('wintouch_settings')->find(1);
        abort_unless($setting?->encrypted_key && $setting->enterprise_id, 409, 'Ligue a Wintouch para consultar o índice.');

        return $setting->enterprise_id;
    }

    private function snapshot(string $enterprise, string $resource, ?string $id = null): array
    {
        $run = DB::table('wintouch_sync_runs')->where('enterprise_id', $enterprise)->where('resource', $resource)->whereNotNull('completed_at')->latest('completed_at')->value('id');
        if (! $run) {
            return [];
        }
        $rows = DB::table('wintouch_sync_rows')->where('run_id', $run)->when($id, fn ($q) => $q->where('remote_id', $id))->pluck('encrypted_data', 'remote_id');

        return $rows->map(fn ($value) => json_decode(Crypt::decryptString($value), true, flags: JSON_THROW_ON_ERROR))->all();
    }

    public function index(Request $request, Event $event)
    {
        $enterprise = $this->enterprise();
        $number = $request->validate(['number' => 'nullable|string|max:60'])['number'] ?? null;
        $links = DB::table('event_document_links')->where('enterprise_id', $enterprise)->get()->keyBy(fn ($l) => $l->resource.$l->remote_id);
        $types = $this->snapshot($enterprise, 'document_types');
        $clients = $this->snapshot($enterprise, 'entities');
        $series = $this->snapshot($enterprise, 'document_series');
        $documents = [];
        foreach (['product_documents', 'settlement_documents'] as $resource) {
            foreach ($this->snapshot($enterprise, $resource) as $id => $row) {
                $link = $links->pull($resource.$id);
                if ($link ? $link->event_id !== $event->id : (! $number || (string) ($row['DocumentNumber'] ?? '') !== $number)) {
                    continue;
                }
                $label = implode(' · ', array_filter([
                    $types[strtolower($row['DocumentTypeID'] ?? '')]['Code'] ?? $resource,
                    $series[strtolower($row['DocumentSerieID'] ?? '')]['SerieID'] ?? null,
                    $row['DocumentNumber'] ?? null, substr($row['Date'] ?? '', 0, 10),
                    $clients[strtolower($row['EntityID'] ?? '')]['Name'] ?? 'Cliente por confirmar',
                ]));
                $documents[] = compact('resource', 'id', 'label', 'link');
            }
        }
        foreach ($links as $link) {
            if ($link->event_id === $event->id) {
                $documents[] = ['id' => $link->remote_id, 'resource' => $link->resource, 'label' => 'Documento fora do índice atual', 'link' => $link];
            }
        }

        return response()->json(['documents' => $documents, 'sponsors' => DB::table('sponsors')->orderBy('nome')->get(['id', 'nome'])])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Event $event)
    {
        $enterprise = $this->enterprise();
        $data = $request->validate(['unlink' => 'nullable|uuid', 'resource' => 'required_without:unlink|in:product_documents,settlement_documents', 'remote_id' => 'required_without:unlink|uuid', 'category' => 'required_without:unlink|in:inscricao,donativo,patrocinio', 'target' => 'required_without:unlink|uuid']);

        return DB::transaction(function () use ($data, $enterprise, $request, $event) {
            $event = Event::lockForUpdate()->findOrFail($event->id);
            $links = DB::table('event_document_links');
            if (isset($data['unlink'])) {
                abort_unless($links->where('event_id', $event->id)->where('enterprise_id', $enterprise)->where('id', $data['unlink'])->delete(), 404);

                return response()->noContent();
            }
            $areas = $event->componentes ?? EventComponentCatalog::legacy($event);
            $entry = $data['category'] === 'inscricao';
            abort_unless(in_array($entry ? 'inscricoes' : 'patrocinios', $areas, true), 422, 'Área inativa.');
            if ($entry) {
                abort_unless(DB::table('external_event_entries')->where('event_id', $event->id)->whereNull('cancelled_at')->whereNull('club_id')->where('id', $data['target'])->exists(), 422, 'Escolha o clube ou o atleta individual.');
            } else {
                abort_unless(DB::table('sponsors')->where('id', $data['target'])->exists(), 422);
            }
            abort_unless($this->snapshot($enterprise, $data['resource'], $data['remote_id']), 422, 'Documento indisponível.');
            $saved = $links->insertOrIgnore(['id' => (string) Str::uuid(), 'enterprise_id' => $enterprise, 'event_id' => $event->id, 'resource' => $data['resource'], 'remote_id' => strtolower($data['remote_id']), 'category' => $data['category'], ($entry ? 'entry_id' : 'sponsor_id') => $data['target'], 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            abort_unless($saved,409,'O documento já foi associado.');

            return response()->noContent();
        });
    }
}
