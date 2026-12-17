<?php

declare(strict_types=1);

namespace App\Console\Commands\DigitalOffice;

use App\Services\DigitalOffice\ObservationRunner;
use Illuminate\Console\Command;
use Throwable;

final class ObserveAgentCommand extends Command
{
    protected $signature = 'agents:observe {agent : Identificador do agente} {--limit=250 : Limite da amostra}';

    protected $description = 'Executa um agente local de observação sem alterações de negócio nem chamadas externas';

    public function handle(ObservationRunner $runner): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->error('Indique uma amostra entre 1 e 1000.');

            return self::INVALID;
        }

        try {
            $result = $runner->run((string) $this->argument('agent'), $limit);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return $result['decision'] === 'failed' ? self::FAILURE : self::SUCCESS;
        } catch (Throwable) {
            $this->error('Observação não concluída. Verifique o agente, o schema e a existência de outra execução.');

            return self::FAILURE;
        }
    }
}
