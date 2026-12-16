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
            if ($resource === 'product_documents') {
                $documentRun = $run->id;
            }
            $dates[$resource] = $run->completed_at;
            $rows = DB::table('wintouch_sync_rows')->where('run_id', $run->id)->pluck('encrypted_data', 'remote_id');
            abort_unless($rows->count() === (int) $run->stored, 409);
            $index[$resource] = $rows->map(fn ($data) => json_decode(Crypt::decryptString($data), true, flags: JSON_THROW_ON_ERROR));
        }

        $links = DB::table('event_document_links')->where($scope)->get()->keyBy(fn ($link) => $link->resource.$link->remote_id);
        $fees = Invoice::query()->where('tipo', 'mensalidade')->whereNotNull('recibo_emitido_em')
            ->whereNotNull('numero_recibo')->with('user:id,name')->get()
            ->groupBy(fn ($fee) => $fee->recibo_emitido_em->format('Y-m-d').'|'.trim($fee->numero_recibo));
        $resolver = app(\App\Services\Members\MemberFiscalDataResolver::class);
        $identities = \App\Models\User::with('dadosPessoais')->get(['id', 'name'])
            ->map(function ($user) use ($resolver) {
                $fiscal = $resolver->resolve($user);

                return ['user_id' => $user->id, 'name' => $fiscal['nome'], 'key' => self::taxId($fiscal['nif'])];
            })->filter(fn ($person) => $person['key'])->groupBy('key');
        $members = DB::table('familia_user as m')->join('familias as f', 'm.familia_id', '=', 'f.id')
            ->where('f.ativo', true)->get(['m.familia_id', 'm.user_id']);
        $families = $members->groupBy('familia_id');
        $byPerson = $members->groupBy('user_id');
        $knownMonths = Invoice::query()->where('tipo', 'mensalidade')->get(['user_id', 'mes'])
            ->keyBy(fn ($invoice) => $invoice->user_id.'|'.substr((string) $invoice->mes, 0, 7));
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
                if (\Illuminate\Support\Str::isUuid($series)) {
                    $series = null;
                }
                $detailAt = ($row['embedded'] ?? null) === 2 ? ($row['detail_at'] ?? null) : null;
                $cancelled = $row['cancelled'] ?? false;
                $blocked = $row['detail_blocked'] ?? false;
                $lines = $row['lines'] ?? [];
                $paymentCents = $row['payment_cents'] ?? null;
                $taxId = self::taxId($index['entities'][strtolower((string) ($row['EntityID'] ?? ''))]['VATNumber'] ?? null);
                $people = $taxId ? $identities->get($taxId, collect()) : collect();
                $owners = $people->pluck('user_id')->all();
                $relatedIds = $byPerson->only($owners)->flatten(1)->flatMap(fn ($member) =>
                    $families->get($member->familia_id)->pluck('user_id'))->unique()->values()->all();
                $holders = $people->pluck('name')->values()->all();
                $references = [];
                if ($date && ! $category) {
                    $season = (int) substr($date, 0, 4) - (substr($date, 5, 2) < '09' ? 1 : 0);
                    foreach ($lines as $line) {
                        foreach (self::months($line) as $month) {
                            if ($month >= $season.'-09' || substr($month, 5) === '08') {
                                continue;
                            }
                            $references[$month] = 'unresolved';
                            if ($people->count() === 1) {
                                $owner = $people->first()['user_id'];
                                $related = $byPerson->get($owner, collect())->flatMap(fn ($member) =>
                                    $families->get($member->familia_id)->pluck('user_id'));
                                $references[$month] = match (true) {
                                    $knownMonths->has($owner.'|'.$month) => 'existing',
                                    $related->contains(fn ($id) => $knownMonths->has($id.'|'.$month)) => 'family',
                                    default => 'missing',
                                };
                            }
                        }
                    }
                }
                $key = $date.'|'.$number;
                $matches = $date && $number !== '' ? $fees->get($key, collect()) : collect();
                $candidates = $matches->map(fn ($fee) => [
                    'name' => $fee->user?->name, 'month' => $fee->mes,
                ])->values()->all();
                $documents[] = compact('cancelled', 'detailAt', 'blocked', 'owners', 'relatedIds', 'lines', 'paymentCents', 'holders', 'references', 'resource', 'id', 'date', 'number', 'type', 'series', 'client', 'category', 'candidates', 'key');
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

        $enterprise = $setting->enterprise_id;
        $enterpriseCode = $setting->enterprise_code;
        $numberCounts = $index['product_documents']->filter(fn ($row) => in_array(strtoupper((string)
            ($index['document_types'][strtolower((string) ($row['DocumentTypeID'] ?? ''))]['Code'] ?? '')), ['FATREC', 'FR'], true))
            ->countBy(fn ($row) => trim((string) ($row['DocumentNumber'] ?? '')))->all();

        return compact('dates', 'documents', 'documentRun', 'enterprise', 'enterpriseCode', 'numberCounts');
    }

    private static function taxId(?string $value): ?string
    {
        $id = preg_replace('/^PT/i', '', trim((string) $value));

        return preg_match('/^[1-9]\d{8}$/D', $id) && $id !== '999999990' ? $id : null;
    }

    public static function singleMonthlyLine(string $line): bool
    {
        return preg_match('/^mensalidade\s+(?:de\s+)?(?:[a-z]+\s+(?:de\s+)?20\d\d|\d{1,2}[\/-]20\d\d|20\d\d[\/-]\d{2})$/',
                    strtolower(trim(\Illuminate\Support\Str::ascii($line)))) === 1;
    }

    /** Only explicit month/year references on fee lines can indicate an earlier season. */
    public static function months(string $line): array
    {
        $text = strtolower(\Illuminate\Support\Str::ascii($line));
        if (! str_contains($text, 'mensalidade')) {
            return [];
        }
        $names = explode(' ', 'janeiro fevereiro marco abril maio junho julho agosto setembro outubro novembro dezembro');
        $pattern = '~\b('.implode('|', $names).')\s+(?:de\s+)?(20\d\d)\b|(?<![\d/-])(0?[1-9]|1[012])[/-](20\d\d)\b|\b(20\d\d)[/-](0[1-9]|1[012])(?![\d/-])~';
        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $months = [];
        foreach ($matches as $match) {
            $number = $match[1] ? array_search($match[1], $names, true) + 1 : ($match[3] ?? $match[6]);
            $months[] = sprintf('%s-%02d', $match[2] ?? $match[4] ?? $match[5], $number);
        }

        return array_unique($months);
    }
}
