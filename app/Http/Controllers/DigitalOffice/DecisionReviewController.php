<?php

declare(strict_types=1);

namespace App\Http\Controllers\DigitalOffice;

use App\Models\User;
use App\Services\AccessControl\AdministratorAuthority;
use App\Services\DigitalOffice\DecisionQueue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class DecisionReviewController
{
    public function __invoke(Request $request, AdministratorAuthority $authority, DecisionQueue $queue): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $authority->isAdministrator($actor), 403);

        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'resolution' => ['required', 'string', 'in:acknowledged,dismissed'],
            'reason' => ['required', 'string', 'max:40'],
        ]);

        if (! $queue->reviewAuthenticated($data['id'], $actor, $data['resolution'], $data['reason'])) {
            throw ValidationException::withMessages([
                'decision' => 'Não foi possível registar a triagem. Confirme o motivo e atualize a lista de pendentes.',
            ]);
        }

        return redirect()->route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']);
    }
}
