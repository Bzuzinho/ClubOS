<?php

declare(strict_types=1);

namespace App\Console\Commands\Financeiro;

use App\Models\BankStatement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class AssignPrimaryBankAccount extends Command
{
    protected $signature = 'finance:assign-primary-bank-account {--apply : Apply after confirming all statements belong to this account}';

    protected $description = 'Associate legacy bank statements without an account to the configured primary account (dry run by default)';

    public function handle(): int
    {
        $account = config('banking.primary_statement_account');
        if (! is_string($account) || ! preg_match('/^[a-z0-9][a-z0-9._-]{0,62}$/D', $account)) {
            $this->error('Configurar uma referência interna de conta válida e em minúsculas.');

            return self::FAILURE;
        }

        try {
            [$missing, $existing, $changed] = DB::transaction(function () use ($account): array {
                $rows = BankStatement::query()->lockForUpdate()->get(['id', 'conta']);
                $unknown = $rows->filter(fn (BankStatement $row): bool => blank($row->conta));
                if ($rows->contains(fn (BankStatement $row): bool => ! blank($row->conta) && $row->conta !== $account)) {
                    throw new RuntimeException('Existem movimentos com outra conta identificada. Nenhuma alteração efetuada.');
                }

                $changed = 0;
                if ($this->option('apply')) {
                    foreach ($unknown->pluck('id')->chunk(500) as $ids) {
                        // Update only the account; do not touch balances, timestamps, reconciliations or payment allocations.
                        $changed += DB::table('bank_statements')->whereIn('id', $ids->all())
                            ->where(function ($query): void {
                                $query->whereNull('conta')->orWhereRaw("TRIM(conta) = ''");
                            })->update(['conta' => $account]);
                    }
                    if ($changed !== $unknown->count()) {
                        throw new RuntimeException('Os movimentos mudaram durante a operação. Nenhuma alteração efetuada.');
                    }
                }

                return [$unknown->count(), $rows->count() - $unknown->count(), $changed];
            });
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Movimentos sem conta: '.$missing);
        $this->info('Movimentos já associados: '.$existing);
        $this->info('Movimentos atualizados: '.$changed);
        if (! $this->option('apply')) {
            $this->info('Simulação. Nenhum movimento alterado.');
        }

        return self::SUCCESS;
    }
}
