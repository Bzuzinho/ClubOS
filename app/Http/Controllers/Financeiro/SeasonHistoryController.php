<?php

declare(strict_types=1);

namespace App\Http\Controllers\Financeiro;

use App\Services\AccessControl\AdministratorAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class SeasonHistoryController
{
    public function apply(Request $request, AdministratorAuthority $authority, \App\Services\Financeiro\Wintouch\SeasonCarry $carry)
    {
        abort_unless($authority->isAdministrator($request->user()), 403);
        abort_unless($request->isJson() && $request->expectsJson(), 415);
        if ($request->input('action') === 'settle-opening-2526') {
            $lines = app(\App\Services\Financeiro\Wintouch\OpeningSettlement::class)->apply($request->user()->getKey());
            foreach (['financeiro:index', 'financeiro:faturas'] as $key) {
                \Illuminate\Support\Facades\Cache::forget($key);
            }

            return response()->json(['lines' => $lines]);
        }
        $data = $request->validate(['run' => 'required|uuid', 'token' => 'required|string|size:64']);
        $count = $carry->apply($data['token'], $data['run'], $request->user()->getKey());
        foreach (['financeiro:index', 'financeiro:faturas'] as $key) {
            \Illuminate\Support\Facades\Cache::forget($key);
        }

        return response()->json(['created' => $count]);
    }

    public function __invoke(Request $request, AdministratorAuthority $authority)
    {
        abort_unless($authority->isAdministrator($request->user()), 403);
        abort_unless($request->isJson() && $request->expectsJson(), 415);
        abort_if(strlen($request->getContent()) > 1500000, 413);
        $data = $request->validate([
            'lines' => 'required|array|list|min:1|max:3000',
            'payments' => 'required|array|list|min:1|max:4000',
            'carry' => 'present|array|list|max:500',
            'run' => 'required|uuid',
        ]);
        $run = $data['run'];
        unset($data['run']);
        $money = 'nullable|integer|between:-100000000,100000000';
        $name = 'required|string|max:180';
        $rules = [
            'lines' => ['name' => $name, 'payer' => 'nullable|string|max:250', 'month' => ['required','regex:/^(inscrição|2025-(09|10|11|12)|2026-0[1-7])$/D'],
                'receipt' => 'nullable|string|regex:/^\d{1,12}$/D', 'due' => $money, 'paid' => $money],
            'payments' => ['date' => 'required|date_format:Y-m-d|before:2026-09-01', 'refs' => 'required|string|max:120', 'amount' => 'required|integer|between:-100000000,100000000'],
            'carry' => ['name' => $name, 'description' => 'nullable|string|max:500', 'amount' => 'required|integer|between:-100000000,100000000'],
        ];
        foreach ($rules as $key => $rule) {
            $fields = ['row' => 'required|integer|min:2|max:100000'] + $rule;
            foreach ($data[$key] as $i => $item) {
                abort_unless(is_array($item) && !array_diff_key($item, $fields) && !array_diff_key($fields, $item)
                    && validator($item, $fields)->passes(), 422, 'Verifique '.$key.' · registo '.($i + 1));
            }
        }
        DB::transaction(function () use ($data, $run, $request) {
            $setting = DB::table('wintouch_settings')->lockForUpdate()->find(1);
            abort_unless($setting?->encrypted_key && DB::table('wintouch_sync_runs')->where('id', $run)
                ->where('enterprise_id', $setting->enterprise_id)->where('resource', 'product_documents')->whereNotNull('completed_at')->exists(), 409);
            $scope = ['enterprise_id' => $setting->enterprise_id];
            $json = json_encode($data, JSON_THROW_ON_ERROR);
            $digest = hash('sha256', $json);
            $existing = DB::table('wintouch_season_history')->where($scope)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->digest, $digest), 409, 'Já existe outro histórico para esta empresa.');
                return;
            }
            DB::table('wintouch_season_history')->insert($scope + [
                'encrypted_data' => Crypt::encryptString($json), 'digest' => $digest,
                'created_by' => $request->user()->getKey(), 'created_at' => now(),
            ]);
        });

        return response()->json(['saved' => true]);
    }
}
