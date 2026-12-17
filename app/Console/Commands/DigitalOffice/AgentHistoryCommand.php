<?php

declare(strict_types=1);

namespace App\Console\Commands\DigitalOffice;

use App\Services\DigitalOffice\ObservationRunner;
use Illuminate\Console\Command;
use Throwable;

final class AgentHistoryCommand extends Command
{
    protected $signature = 'agents:history {--limit=20 : Número máximo de registos}';

    protected $description = 'Consulta o histórico agregado do Gabinete Digital';

    public function handle(ObservationRunner $runner): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 100) {
            $this->error('Indique um limite de 1 a 100.');

            return self::INVALID;
        }

        try {
            $this->line(json_encode($runner->history($limit), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Histórico indisponível. Verifique o schema.');

            return self::FAILURE;
        }
    }
}
