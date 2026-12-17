<?php

declare(strict_types=1);

namespace App\Console\Commands\DigitalOffice;

use App\Services\DigitalOffice\FinanceObservationAgent;
use App\Services\DigitalOffice\ObservationCatalogue;
use App\Services\DigitalOffice\ObservationRunner;
use Illuminate\Console\Command;
use Throwable;

final class ObserveAgentCommand extends Command
{
    protected $signature = 'agents:observe {agent : Identificador do agente} {--limit= : Limite da amostra}';

    protected $description = 'Executa um agente local de observação sem alterações de negócio nem chamadas externas';

    public function handle(ObservationRunner $runner): int
    {
        $key = (string) $this->argument('agent');
        try {
            $definition = ObservationCatalogue::definition($key);
            $requested = $this->option('limit');
            $limit = $requested === null ? ($key === FinanceObservationAgent::KEY ? 250 : $definition['web_limit'])
                : filter_var($requested, FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 1 || $limit > $definition['console_limit']) {
                $this->error('Amostra fora do limite do agente.');

                return self::INVALID;
            }
            $result = $runner->run($key, $limit);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return $result['decision'] === 'failed' ? self::FAILURE : self::SUCCESS;
        } catch (Throwable) {
            $this->error('Observação não concluída. Verifique o agente, o schema e a existência de outra execução.');

            return self::FAILURE;
        }
    }
}
