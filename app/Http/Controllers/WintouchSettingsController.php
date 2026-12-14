<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AccessControl\AdministratorAuthority;
use App\Services\Financeiro\Wintouch\WintouchReadClient;
use App\Services\Financeiro\Wintouch\WintouchSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class WintouchSettingsController extends Controller
{
    public function __invoke(Request $request, AdministratorAuthority $authority): JsonResponse
    {
        abort_unless($authority->isAdministrator($request->user()), 403);
        abort_unless($request->isJson() && $request->expectsJson(), 415);
        $data = $request->validate([
            'action' => 'required|in:connect,disconnect',
            'password' => ['required_if:action,connect', 'string', 'max:2048', 'regex:/^[!-~]+$/D'],
            'code' => 'required_if:action,connect|string|max:64',
            'version' => 'required_if:action,connect|string|in:1,v1',
        ]);

        $id = null;
        $encrypted = null;
        if ($data['action'] === 'connect') {
            $client = new WintouchReadClient([
                'enabled' => true, 'version' => $data['version'],
                'token' => $data['password'], 'scheme' => 'ApiKey',
            ]);
            try {
                $companies = $client->page('enterprises', 100);
            } catch (RuntimeException) {
                return response()->json(['message' => 'Não foi possível validar a chave na Wintouch. Verifique a versão e o acesso.'], 422);
            }
            $matches = array_values(array_filter($companies, fn ($row) => ($row['Code'] ?? null) === $data['code']));
            if (count($matches) !== 1) {
                return response()->json(['message' => 'O código da empresa não identifica uma única empresa na primeira página.'], 422);
            }
            $id = $matches[0]['ID'];
            $encrypted = Crypt::encryptString($data['password']);
        }

        DB::table('wintouch_settings')->upsert([[
            'id' => 1,
            'encrypted_key' => $encrypted,
            'enterprise_id' => $id,
            'enterprise_code' => $id ? $data['code'] : null,
            'version' => $data['version'] ?? 'v1',
            'updated_by' => (string) $request->user()->getKey(),
            'updated_at' => now(),
        ]], ['id']);
        Log::info('wintouch.settings', ['actor' => $request->user()->getKey(), 'action' => $data['action']]);

        return response()->json(WintouchSettings::status());
    }
}
