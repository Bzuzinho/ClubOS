<?php

namespace App\Console\Commands;

use App\Services\Financeiro\ReconciliationObservation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class ObserveBankReconciliation extends Command
{
    protected $signature = 'financeiro:observar-conciliacao {--limit=250}';

    protected $description = 'Compara sugestões anteriores à primeira alocação com liquidações confirmadas, sem alterar movimentos.';

    public function handle(ReconciliationObservation $observer): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if (!$limit || $limit < 1 || $limit > 1000) {
            $this->error('Indique uma amostra entre 1 e 1000 movimentos.');

            return self::INVALID;
        }

        $lock = Cache::lock('financeiro:observar-conciliacao', 300);
        if (!$lock->get()) {
            $this->error('Observação em curso.');

            return self::FAILURE;
        }
        try {
            $report = $observer->report($limit);
            Log::info('financeiro.observacao.v1', $report);
            $this->line(json_encode($report, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
