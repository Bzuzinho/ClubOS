<?php

declare(strict_types=1);

namespace App\Services\Financeiro\Wintouch;

use App\Models\FiscalDocumentRequest;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ReceiptTrial
{
    public function recipient(?User $athlete): array
    {
        return array_slice($this->recipientDetails($athlete), 0, 2);
    }

    /** Same priority and validation as the manual receipt trial, with the actual contact identity. */
    public function recipientDetails(?User $athlete): array
    {
        if (! $athlete) {
            return ['Sem atleta associado', null, null];
        }
        if ($email = $this->address($athlete)) {
            return ['Atleta', $email, $athlete->id];
        }
        foreach (['Encarregado de educação', 'Responsável pela família'] as $index => $role) {
            $people = $index === 0 ? $athlete->encarregados : $athlete->families->where('ativo', true)->pluck('responsavel');
            $contacts = $people->filter()->sortBy('id')->map(fn ($person) => ['id' => $person->id, 'email' => $this->address($person)])->filter(fn ($row) => $row['email']);
            $emails = $contacts->pluck('email')->unique()->values();
            if ($emails->count() > 1) {
                return ["Vários contactos de $role. Confirmar antes da emissão.", null, null];
            }
            if ($emails->count() === 1) {
                return [$role, $emails->first(), $contacts->firstWhere('email', $emails->first())['id']];
            }
        }

        return ['Sem email válido', null, null];
    }

    /** A multi-member receipt is private to the verified responsible, never an athlete fallback. */
    public function familyResponsibleDetails(?User $responsible): array
    {
        $email = $responsible ? $this->address($responsible) : null;

        return ['Responsável pela família', $email, $email ? $responsible->id : null];
    }

    private function address(User $person): ?string
    {
        foreach ([$person->email_utilizador, $person->email] as $value) {
            $address = strtolower(trim((string) $value));
            if (filter_var($address, FILTER_VALIDATE_EMAIL)
                && ! preg_match('/(?:\.test|\.local|\.invalid|\.localhost|@example\.(com|org|net))$/i', $address)) {
                return $address;
            }
        }

        return null;
    }

    public function run(FiscalDocumentRequest $item, User $operator, bool $send): array
    {
        abort_unless($item->provider === 'wintouch' && in_array($item->document_type, ['receipt', 'invoice_receipt'], true)
            && in_array($item->status, ['pending', 'error_data'], true)
            && ! $item->external_document_number && ! $item->external_document_id
            && $item->paid_at && $item->amount > 0, 409, 'Escolhe um pagamento pendente de recibo.');

        [$role, $recipient] = $this->recipient($item->user);
        $customerCheck = app(ReceiptCustomerCheck::class)->check($item);
        $self = $this->address($operator);
        $pdf = $this->sample((float) $item->amount);
        $connected = false;
        try {
            $connected = (new WintouchReadClient())->page('document_types', 1) !== [];
        } catch (Throwable) {
            // A failed read must never trigger any fiscal write.
        }

        if ($send) {
            abort_unless($self, 422, 'A tua conta não tem email válido.');
            $sent = RateLimiter::attempt('receipt-trial:'.$operator->id, 1, function () use ($self, $pdf) {
                try {
                    return Mail::mailer('smtp')->raw('Teste de entrega do ClubOS. O PDF é uma simulação sem valor fiscal.', function ($message) use ($self, $pdf) {
                        $message->to($self)->subject('[TESTE] ClubOS – recibo simulado')
                            ->attachData($pdf, 'teste-clubos.pdf', ['mime' => 'application/pdf']);
                    }) !== null;
                } catch (Throwable) {
                    throw ValidationException::withMessages(['trial' => 'Falha ao enviar. Verifica a configuração SMTP do ClubOS.']);
                }
            }, 60);
            abort_unless($sent, 429, 'Envio bloqueado. Aguarda um minuto antes de repetir.');
        }

        return ['role' => $role, 'recipient' => $recipient, 'self' => $self,
            'connected' => $connected, 'customer_check' => $customerCheck, 'pdf' => base64_encode($pdf), 'sent' => $send];
    }

    public function sample(float $amount): string
    {
        $total = number_format($amount, 2, ',', ' ');
        $stream = "BT /F1 18 Tf 48 750 Td (CLUBOS - TESTE SEM VALOR FISCAL) Tj 0 -48 Td (Simulacao de recibo: $total EUR) Tj 0 -36 Td /F1 12 Tf (Nenhum documento foi emitido na Wintouch.) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $xref = "xref\n0 6\n0000000000 65535 f \n";
        foreach ($objects as $i => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($i + 1)." 0 obj\n$object\nendobj\n";
        }

        return $pdf.$xref."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
    }
}
