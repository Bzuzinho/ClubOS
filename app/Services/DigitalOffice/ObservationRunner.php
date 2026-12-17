<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use App\Models\User;
use App\Services\AccessControl\AdministratorAuthority;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class ObservationRunner
{
    public function __construct(private readonly FinanceObservationAgent $finance, private readonly FiscalObservationAgent $fiscal, private readonly TreasuryObservationAgent $treasury, private readonly SecretaryObservationAgent $secretary, private readonly CommunicationObservationAgent $communication) {}

    // Trusted CLI entry point. Web callers must use runAuthenticated.
    public function run(string $key, int $limit): array
    {
        return $this->runAllowed($key, $limit, 'console', null);
    }

    public function runAuthenticated(User $actor, string $key, int $limit): array
    {
        if (! app(AdministratorAuthority::class)->isAdministrator($actor)) {
            throw new InvalidArgumentException('Operador sem autorização.');
        }

        return $this->runAllowed($key, $limit, 'web_authenticated', (string) $actor->getKey());
    }

    public function runScheduled(): ?array
    {
        if (! app(ObservationSchedule::class)->isEnabled()) {
            return null;
        }

        return $this->runAllowed(FinanceObservationAgent::KEY, ObservationSchedule::LIMIT, 'scheduled', null);
    }

    private function runAllowed(string $key, int $limit, string $source, ?string $actorId): ?array
    {
        app(AgentExecutionPolicy::class)->assertObservationAllowed($key, $source, $limit);
        // Explicit registry: no arbitrary class, prompt, SQL or tool execution.
        $agent = match ($key) {
            FinanceObservationAgent::KEY => $this->finance,
            FiscalObservationAgent::KEY => $this->fiscal,
            TreasuryObservationAgent::KEY => $this->treasury,
            SecretaryObservationAgent::KEY => $this->secretary,
            CommunicationObservationAgent::KEY => $this->communication,
            default => throw new InvalidArgumentException('Agente desconhecido.'),
        };

        // Reuse the lock of the existing finance observation command.
        $lock = Cache::lock(ObservationCatalogue::definition($key)['lock'], 300);
        if (! $lock->get()) {
            throw new RuntimeException('Observação em curso.');
        }

        try {
            $scheduledFor = null;
            if ($source === 'scheduled') {
                // Check after acquiring the shared finance lock. Opt-out does not cancel a run already started.
                if (! app(ObservationSchedule::class)->isEnabled()) {
                    return null;
                }
                $scheduledFor = now(ObservationSchedule::TIMEZONE)->toDateString();
                if (DB::table('digital_office_runs')->where('agent_key', $agent->key())->where('scheduled_for', $scheduledFor)->exists()) {
                    return null;
                }
            }

            $id = (string) Str::uuid();
            $started = now();
            $decision = 'failed';
            $metrics = [];
            try {
                $report = $agent->observe($limit);
                $candidate = $report['decision'];
                if (! in_array($candidate, ['review_required', 'insufficient_evidence', 'observed_without_disagreement'], true)) {
                    throw new RuntimeException('Classificação inválida.');
                }
                $allowedMetrics = array_keys(ObservationCatalogue::definition($key)['metrics']);
                foreach ($report['metrics'] as $name => $value) {
                    if (! is_string($name) || ! in_array($name, $allowedMetrics, true)
                        || (! is_int($value) && ! is_float($value) && $value !== null)
                        || (is_float($value) && ! is_finite($value))) {
                        throw new RuntimeException('Métrica inválida.');
                    }
                }
                $metrics = $report['metrics'];
                $decision = $candidate;
            } catch (Throwable) {
                // Never persist exception messages, bank descriptions or member identifiers.
                $decision = 'failed';
                $metrics = [];
            }

            $row = [
                'id' => $id,
                'agent_key' => $agent->key(),
                'mode' => 'observation',
                'trigger_channel' => $source,
                'triggered_by' => $actorId,
                'scheduled_for' => $scheduledFor,
                'decision' => $decision,
                'sample_limit' => $limit,
                'external_calls' => 0,
                'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR),
                'started_at' => $started,
                'finished_at' => now(),
            ];
            DB::transaction(static function () use ($row, $id): void {
                DB::table('digital_office_runs')->insert($row);
                app(DecisionQueue::class)->recordForRun($id);
            });

            unset($row['triggered_by']);

            return array_replace($row, ['metrics' => $metrics]);
        } finally {
            $lock->release();
        }
    }

    public function history(int $limit = 20): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('O histórico deve estar entre 1 e 100.');
        }

        return DB::table('digital_office_runs')
            ->orderByDesc('finished_at')->orderByDesc('id')->limit($limit)->get()
            ->map(static function (object $row): array {
                $result = (array) $row;
                unset($result['triggered_by']);
                $result['metrics'] = json_decode($result['metrics'], true, 512, JSON_THROW_ON_ERROR);
                return $result;
            })->all();
    }
}
