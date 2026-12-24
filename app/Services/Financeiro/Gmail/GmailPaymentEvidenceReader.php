<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use App\Models\PaymentEmailEvidence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class GmailPaymentEvidenceReader
{
    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';
    private const MAX_BYTES = 5_000_000;

    public function __construct(
        private readonly BpiPaymentNotice $notice,
        private readonly CompletedTransferDocument $documents,
        private readonly PaymentDocumentTextExtractor $extractor,
    ) {}

    public function sync(bool $retryUnparsed = false): array
    {
        if (! config('payment_evidence.gmail_enabled')) {
            return ['enabled' => false, 'received' => 0];
        }
        $extractDocuments = (bool) config('payment_evidence.documents_enabled');
        if ($extractDocuments && ! $this->extractor->available()) {
            throw new RuntimeException('Local document sandbox unavailable.');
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
        $iban = strtoupper(preg_replace('/\s+/', '', (string) config('payment_evidence.beneficiary_iban')));
        if (! preg_match('/^PT50\d{21}$/D', $iban)) {
            throw new RuntimeException('Beneficiary IBAN not configured or invalid.');
        }
        if ($retryUnparsed) {
            return $this->retryUnparsed($api, $mailbox, $extractDocuments);
        }
        $since = Carbon::createFromFormat('!Y-m-d', (string) config('payment_evidence.since'), 'Europe/Lisbon');
        $query = 'after:'.$since->timestamp.' -in:trash -in:spam -in:drafts -in:sent {subject:comprovativo subject:transferência subject:transferencia subject:mensalidade subject:pagamento "transferência efetuada" "comprovativo de pagamento" "comprovativo de transferência"}';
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
                $values = $this->messageValues($api, $id, $extractDocuments, true);
                $record = PaymentEmailEvidence::query()->firstOrCreate(['mailbox' => $mailbox, 'provider_id' => $id], $values);
                $received += (int) $record->wasRecentlyCreated;
                if ($extractDocuments && $received >= 5) {
                    return ['enabled' => true, 'received' => $received];
                }
            }
            $next = $result['nextPageToken'] ?? null;
            if ($next === null || $next === '') {
                return ['enabled' => true, 'received' => $received];
            }
        }
        throw new RuntimeException('Gmail scan limit reached; narrow configured start date.');
    }

    private function retryUnparsed(callable $api, string $mailbox, bool $extractDocuments): array
    {
        $items = PaymentEmailEvidence::query()->where('mailbox', $mailbox)
            ->where('status', 'review_extraction')->whereNull('proof_fingerprint')->whereNull('settled_payment_id')
            ->where(fn ($query) => $query->whereNull('reason')->orWhereNotIn('reason', ['scheduled_not_payment', 'attachment_size_limit']))
            ->orderBy('updated_at')->orderBy('id')->limit(5)->get(['id', 'provider_id']);
        $retried = 0;
        foreach ($items as $item) {
            if (! preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $item->provider_id)) {
                continue;
            }
            $values = $this->messageValues($api, $item->provider_id, $extractDocuments, false);
            // Do not renew retention or replace historical copies/identifiers.
            $changes = array_intersect_key($values, array_flip(['status', 'reason', 'proof', 'proof_fingerprint']));
            $changed = DB::transaction(function () use ($item, $changes): bool {
                $current = PaymentEmailEvidence::query()->lockForUpdate()->find($item->id);
                if (! $current || $current->status !== 'review_extraction' || $current->proof_fingerprint || $current->settled_payment_id) {
                    return false;
                }
                $current->fill($changes);
                $current->updated_at = now();
                $current->save();

                return true;
            });
            $retried += (int) $changed;
        }

        return ['enabled' => true, 'received' => 0, 'retried' => $retried];
    }

    private function messageValues(callable $api, string $id, bool $extractDocuments, bool $captureRaw): array
    {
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

            return $values;
        }
        if ($captureRaw) {
            $raw = $api()->get(self::API.'/messages/'.$id, ['format' => 'raw'])->throw()->json('raw');
            $decoded = is_string($raw) ? $this->decode($raw) : null;
            if ($decoded === null || strlen($decoded) > self::MAX_BYTES) {
                throw new RuntimeException('Raw message unavailable or oversized.');
            }
            $values['raw_message'] = $raw;
            $values['raw_sha256'] = hash('sha256', $decoded);
        }
        $iban = (string) config('payment_evidence.beneficiary_iban');
        $bodyText = $this->plainText($full['payload'] ?? []);
        $proof = $this->notice->extract($bodyText, $iban);
        if (preg_match('/\b(?:agendamento|transferência agendada)\b/iu', (string) $subject)) {
            $values['reason'] = 'scheduled_not_payment';

            return $values;
        }
        $attachments = $this->attachments($full['payload'] ?? []);
        $documentProof = false;
        if ($attachments !== []) {
            // One record per message: multiple documents or unknown formats require review.
            if ($extractDocuments && count($attachments) === 1) {
                $document = $this->documentProof($attachments[0], $api, $id, $iban);
                if ($document !== null && ($proof === null || $proof === $document)) {
                    $proof = $document;
                    $documentProof = true;
                } else {
                    $proof = null;
                    $values['reason'] = 'document_unrecognized_or_conflicting';
                }
            } else {
                $proof = null;
                $values['reason'] = count($attachments) > 1 ? 'multiple_attachments' : 'document_extraction_disabled';
            }
        }
        if ($proof !== null) {
            $values['proof_fingerprint'] = hash('sha256', json_encode($proof, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $values['proof'] = $documentProof ? array_merge($proof, [
                'source' => 'attachment',
                // Encrypted evidence records the destination validated by the parser.
                // Keep the duplicate fingerprint above independent of extraction source.
                'document_beneficiary_sha256' => hash('sha256', strtoupper(preg_replace('/\s+/', '', $iban))),
            ]) : $proof;
            $values['status'] = 'waiting_statement';
            $values['reason'] = 'import_statement';
        } elseif ($attachments === []) {
            $values['reason'] = 'text_format_or_beneficiary_mismatch';
        }

        return $values;
    }

    /** Named non-inline files; a PDF may be marked inline by the mail client. */
    private function attachments(array $part): array
    {
        $mime = $part['mimeType'] ?? '';
        $disposition = collect($part['headers'] ?? [])->first(fn ($h) => strtolower($h['name'] ?? '') === 'content-disposition')['value'] ?? '';
        $files = ! empty($part['filename']) && ! (str_starts_with($mime, 'image/') && str_starts_with(strtolower($disposition), 'inline'))
            ? [$part] : [];
        foreach ($part['parts'] ?? [] as $child) {
            $files = array_merge($files, $this->attachments($child));
        }

        return $files;
    }

    private function documentProof(array $part, callable $api, string $messageId, string $iban): ?array
    {
        $mime = $part['mimeType'] ?? '';
        if (! in_array($mime, ['application/pdf', 'image/png', 'image/jpeg'], true)
            || (int) ($part['body']['size'] ?? 0) > self::MAX_BYTES) {
            return null;
        }
        $data = $part['body']['data'] ?? null;
        $attachmentId = $part['body']['attachmentId'] ?? null;
        if ($data === null && is_string($attachmentId) && preg_match('/^[A-Za-z0-9_-]{1,2048}$/D', $attachmentId)) {
            $data = $api()->get(self::API.'/messages/'.$messageId.'/attachments/'.$attachmentId)->throw()->json('data');
        }
        $bytes = is_string($data) && strlen($data) <= 7_000_000 ? $this->decode($data) : null;
        if ($bytes === null || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $text = $this->extractor->extract($mime, $bytes);

        return $text === null ? null : $this->documents->extract($text, $iban);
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
