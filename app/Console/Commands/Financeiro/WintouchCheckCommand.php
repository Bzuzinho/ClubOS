<?php

declare(strict_types=1);

namespace App\Console\Commands\Financeiro;

use App\Services\Financeiro\Wintouch\WintouchReadClient;
use Illuminate\Console\Command;
use RuntimeException;

final class WintouchCheckCommand extends Command
{
    protected $signature = 'finance:wintouch-check {--commercial : Verifica também as seis consultas comerciais}';

    protected $description = 'Verifica a leitura Wintouch sem emitir documentos nem mostrar dados pessoais';

    public function handle(WintouchReadClient $client): int
    {
        try {
            $companies = $client->page('enterprises', 100);
            $this->info('Empresas na primeira página: '.count($companies));
            if (! $this->option('commercial')) {
                return self::SUCCESS;
            }

            $id = strtolower((string) $client->enterpriseId());
            if (! in_array($id, array_map('strtolower', array_column($companies, 'ID')), true)) {
                $this->error('Empresa configurada ausente da primeira página. Consultas interrompidas.');

                return self::FAILURE;
            }
            $failed = false;
            foreach (WintouchReadClient::RESOURCES as $resource) {
                try {
                    $rows = $client->page($resource, 1);
                } catch (RuntimeException) {
                    $this->error($resource.' — indisponível');
                    $failed = true;

                    continue;
                }
                $this->info($resource.' — '.($rows === [] ? 'sem registos' : 'leitura confirmada'));
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
