<?php

declare(strict_types=1);

namespace App\Console\Commands\Financeiro;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PurgeExpiredRawEmailEvidence extends Command
{
    protected $signature = 'finance:purge-raw-email-evidence {--apply : Remove expired local raw MIME copies}';

    protected $description = 'Dry run or purge expired encrypted raw email copies; preserve evidence and financial records';

    public function handle(): int
    {
        $setting = config('payment_evidence.raw_retention_days');
        if (blank($setting)) {
            $this->info('Retenção automática de cópias MIME não configurada.');

            return self::SUCCESS;
        }
        $days = filter_var($setting, FILTER_VALIDATE_INT, ['options' => ['min_range' => 30, 'max_range' => 365]]);
        if ($days === false) {
            $this->error('Retenção inválida. Indicar entre 30 e 365 dias.');

            return self::FAILURE;
        }
        $cutoff = now()->subDays($days);
        $query = DB::table('payment_email_evidence')->whereNotNull('raw_message')->where('created_at', '<=', $cutoff);
        if (! $this->option('apply')) {
            $this->info('Cópias locais expiradas: '.$query->count());
            $this->info('Simulação. Nenhuma cópia removida.');

            return self::SUCCESS;
        }

        // Do not touch the encrypted proof, hash, status, timestamps, links or Gmail.
        $removed = $query->update(['raw_message' => null]);
        $this->info('Cópias locais removidas: '.$removed);

        return self::SUCCESS;
    }
}
