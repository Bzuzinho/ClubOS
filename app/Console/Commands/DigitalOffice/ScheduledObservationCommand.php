<?php

declare(strict_types=1);

namespace App\Console\Commands\DigitalOffice;

use App\Services\DigitalOffice\ObservationRunner;
use Illuminate\Console\Command;
use Throwable;

final class ScheduledObservationCommand extends Command
{
    protected $signature = 'agents:observe-scheduled';

    protected $description = 'Executa a observação local diária apenas quando autorizada';

    public function handle(ObservationRunner $runner): int
    {
        try {
            $result = $runner->runScheduled();
            if ($result === null) {
                $this->info('Agendamento inativo ou execução do dia já registada.');

                return self::SUCCESS;
            }

            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return $result['decision'] === 'failed' ? self::FAILURE : self::SUCCESS;
        } catch (Throwable) {
            $this->error('Observação agendada não concluída. Consulte o histórico e o estado do agendamento.');

            return self::FAILURE;
        }
    }
}
