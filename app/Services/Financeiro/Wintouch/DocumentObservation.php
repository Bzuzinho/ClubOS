<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use App\Models\Invoice;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class DocumentObservation
{
    // Only completed, published snapshots of the connected enterprise are eligible.
    public function report(?string $from, ?string $to): array
    {
        $setting = DB::table('wintouch_settings')->find(1);
        abort_unless($setting?->encrypted_key && $setting->enterprise_id, 409);
        $scope = ['enterprise_id' => $setting->enterprise_id];
        $dates = [];
        $index = [];
        foreach (['entities', 'document_types', 'document_series', 'product_documents', 'settlement_documents'] as $resource) {
            $run = DB::table('wintouch_sync_runs')->where($scope)->where('resource', $resource)
                ->whereNotNull('completed_at')->latest('completed_at')->first();
            abort_unless($run, 409);
            $dates[$resource] = $run->completed_at;
            $rows = DB::table('wintouch_sync_rows')->where('run_id', $run->id)->pluck('encrypted_data', 'remote_id');
            abort_unless($rows->count() === (int) $run->stored, 409);
            $index[$resource] = $rows->map(fn ($data) => json_decode(Crypt::decryptString($data), true, flags: JSON_THROW_ON_ERROR));
        }

        $links = DB::table('event_document_links')->where($scope)->get()->keyBy(fn ($link) => $link->resource.$link->remote_id);
        $fees = Invoice::query()->where('tipo', 'mensalidade')->whereNotNull('recibo_emitido_em')
            ->whereNotNull('numero_recibo')->with('user:id,name')->get()
            ->groupBy(fn ($fee) => $fee->recibo_emitido_em->format('Y-m-d').'|'.trim($fee->numero_recibo));
        $documents = [];
        foreach (['product_documents', 'settlement_documents'] as $resource) {
            foreach ($index[$resource] as $id => $row) {
                $date = substr((string) ($row['Date'] ?? ''), 0, 10);
                if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)
                    || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                    $date = null;
                }
                if ($date && $from && ($date < $from || $date > $to)) {
                    continue;
                }
                $number = trim((string) ($row['DocumentNumber'] ?? ''));
                $client = $index['entities'][strtolower((string) ($row['EntityID'] ?? ''))]['Name'] ?? null;
                $type = $index['document_types'][strtolower((string) ($row['DocumentTypeID'] ?? ''))]['Code'] ?? null;
                $series = $index['document_series'][strtolower((string) ($row['DocumentSerieID'] ?? ''))]['SerieID'] ?? null;
                $category = $links[$resource.$id]->category ?? null;
                $key = $date.'|'.$number;
                $matches = $date && $number !== '' ? $fees->get($key, collect()) : collect();
                $candidates = $matches->map(fn ($fee) => [
                    'name' => $fee->user?->name, 'month' => $fee->mes,
                ])->values()->all();
                $documents[] = compact('resource', 'id', 'date', 'number', 'type', 'series', 'client', 'category', 'candidates', 'key');
            }
        }
        // Equal numbers across series or resources are ambiguous, never automatic settlements.
        $counts = array_count_values(array_column($documents, 'key'));
        foreach ($documents as &$doc) {
            $doc['status'] = match (true) {
                ! $doc['date'] => 'undated',
                $doc['category'] && $doc['candidates'] => 'conflict',
                (bool) $doc['category'] => 'event',
                ! $doc['number'] => 'review',
                $counts[$doc['key']] > 1 || count($doc['candidates']) > 1 => 'ambiguous',
                count($doc['candidates']) === 1 => 'candidate',
                default => 'review',
            };
            unset($doc['key']);
        }
        unset($doc);

        return compact('dates', 'documents');
    }
}
