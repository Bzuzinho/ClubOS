<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class WintouchSync
{
    private const FIELDS = [
        'entities' => ['Code', 'Name', 'VATNumber', 'IsClient'],
        'products' => ['Code', 'Name'],
        'document_types' => ['Code', 'Name', 'SaftClassType', 'IsEnabled'],
        'document_series' => ['DocumentTypeID', 'SerieID', 'SerieType'],
        'product_documents' => ['DocumentTypeID', 'DocumentSerieID', 'DocumentNumber', 'Date', 'EntityID', 'SettlementStatus', 'LastUpdateDate'],
        'settlement_documents' => ['DocumentTypeID', 'DocumentSerieID', 'DocumentNumber', 'Date', 'EntityID', 'Amount', 'LastUpdateDate'],
    ];

    public function step(string $resource, string $actor, ?string $runId, int $offset): array
    {
        $setting = DB::table('wintouch_settings')->find(1);
        abort_unless($setting?->encrypted_key && $setting->enterprise_id, 409);
        $scope = ['enterprise_id' => $setting->enterprise_id, 'resource' => $resource];
        $runs = DB::table('wintouch_sync_runs')->where($scope);
        if ($runId) {
            abort_unless((clone $runs)->whereNull('completed_at')->where('started_by', $actor)
                ->where('offset_rows', $offset)->where('id', $runId)->exists(), 409);
        } else {
            abort_unless($offset === 0, 409);
        }

        $client = new WintouchReadClient([
            'enabled' => true, 'version' => $setting->version, 'enterprise' => $setting->enterprise_id,
            'scheme' => 'ApiKey', 'token' => Crypt::decryptString($setting->encrypted_key),
        ]);
        try {
            $page = $client->page($resource, 50, $offset);
        } catch (RuntimeException $error) {
            abort(502, $error->getMessage());
        }

        $id = $runId ?? (string) Str::uuid();
        $records = [];
        $seen = [];
        foreach ($page as $row) {
            $key = strtolower($row['ID']);
            abort_if(isset($seen[$key]), 502, 'Identificadores repetidos na mesma página.');
            $seen[$key] = true;
            if ($resource === 'entities') {
                abort_unless(in_array($row['IsClient'] ?? null, [true, false, 1, 0], true), 502, 'Tipo de entidade desconhecido.');
                if (! $row['IsClient']) {
                    continue;
                }
            }
            $data = array_intersect_key($row, array_flip(self::FIELDS[$resource]));
            abort_if(! $data || array_filter($data, fn ($v) => is_array($v)), 502, 'Campos inesperados.');
            if ($resource === 'product_documents') {
                // Keep only commercial evidence, never the full customer or payment payload.
                $data['lines'] = collect(is_array($row['ProductDocumentDetails'] ?? null) ? $row['ProductDocumentDetails'] : [])
                    ->pluck('Name')->filter(fn ($name) => is_string($name) && trim($name) !== '')->values()->all();
                $payments = $row['Payments'] ?? null;
                if (is_array($payments) && $payments && collect($payments)->every(fn ($item) => is_numeric($item['Amount'] ?? null))) {
                    $data['payment_cents'] = collect($payments)->sum(fn ($item) => (int) round($item['Amount'] * 100));
                }
            }
            $records[] = ['run_id' => $id, 'remote_id' => $key, 'encrypted_data' => Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR))];
        }

        $pageHash = hash('sha256', implode(',', array_keys($seen)));

        return DB::transaction(function () use ($pageHash, $setting, $scope, $runs, $runId, $id, $actor, $offset, $page, $records) {
            $current = DB::table('wintouch_settings')->lockForUpdate()->find(1);
            abort_unless($current?->encrypted_key === $setting->encrypted_key, 409);
            if (! $runId) {
                (clone $runs)->whereNull('completed_at')->delete();
                DB::table('wintouch_sync_runs')->insert($scope + [
                    'id' => $id, 'started_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $run = (clone $runs)->whereNull('completed_at')->where('offset_rows', $offset)->find($id);
            abort_unless($run, 409);
            abort_if($run->page_hash === $pageHash, 502, 'A Wintouch repetiu a página anterior.');
            if ($records) {
                abort_if(DB::table('wintouch_sync_rows')->where('run_id', $id)
                    ->whereIn('remote_id', array_column($records, 'remote_id'))->exists(), 502, 'A Wintouch repetiu registos entre páginas.');
                DB::table('wintouch_sync_rows')->insert($records);
            }
            $next = $offset + count($page);
            $stored = $run->stored + count($records);
            $done = count($page) < 50;
            if ($done) {
                (clone $runs)->whereNotNull('completed_at')->delete();
            }
            (clone $runs)->where('id', $id)->update([
                'offset_rows' => $next, 'page_hash' => $pageHash, 'stored' => $stored, 'updated_at' => now(), 'completed_at' => $done ? now() : null,
            ]);

            return ['run' => $id, 'offset' => $next, 'stored' => $stored, 'done' => $done, 'completed_at' => $done ? now()->toDateTimeString() : null];
        });
    }
}
