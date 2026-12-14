<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class WintouchSettings
{
    public static function configuration(): array
    {
        $row = DB::table('wintouch_settings')->find(1);
        if (! $row) {
            return config('services.wintouch');
        }

        return [
            'enabled' => $row->encrypted_key !== null,
            'scheme' => 'ApiKey',
            'token' => $row->encrypted_key === null ? null : Crypt::decryptString($row->encrypted_key),
            'enterprise' => $row->enterprise_id,
            'version' => $row->version,
        ];
    }

    public static function status(): array
    {
        $row = DB::table('wintouch_settings')->find(1);

        return [
            'sync' => $row?->encrypted_key ? DB::table('wintouch_sync_runs')
                ->where('enterprise_id', $row->enterprise_id)->whereNotNull('completed_at')
                ->get(['resource', 'stored', 'completed_at'])->keyBy('resource') : null,
            'active' => $row ? $row->encrypted_key !== null : config('services.wintouch.enabled') === true,
            'code' => $row->enterprise_code ?? '',
            'version' => $row->version ?? config('services.wintouch.version') ?? 'v1',
        ];
    }
}
