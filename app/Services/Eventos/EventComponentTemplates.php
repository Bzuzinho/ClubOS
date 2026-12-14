<?php

declare(strict_types=1);

namespace App\Services\Eventos;

use App\Models\EventType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class EventComponentTemplates
{
    public function custom(): array
    {
        return DB::table('event_component_templates')->orderBy('name')->pluck('components', 'name')
            ->map(fn ($json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR))->all();
    }

    public function defaults(): array
    {
        return DB::table('event_component_defaults as d')->join('event_types as t', 't.id', '=', 'd.event_type_id')
            ->get(['t.nome', 'd.template'])->mapWithKeys(fn ($row) => [
                trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(Str::ascii($row->nome))), '_') => $row->template,
            ])->all();
    }

    public function change(array $data): void
    {
        DB::transaction(function () use ($data) {
            $name = $data['name'] ?? null;
            $templates = DB::table('event_component_templates');
            $defaults = DB::table('event_component_defaults');
            $custom = $name && $templates->where('name', $name)->lockForUpdate()->first();
            $base = isset(EventComponentCatalog::templates()[$name]);
            if ($data['action'] === 'assign') {
                $type = EventType::lockForUpdate()->findOrFail($data['type']);
                if ($name === null) {
                    $defaults->where('event_type_id', $type->id)->delete();
                } elseif ($custom || $base) {
                    $defaults->upsert([['event_type_id' => $type->id, 'template' => $name]], ['event_type_id'], ['template']);
                } else {
                    throw ValidationException::withMessages(['name' => 'Modelo inexistente.']);
                }

                return;
            }
            if ($base || ($data['action'] === 'create' ? $custom : ! $custom)) {
                throw ValidationException::withMessages(['name' => 'Nome ocupado ou modelo indisponível.']);
            }
            if ($data['action'] === 'delete') {
                $defaults->where('template', $name)->delete();
                $templates->delete();

                return;
            }
            $values = ['components' => json_encode($data['components'], JSON_THROW_ON_ERROR)];
            if ($data['action'] === 'create') {
                $templates->insert(['name' => $name] + $values);
            } else {
                $templates->update($values);
            }
        });
    }
}
