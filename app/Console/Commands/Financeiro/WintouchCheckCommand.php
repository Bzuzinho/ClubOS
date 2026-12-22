<?php

declare(strict_types=1);

namespace App\Console\Commands\Financeiro;

use App\Services\Financeiro\Wintouch\GroupedReceiptCatalog;
use App\Services\Financeiro\Wintouch\WintouchReadClient;
use Illuminate\Console\Command;
use RuntimeException;

final class WintouchCheckCommand extends Command
{
    protected $signature = 'finance:wintouch-check {--commercial : Verifica também as seis consultas comerciais}
        {--grouped : Verifica os artigos da fatura-recibo agrupada}
        {--document-code= : Código fiscal FR ou FATREC}
        {--series-code= : Código da série a verificar}';

    protected $description = 'Verifica a leitura Wintouch sem emitir documentos nem mostrar dados pessoais';

    public function handle(WintouchReadClient $client): int
    {
        try {
            $companies = $client->page('enterprises', 100);
            $this->info('Empresas na primeira página: '.count($companies));
            if (! $this->option('commercial') && ! $this->option('grouped')) {
                return self::SUCCESS;
            }

            $id = strtolower((string) $client->enterpriseId());
            if (! in_array($id, array_map('strtolower', array_column($companies, 'ID')), true)) {
                $this->error('Empresa configurada ausente da primeira página. Consultas interrompidas.');

                return self::FAILURE;
            }
            if ($this->option('grouped')) {
                (new GroupedReceiptCatalog($client))->resolve((string) $this->option('document-code'), (string) $this->option('series-code'));
                $this->info('Mensalidade, Inscrição e Donativo: artigos únicos confirmados. Tipo e referência da série encontrados.');
                $this->warn('Não autoriza emissão: fiscalidade, disponibilidade efetiva da série e idempotência remota por confirmar.');
                if (! $this->option('commercial')) {
                    return self::SUCCESS;
                }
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
