<?php

declare(strict_types=1);

namespace App\Http\Controllers\DigitalOffice;

use App\Models\User;
use App\Services\AccessControl\AdministratorAuthority;
use App\Services\DigitalOffice\FinanceObservationAgent;
use App\Services\DigitalOffice\ObservationCatalogue;
use App\Services\DigitalOffice\ObservationRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ObservationController
{
    public function __invoke(Request $request, AdministratorAuthority $authority, ObservationRunner $runner): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $authority->isAdministrator($actor), 403);

        // Only a registered observation can be selected; capability, actor and limit remain server-owned.
        $data = $request->validate(['selected_agent' => ['sometimes', 'required', 'string', Rule::in(ObservationCatalogue::keys())]]);
        $key = $data['selected_agent'] ?? FinanceObservationAgent::KEY;
        try {
            $runner->runAuthenticated($actor, $key, ObservationCatalogue::definition($key)['web_limit']);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'observation' => 'Observação não iniciada ou não concluída. Consulte o histórico antes de repetir.',
            ]);
        }

        return redirect()->route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']);
    }
}
