<?php

declare(strict_types=1);

namespace App\Console\Commands\DigitalOffice;

use App\Services\DigitalOffice\DecisionQueue;
use Illuminate\Console\Command;
use Throwable;

final class DecisionSyncCommand extends Command
{
    protected $signature = 'agents:decisions-sync {--limit=100 : Máximo de execuções elegíveis ainda sem tarefa}';

    protected $description = 'Cria tarefas de triagem a partir do histórico sem alterar dados financeiros';

    public function handle(DecisionQueue $queue): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            return self::INVALID;
        }

        try {
            $this->line((string) $queue->syncRecent($limit));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Sincronização não concluída.');

            return self::FAILURE;
        }
    }
}
