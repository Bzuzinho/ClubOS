<?php

declare(strict_types=1);

namespace App\Console\Commands\Financeiro;

use App\Services\Financeiro\Gmail\GmailPaymentEvidenceReader;
use App\Services\Financeiro\Gmail\ExactPaymentEvidenceSettlement;
use App\Services\Financeiro\Gmail\PaymentEvidenceBankMatcher;
use App\Services\Financeiro\Gmail\PaymentEvidenceSuggestionBridge;
use App\Services\Financeiro\Gmail\KnownPayerPaymentEvidenceSettlement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class PaymentEmailEvidenceCommand extends Command
{
    protected $signature = 'finance:receive-payment-evidence {--retry-unparsed : Retry five previously unparsed records without autonomous settlement}';

    protected $description = 'Recebe comprovativos Gmail e verifica candidatos bancários e liquida referências exatas se autorizado';

    public function handle(GmailPaymentEvidenceReader $reader, PaymentEvidenceBankMatcher $matcher, ExactPaymentEvidenceSettlement $settlement, PaymentEvidenceSuggestionBridge $bridge, KnownPayerPaymentEvidenceSettlement $knownPayer): int
    {
        if (! config('payment_evidence.gmail_enabled')) {
            $this->info('Receção Gmail desativada.');

            return self::SUCCESS;
        }
        $lock = Cache::lock('finance:receive-payment-evidence', 1800);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        $failed = false;
        try {
            try {
                $result = $reader->sync((bool) $this->option('retry-unparsed'));
                $this->info('Novas mensagens: '.$result['received']);
                if ($this->option('retry-unparsed')) {
                    $this->info('Evidências reprocessadas: '.($result['retried'] ?? 0));
                }
            } catch (Throwable) {
                $this->error('Receção Gmail não concluída. Verificar configuração e ligação sem expor credenciais.');
                $failed = true;
            }
            // An outage in Gmail must not prevent rechecking previously received claims.
            try {
                $this->info('Evidências reavaliadas: '.$matcher->recheck());
                $this->info('Pagamentos conciliados: '.($this->option('retry-unparsed') ? 0 : $settlement->reconcile()));
            } catch (Throwable) {
                $this->error('Verificação bancária não concluída.');
                $failed = true;
            }

            try {
                $this->info('Movimentos enviados para análise canónica: '.$bridge->prepare());
                $this->info('Pagamentos conciliados por ordenante conhecido: '.($this->option('retry-unparsed') ? 0 : $knownPayer->reconcile()));
            } catch (Throwable) {
                $this->error('Preparação de sugestões bancárias não concluída.');
                $failed = true;
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
