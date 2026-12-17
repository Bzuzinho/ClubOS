<?php

declare(strict_types=1);

namespace App\Console\Commands\DigitalOffice;

use App\Services\DigitalOffice\DecisionQueue;
use Illuminate\Console\Command;
use Throwable;

final class DecisionReviewCommand extends Command
{
    protected $signature = 'agents:decision-review {id} {reviewer : UUID do administrador declarado pelo operador} {resolution} {reason}';

    protected $description = 'Regista triagem declarada pelo operador, sem aprovação ou execução financeira';

    public function handle(DecisionQueue $queue): int
    {
        try {
            if ($queue->review(
                (string) $this->argument('id'),
                (string) $this->argument('reviewer'),
                (string) $this->argument('resolution'),
                (string) $this->argument('reason'),
            )) {
                $this->info('Triagem registada. Nenhuma operação financeira foi aprovada.');

                return self::SUCCESS;
            }
        } catch (Throwable) {
            // Do not expose personal data or database details.
        }

        $this->error('Triagem não registada: confirme a tarefa pendente, autoridade e motivo.');

        return self::FAILURE;
    }
}
