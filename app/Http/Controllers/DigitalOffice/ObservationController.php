<?php

declare(strict_types=1);

namespace App\Http\Controllers\DigitalOffice;

use App\Models\User;
use App\Services\AccessControl\AdministratorAuthority;
use App\Services\DigitalOffice\AgentExecutionPolicy;
use App\Services\DigitalOffice\FinanceObservationAgent;
use App\Services\DigitalOffice\ObservationRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ObservationController
{
    public function __invoke(Request $request, AdministratorAuthority $authority, ObservationRunner $runner): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $authority->isAdministrator($actor), 403);

        // This endpoint has no caller-controlled agent, capability, limit or actor.
        try {
            $runner->runAuthenticated($actor, FinanceObservationAgent::KEY, AgentExecutionPolicy::WEB_LIMIT);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'observation' => 'Observação não iniciada ou não concluída. Consulte o histórico antes de repetir.',
            ]);
        }

        return redirect()->route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']);
    }
}
