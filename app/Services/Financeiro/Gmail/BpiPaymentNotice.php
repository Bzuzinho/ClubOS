<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Gmail;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Narrow format reader. Email text is untrusted; this extracts a claim, not
 * evidence of bank settlement. Unknown or scheduled transactions need review.
 */
final class BpiPaymentNotice
{
    public function extract(string $text, string $expectedIban): ?array
    {
        $text = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $text);
        if (! preg_match('/^\s*\*?Transferência efetuada\*?\s*$/imu', $text)
            || preg_match('/^\s*\*?(?:Transferência agendada|Agendamento|Operação pendente)\b/imu', $text)) {
            return null;
        }
        $date = $this->one('/A seguinte transferência foi efetuada em (\d{2}[-\/]\d{2}[-\/]\d{4})\./iu', $text);
        $iban = $this->one('/^[ \t]*\*?Conta Destino:\*?[ \t]*([A-Z]{2}[0-9 ]{12,34})[ \t]*$/imu', $text);
        $reference = $this->one('/^[ \t]*\*?Descritivo:\*?[ \t]*([^\n*]{3,140})[ \t]*$/imu', $text);
        $amount = $this->one('/^[ \t]*\*?Valor:\*?[ \t]*(?:EUR[ \t]*)?([0-9 .]+,[0-9]{2})(?:[ \t]*€)?[ \t]*$/imu', $text);
        $expectedIban = strtoupper(str_replace(' ', '', $expectedIban));
        if ($date === null || $iban === null || $reference === null || $amount === null
            || ! preg_match('/^PT50\d{21}$/D', $expectedIban)
            || strtoupper(str_replace(' ', '', $iban)) !== $expectedIban) {
            return null;
        }
        $date = str_replace('/', '-', $date);
        try {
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

        return [
            'date' => $day->toDateString(),
            'amount_cents' => (int) $parts[0] * 100 + (int) $parts[1],
            'reference' => trim($reference),
        ];
    }

    private function one(string $pattern, string $text): ?string
    {
        if (preg_match_all($pattern, $text, $matches) !== 1) {
            return null;
        }

        return trim($matches[1][0]);
    }
}
