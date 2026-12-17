<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OfficeOverview
{
    public const HISTORY_LIMIT = 20;

    private const METRICS = [
        'sample', 'unsupported', 'no_prediction', 'ambiguous', 'exact',
        'wrong_amount', 'wrong_target', 'ranked', 'exact_pct', 'target_pct',
    ];

    public function read(): array
    {
        $agent = [
            'key' => FinanceObservationAgent::KEY,
            'label' => 'Observação da conciliação bancária',
            'mode' => 'observation',
            'execution' => app(AgentExecutionPolicy::class)->summary(),
        ];

        $budget = app(AiBudgetLedger::class)->summary();
        $simulation = app(AiSimulationRunner::class)->read();
        $schedule = app(ObservationSchedule::class)->state();

        if (! Schema::hasTable('digital_office_runs')) {
            return ['available' => false, 'budget' => $budget, 'simulation' => $simulation, 'schedule' => $schedule, 'agent' => $agent, 'history_limit' => self::HISTORY_LIMIT, 'runs' => [], 'decision_queue' => ['available' => false, 'pending_count' => null, 'items' => []]];
        }

        // Read projection only, never dispatch an observation on a GET or prefetch.
        $runs = DB::table('digital_office_runs')
            ->where('agent_key', FinanceObservationAgent::KEY)
            ->where('mode', 'observation')
            ->orderByDesc('finished_at')->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get(['id', 'decision', 'finished_at', 'sample_limit', 'external_calls', 'metrics', 'trigger_channel'])
            ->map(static function (object $row): array {
                $decoded = json_decode((string) $row->metrics, true);
                $metrics = [];
                if (is_array($decoded)) {
                    foreach (self::METRICS as $key) {
                        $number = $decoded[$key] ?? null;
                        if (is_int($number) || (is_float($number) && is_finite($number))) {
                            $metrics[$key] = $number;
                        }
                    }
                }

                return [
                    'id' => (string) $row->id,
                    'decision' => in_array($row->decision, [
                        'review_required', 'insufficient_evidence', 'observed_without_disagreement', 'failed',
                    ], true) ? $row->decision : 'unknown',
                    'finished_at' => Carbon::parse($row->finished_at)->toIso8601String(),
                    'sample_limit' => (int) $row->sample_limit,
                    'external_calls' => (int) $row->external_calls,
                    'trigger_channel' => in_array($row->trigger_channel, ['console', 'web_authenticated', 'scheduled'], true) ? $row->trigger_channel : null,
                    'metrics' => (object) $metrics,
                ];
            })->all();

        return ['available' => true, 'budget' => $budget, 'simulation' => $simulation, 'schedule' => $schedule, 'agent' => $agent, 'history_limit' => self::HISTORY_LIMIT, 'runs' => $runs, 'decision_queue' => app(DecisionQueue::class)->read()];
    }
}
