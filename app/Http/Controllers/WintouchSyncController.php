<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccessControl\AdministratorAuthority;
use App\Services\Financeiro\Wintouch\WintouchReadClient;
use App\Services\Financeiro\Wintouch\WintouchSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class WintouchSyncController extends Controller
{
    public function __invoke(Request $request, AdministratorAuthority $authority, WintouchSync $sync): JsonResponse
    {
        abort_unless($authority->isAdministrator($request->user()), 403);
        abort_unless($request->isJson() && $request->expectsJson(), 415);
        if ($request->has('detail')) {
            $data = $request->validate(['detail' => 'required|uuid', 'run' => 'required|uuid']);

            return response()->json(app(\App\Services\Financeiro\Wintouch\ReceiptEvidence::class)
                ->refresh($data['detail'], $data['run']));
        }
        $data = $request->validate([
            'resource' => ['required', 'string', Rule::in(WintouchReadClient::RESOURCES)],
            'run' => 'nullable|uuid',
            'offset' => 'required|integer|min:0|max:1000000',
        ]);

        return response()->json($sync->step($data['resource'], (string) $request->user()->getKey(), $data['run'] ?? null, (int) $data['offset']));
    }
}
