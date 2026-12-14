<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccessControl\AdministratorAuthority;
use App\Services\Eventos\EventComponentCatalog;
use App\Services\Eventos\EventComponentTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class EventComponentTemplatesController extends Controller
{
    public function __invoke(Request $request, AdministratorAuthority $authority, EventComponentTemplates $templates): RedirectResponse
    {
        abort_unless($authority->isAdministrator($request->user()), 403);
        $templates->change($request->validate([
            'action' => 'required|in:create,edit,delete,assign',
            'type' => 'required_if:action,assign|uuid|exists:event_types,id',
            'name' => ['nullable', 'required_unless:action,assign', 'string', 'max:80', 'regex:/\p{L}/u', Rule::notIn(['__proto__', 'constructor', 'prototype'])],
            'components' => ['exclude_unless:action,create,edit', 'present', 'array', 'list', 'max:50'],
            'components.*' => ['string', 'distinct', Rule::in(array_keys(EventComponentCatalog::labels()))],
        ]));

        return back();
    }
}
