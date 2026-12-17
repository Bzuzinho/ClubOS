<?php

declare(strict_types=1);

namespace App\Http\Controllers\DigitalOffice;

use App\Models\User;
use App\Services\AccessControl\AdministratorAuthority;
use App\Services\DigitalOffice\Ai\AiAssessmentRequest;
use App\Services\DigitalOffice\AiSimulationRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AiSimulationController
{
    public function __invoke(Request $request, AdministratorAuthority $authority, AiSimulationRunner $runner): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $authority->isAdministrator($actor), 403);
        $data = $request->validate([
            'scenario' => ['required', 'string', Rule::in(array_keys(AiAssessmentRequest::SCENARIOS))],
        ]);

        try {
            $runner->runAuthenticated($actor, $data['scenario']);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'simulation' => 'Simulação não concluída. Consulte o histórico antes de repetir.',
            ]);
        }

        return redirect()->route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']);
    }
}
