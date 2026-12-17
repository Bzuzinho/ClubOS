<?php

declare(strict_types=1);

namespace App\Http\Controllers\DigitalOffice;

use App\Models\User;
use App\Services\AccessControl\AdministratorAuthority;
use App\Services\DigitalOffice\ObservationSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ObservationScheduleController
{
    public function __invoke(Request $request, AdministratorAuthority $authority, ObservationSchedule $schedule): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $authority->isAdministrator($actor), 403);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        if (! $schedule->setEnabled($actor, (bool) $data['enabled'])) {
            throw ValidationException::withMessages([
                'schedule' => 'Não foi possível alterar o agendamento. Consulte as condições no painel.',
            ]);
        }

        return redirect()->route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']);
    }
}
