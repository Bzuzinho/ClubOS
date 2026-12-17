<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use App\Models\PaymentEmailEvidence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class GmailPaymentEvidenceReader
{
    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';
    private const MAX_BYTES = 5_000_000;

    public function __construct(private readonly BpiPaymentNotice $notice) {}

    public function sync(): array
    {
        if (! config('payment_evidence.gmail_enabled')) {
            return ['enabled' => false, 'received' => 0];
        }
        $mailbox = strtolower(trim((string) config('payment_evidence.mailbox')));
        foreach (['client_id', 'client_secret', 'refresh_token', 'mailbox'] as $setting) {
            if (! filled(config("payment_evidence.$setting"))) {
                throw new RuntimeException('Gmail configuration incomplete.');
            }
        }
        $token = Http::asForm()->withoutRedirecting()->timeout(15)->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('payment_evidence.client_id'),
            'client_secret' => config('payment_evidence.client_secret'),
            'refresh_token' => config('payment_evidence.refresh_token'),
            'grant_type' => 'refresh_token',
        ])->throw()->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new RuntimeException('Gmail token unavailable.');
        }
        $api = fn () => Http::acceptJson()->withToken($token)->withoutRedirecting()->timeout(20);
        $profile = $api()->get(self::API.'/profile')->throw()->json('emailAddress');
        if (! is_string($profile) || strtolower($profile) !== $mailbox) {
            throw new RuntimeException('Unexpected Gmail mailbox.');
        }
        $since = Carbon::createFromFormat('!Y-m-d', (string) config('payment_evidence.since'), 'Europe/Lisbon');
        $query = 'after:'.$since->timestamp.' -in:trash -in:spam -in:drafts -in:sent {comprovativo transferência transferencia mensalidade pagamento fatura recibo}';
        $next = null;
        $received = 0;
        for ($page = 0; $page < 20; $page++) {
            $params = ['q' => $query, 'maxResults' => 100];
            if ($next !== null) {
                $params['pageToken'] = $next;
            }
            $result = $api()->get(self::API.'/messages', $params)->throw()->json();
            foreach ($result['messages'] ?? [] as $message) {
                $id = $message['id'] ?? null;
                if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id)) {
                    throw new RuntimeException('Invalid Gmail message ID.');
                }
                if (PaymentEmailEvidence::query()->where('mailbox', $mailbox)->where('provider_id', $id)->exists()) {
                    continue;
                }
                $full = $api()->get(self::API.'/messages/'.$id, ['format' => 'full'])->throw()->json();
                if (($full['id'] ?? null) !== $id || ! isset($full['internalDate']) || ! ctype_digit((string) $full['internalDate'])) {
                    throw new RuntimeException('Incomplete Gmail message.');
                }
                $subject = collect($full['payload']['headers'] ?? [])->first(fn ($h) => strtolower($h['name'] ?? '') === 'subject')['value'] ?? null;
                $values = [
                    'received_at' => Carbon::createFromTimestampMs((int) $full['internalDate'], 'UTC'),
                    'subject' => is_string($subject) ? mb_substr($subject, 0, 500) : null,
                    'status' => 'review_extraction',
                    'reason' => 'unsupported_proof_format',
                ];
                if (! isset($full['sizeEstimate']) || (int) $full['sizeEstimate'] > self::MAX_BYTES) {
                    $values['reason'] = 'attachment_size_limit';
                } else {
                    $raw = $api()->get(self::API.'/messages/'.$id, ['format' => 'raw'])->throw()->json('raw');
                    $decoded = is_string($raw) ? $this->decode($raw) : null;
                    if ($decoded === null || strlen($decoded) > self::MAX_BYTES) {
                        throw new RuntimeException('Raw message unavailable or oversized.');
                    }
                    $values['raw_message'] = $raw;
                    $values['raw_sha256'] = hash('sha256', $decoded);
                    $proof = $this->notice->extract($this->plainText($full['payload'] ?? []), (string) config('payment_evidence.beneficiary_iban'));
                    if ($proof !== null) {
                        $values['proof'] = $proof;
                        $values['proof_fingerprint'] = hash('sha256', json_encode($proof, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                        $values['status'] = 'waiting_statement';
                        $values['reason'] = 'import_statement';
                    }
                }
                $record = PaymentEmailEvidence::query()->firstOrCreate(['mailbox' => $mailbox, 'provider_id' => $id], $values);
                $received += (int) $record->wasRecentlyCreated;
            }
            $next = $result['nextPageToken'] ?? null;
            if ($next === null || $next === '') {
                return ['enabled' => true, 'received' => $received];
            }
        }
        throw new RuntimeException('Gmail scan limit reached; narrow configured start date.');
    }

    private function plainText(array $part): string
    {
        if (($part['mimeType'] ?? null) === 'text/plain' && empty($part['filename'])) {
            return $this->decode((string) ($part['body']['data'] ?? '')) ?? '';
        }

        return implode("\n", array_map(fn (array $child): string => $this->plainText($child), $part['parts'] ?? []));
    }

    private function decode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false || $decoded === '' ? null : $decoded;
    }
}
