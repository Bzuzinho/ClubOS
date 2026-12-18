<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Two observed Portuguese bank-document layouts. Unknown layouts, pending
 * operations, ambiguous fields and foreign destination accounts stay in review.
 */
final class CompletedTransferDocument
{
    public function __construct(private readonly BpiPaymentNotice $bpi) {}

    public function extract(string $text, string $expectedIban): ?array
    {
        $text = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $text);
        if (preg_match('/^\h*(?:Situação|Estado)\h*:?\h+(?:Pendente|Agendada|Aceite|Cancelada|Rejeitada|Em processamento)\b/imu', $text)) {
            return null;
        }
        if (! preg_match('/^\h*(?:Situação|Estado)\h*:?\h+(?:Executada|Concluída)\h*$/imu', $text)) {
            return $this->bpi->extract($text, $expectedIban);
        }

        $date = $this->one('/^\h*Data (?:da )?Transferência\h*:?\h+(\d{2}[-\/]\d{2}[-\/]\d{4})(?:\h+\d{2}:\d{2}(?::\d{2})?)?\h*$/imu', $text);
        $iban = $this->one('/^\h*IBAN\h*:?\h+(PT\h*50[\d\h]+)\h*$/imu', $text);
        $reference = $this->one('/^\h*Descrição\h*:?\h+([^\n]{3,140})$/imu', $text);

        if ($date === null && $iban === null && $reference === null
            && preg_match('/^\h*Transferência imediata\h*:?\h+Sim\h*$/imu', $text)) {
            $date = $this->one('/^\h*Data de criação\h*:?\h+(\d{2}[-\/]\d{2}[-\/]\d{4})(?:\h+\d{2}:\d{2}(?::\d{2})?)?\h*$/imu', $text);
            $iban = $this->one('/^\h*IBAN destino\h*:?\h+(PT\h*50[\d\h]+)\h*$/imu', $text);
            $reference = $this->one('/^\h*Descritivo\h*:?\h+([^\n]{3,140})$/imu', $text);
        }
        $amount = $this->one('/^\h*Montante\h*:?\h+([0-9 .]+,[0-9]{2})(?:\h*(?:EUR|€))?\h*$/imu', $text);
        $expected = strtoupper(preg_replace('/\s+/', '', $expectedIban));
        if ($date === null || $iban === null || $reference === null || $amount === null
            || ! preg_match('/^PT50\d{21}$/D', $expected) || strtoupper(preg_replace('/\s+/', '', $iban)) !== $expected) {
            return null;
        }
        try {
            $date = str_replace('/', '-', $date);
            $day = Carbon::createFromFormat('!d-m-Y', $date, 'Europe/Lisbon');
        } catch (Throwable) {
            return null;
        }
        if (! $day || $day->format('d-m-Y') !== $date || $day->isFuture()) {
            return null;
        }
        $parts = explode(',', str_replace([' ', '.'], '', $amount));
        if (strlen($parts[0]) > 7 || (int) $parts[0] * 100 + (int) $parts[1] <= 0) {
            return null;
        }

        return ['date' => $day->toDateString(), 'amount_cents' => (int) $parts[0] * 100 + (int) $parts[1], 'reference' => trim($reference)];
    }

    private function one(string $pattern, string $text): ?string
    {
        return preg_match_all($pattern, $text, $matches) === 1 ? trim($matches[1][0]) : null;
    }
}
