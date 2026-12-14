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
use Illuminate\Validation\Rule;

final class EventWorkController extends Controller
{
    private function guard(): void
    {
        $user = request()->user();
        abort_unless(app(AdministratorAuthority::class)->isAdministrator($user)
            || app(ResolveCurrentUserType::class)($user) !== null, 403);
    }

    public function index(Event $event)
    {
        $this->guard();

        return DB::table('event_work_items')->where('event_id', $event->id)->orderBy('created_at')
            ->get(['id', 'component', 'title', 'responsible', 'due_on', 'completed_at']);
    }

    public function store(Request $request, Event $event)
    {
        $this->guard();
        $editing = $request->has('id');
        $data = $request->validate($editing ? ['id' => 'required|uuid', 'done' => 'required|boolean'] : [
            'component' => ['required', 'string', Rule::in(array_keys(EventComponentCatalog::labels()))],
            'title' => 'required|string|max:200', 'responsible' => 'nullable|string|max:100', 'due_on' => 'nullable|date_format:Y-m-d',
        ]);

        return DB::transaction(function () use ($request, $event, $data, $editing) {
            $event = Event::lockForUpdate()->findOrFail($event->id);
            $items = DB::table('event_work_items')->where('event_id', $event->id);
            $component = $editing ? $items->where('id', $data['id'])->firstOrFail()->component : $data['component'];
            abort_unless(in_array($component, $event->componentes ?? EventComponentCatalog::legacy($event), true), 422, 'Área inativa.');
            $audit = ['updated_at' => now(), 'updated_by' => $request->user()->id];
            if ($editing) {
                $items->update($audit + ['completed_at' => $data['done'] ? now() : null]);
            } else {
                $items->insert($audit + $data + ['id' => (string) Str::uuid(), 'event_id' => $event->id, 'created_at' => now()]);
            }

            return $this->index($event);
        });
    }
}
