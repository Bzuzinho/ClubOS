<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OfficeOverview
{
    public const HISTORY_LIMIT = 20;

    public function read(int $evidencePage = 1): array
    {
        $agent = $this->agent(FinanceObservationAgent::KEY);
        $budget = app(AiBudgetLedger::class)->summary();
        $simulation = app(AiSimulationRunner::class)->read();
        $schedule = app(ObservationSchedule::class)->state();
        $available = Schema::hasTable('digital_office_runs');

        $additional = [];
        foreach (ObservationCatalogue::keys() as $key) {
            if ($key === FinanceObservationAgent::KEY) {
                continue;
            }
            $additional[] = [
                'agent' => $this->agent($key),
                'runs' => $available ? $this->runs($key) : [],
            ];
        }

        return [
            'available' => $available,
            'payment_evidence' => app(\App\Services\Financeiro\Gmail\PaymentEvidenceOverview::class)->read($evidencePage),
            'budget' => $budget,
            'simulation' => $simulation,
            'schedule' => $schedule,
            'agent' => $agent,
            // Retain original finance projection for existing consumers.
            'runs' => $available ? $this->runs(FinanceObservationAgent::KEY) : [],
            'additional_agents' => $additional,
            'history_limit' => self::HISTORY_LIMIT,
            'decision_queue' => $available ? app(DecisionQueue::class)->read() : ['available' => false, 'pending_count' => null, 'items' => []],
        ];
    }

    private function agent(string $key): array
    {
        $definition = ObservationCatalogue::definition($key);
        return [
            'key' => $key,
            'label' => $definition['label'],
            'mode' => 'observation',
            'execution' => app(AgentExecutionPolicy::class)->summary($key),
            'metric_labels' => $definition['metrics'],
            'description' => $definition['description'] ?? null,
            'sample_label' => $definition['sample_label'] ?? null,
        ];
    }

    private function runs(string $key): array
    {
        $metricKeys = array_keys(ObservationCatalogue::definition($key)['metrics']);
        // Read projection only, never dispatch an observation on a GET or prefetch.
        return DB::table('digital_office_runs')
            ->where('agent_key', $key)->where('mode', 'observation')
            ->orderByDesc('finished_at')->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get(['id', 'decision', 'finished_at', 'sample_limit', 'external_calls', 'metrics', 'trigger_channel'])
            ->map(static function (object $row) use ($metricKeys): array {
                $decoded = json_decode((string) $row->metrics, true);
                $metrics = [];
                if (is_array($decoded)) {
                    foreach ($metricKeys as $metricKey) {
                        $number = $decoded[$metricKey] ?? null;
                        if (is_int($number) || (is_float($number) && is_finite($number))) {
                            $metrics[$metricKey] = $number;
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
    }
}
