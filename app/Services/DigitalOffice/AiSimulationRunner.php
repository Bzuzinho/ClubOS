<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use App\Models\User;
use App\Services\AccessControl\AdministratorAuthority;
use App\Services\DigitalOffice\Ai\AiAssessmentRequest;
use App\Services\DigitalOffice\Ai\AiAssessmentResponse;
use App\Services\DigitalOffice\Ai\AiCostCalculator;
use App\Services\DigitalOffice\Ai\SimulatedAiProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class AiSimulationRunner
{
    private const TABLE = 'digital_office_ai_simulations';

    // Concrete simulated class on purpose; no dynamic provider resolution or real transport.
    public function __construct(private readonly SimulatedAiProvider $provider, private readonly AiCostCalculator $calculator) {}

    public function runAuthenticated(User $actor, string $scenario): void
    {
        if (! app(AdministratorAuthority::class)->isAdministrator($actor)) {
            throw new InvalidArgumentException('Operador sem autorização.');
        }

        $request = AiAssessmentRequest::synthetic($scenario);
        $maximum = $this->calculator->quote(
            $request->maxInputTokens, $request->maxOutputTokens,
            AiCostCalculator::SYNTHETIC_INPUT_RATE, AiCostCalculator::SYNTHETIC_OUTPUT_RATE,
        );
        $response = $this->provider->assess($request);
        if ($response->inputTokens > $request->maxInputTokens || $response->outputTokens > $request->maxOutputTokens) {
            throw new RuntimeException('Utilização simulada fora do limite.');
        }
        $cost = $this->calculator->quote(
            $response->inputTokens, $response->outputTokens,
            AiCostCalculator::SYNTHETIC_INPUT_RATE, AiCostCalculator::SYNTHETIC_OUTPUT_RATE,
        );

        // Separate audit table only. Never invoke the live budget ledger, observation runner,
        // decision queue, bank services, or an external provider.
        DB::table(self::TABLE)->insert([
            'id' => (string) Str::uuid(),
            'triggered_by' => (string) $actor->getKey(),
            'scenario' => $request->scenario,
            'provider_version' => SimulatedAiProvider::VERSION,
            'tariff_version' => AiCostCalculator::SYNTHETIC_TARIFF,
            'decision' => $response->decision,
            'sample' => $request->sample,
            'comparable' => $request->comparable,
            'disagreements' => $request->disagreements,
            'input_tokens' => $response->inputTokens,
            'output_tokens' => $response->outputTokens,
            'maximum_micros' => $maximum,
            'hypothetical_micros' => $cost,
            'created_at' => now(),
        ]);
    }

    public function read(): array
    {
        $base = [
            'available' => Schema::hasTable(self::TABLE),
            'scenarios' => AiAssessmentRequest::SCENARIOS,
            'provider' => SimulatedAiProvider::VERSION,
            'items' => [],
        ];
        if (! $base['available']) {
            return $base;
        }

        $base['items'] = DB::table(self::TABLE)->orderByDesc('created_at')->orderByDesc('id')->limit(10)
            ->get(['id', 'scenario', 'decision', 'provider_version', 'tariff_version', 'sample', 'comparable', 'disagreements',
                'input_tokens', 'output_tokens', 'maximum_micros', 'hypothetical_micros', 'created_at'])
            ->map(static fn (object $row): array => [
                'id' => (string) $row->id,
                'scenario' => array_key_exists($row->scenario, AiAssessmentRequest::SCENARIOS) ? $row->scenario : 'unknown',
                'decision' => in_array($row->decision, AiAssessmentResponse::DECISIONS, true) ? $row->decision : 'unknown',
                'provider_version' => $row->provider_version === SimulatedAiProvider::VERSION ? $row->provider_version : 'unknown',
                'tariff_version' => $row->tariff_version === AiCostCalculator::SYNTHETIC_TARIFF ? $row->tariff_version : 'unknown',
                'sample' => (int) $row->sample,
                'comparable' => (int) $row->comparable,
                'disagreements' => (int) $row->disagreements,
                'input_tokens' => (int) $row->input_tokens,
                'output_tokens' => (int) $row->output_tokens,
                'maximum_micros' => (int) $row->maximum_micros,
                'hypothetical_micros' => (int) $row->hypothetical_micros,
                'created_at' => Carbon::parse($row->created_at)->toIso8601String(),
            ])->all();

        return $base;
    }
}
