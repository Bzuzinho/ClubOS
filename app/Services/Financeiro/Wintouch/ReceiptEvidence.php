<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class ReceiptEvidence
{
    /** Enrich only the connected company's published index. Never write to the provider. */
    public function refresh(string $id, string $run): array
    {
        $config = WintouchSettings::configuration();
        $scope = ['enterprise_id' => $config['enterprise'] ?? null, 'resource' => 'product_documents', 'id' => $run];
        abort_unless($scope['enterprise_id'] && $config['enabled'] && DB::table('wintouch_sync_runs')
            ->where($scope)->whereNotNull('completed_at')->exists(), 409);
        $query = DB::table('wintouch_sync_rows')->where('run_id', $run)->where('remote_id', $id);
        $cipher = $query->value('encrypted_data');
        abort_unless($cipher, 409);
        $row = json_decode(Crypt::decryptString($cipher), true, flags: JSON_THROW_ON_ERROR);
        try {
            $remote = (new WintouchReadClient($config))->document($id);
        } catch (\RuntimeException $error) {
            abort(502, $error->getMessage());
        }
        foreach (['EntityID', 'DocumentTypeID', 'DocumentSerieID', 'DocumentNumber', 'Date'] as $field) {
            abort_unless(filled($row[$field] ?? null) && strtolower((string) $row[$field]) === strtolower((string) ($remote[$field] ?? '')), 409);
        }
        $items = collect($remote['ProductDocumentDetails'] ?? []);
        $row['lines'] = $items->map(function ($item) {
            $name = trim((string) ($item['Name'] ?? ''));
            $product = trim((string) ($item['Product']['Name'] ?? ''));
            $notes = trim((string) ($item['Notes'] ?? ''));
            // Keep a period written in the line notes, without importing unrelated notes.
            $label = $name ?: $product;
            if ($product && !DocumentObservation::months($label) && DocumentObservation::months($product.' '.$label)) {
                $label = $product.' '.$label;
            }
            if ($notes && !DocumentObservation::months($label) && DocumentObservation::months($label.' '.$notes)) {
                $label .= ' '.$notes;
            }

            return trim($label);
        })->filter()->values()->all();
        $payments = collect($remote['Payments'] ?? []);
        $row['payment_cents'] = $payments->isNotEmpty() && $payments->every(fn ($p) => is_numeric($p['Amount'] ?? null) && $p['Amount'] > 0)
            ? $payments->sum(fn ($p) => (int) round($p['Amount'] * 100)) : null;
        $row['detail_blocked'] = $items->isEmpty() || count($row['lines']) !== $items->count();
        $row['cancelled'] = false;
        foreach (['IsCancelled', 'IsCanceled', 'Cancelled', 'Canceled', 'IsDeleted', 'IsVoided', 'CancellationDate', 'DeletedDate'] as $flag) {
            $row['cancelled'] = $row['cancelled'] || !empty($remote[$flag]);
        }
        $row['embedded'] = 2;
        $row['detail_at'] = now()->timestamp;
        DB::transaction(function () use ($scope, $query, $cipher, $row) {
            $current = DB::table('wintouch_settings')->lockForUpdate()->find(1);
            abort_unless($current?->encrypted_key && $current->enterprise_id === $scope['enterprise_id'], 409);
            abort_unless($query->where('encrypted_data', $cipher)->update([
                'encrypted_data' => Crypt::encryptString(json_encode($row, JSON_THROW_ON_ERROR)),
            ]) === 1, 409);
        });

        return ['done' => true];
    }
}
