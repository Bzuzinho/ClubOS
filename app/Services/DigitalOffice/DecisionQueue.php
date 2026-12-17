<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use App\Models\User;
use App\Services\AccessControl\AdministratorAuthority;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class DecisionQueue
{
    private const KINDS = ['review_required', 'insufficient_evidence', 'failed'];

    private const RESOLUTIONS = [
        'acknowledged' => ['investigation_required', 'evidence_requested', 'technical_followup'],
        'dismissed' => ['duplicate_observation', 'outdated_observation'],
    ];

    public function recordForRun(string $runId): int
    {
        $run = DB::table('digital_office_runs')
            ->where('id', $runId)->whereIn('agent_key', ObservationCatalogue::keys())
            ->where('mode', 'observation')->whereIn('decision', self::KINDS)->first();

        if ($run === null) {
            return 0;
        }

        return DB::table('digital_office_decisions')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'run_id' => $run->id,
            'kind' => $run->decision,
            'status' => 'pending',
            'created_at' => $run->finished_at,
        ]);
    }

    public function syncRecent(int $limit): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Limite entre 1 e 1000.');
        }

        $ids = DB::table('digital_office_runs as runs')
            ->whereIn('runs.agent_key', ObservationCatalogue::keys())
            ->where('runs.mode', 'observation')->whereIn('runs.decision', self::KINDS)
            ->whereNotExists(static function ($query): void {
                $query->selectRaw('1')->from('digital_office_decisions as decisions')
                    ->whereColumn('decisions.run_id', 'runs.id');
            })
            ->orderByDesc('runs.finished_at')->orderByDesc('runs.id')->limit($limit)->pluck('runs.id');

        $created = 0;
        foreach ($ids as $id) {
            $created += $this->recordForRun((string) $id);
        }

        return $created;
    }

    // Trusted server-console operator declares the reviewer; no session authentication here.
    // These statuses close only the observation triage, never a financial discrepancy.
    public function review(string $id, string $reviewerId, string $resolution, string $reason): bool
    {
        return $this->persistReview($id, $reviewerId, $resolution, $reason, 'console_declared');
    }

    // The controller supplies the authenticated session user, never a request-supplied identity.
    public function reviewAuthenticated(string $id, User $actor, string $resolution, string $reason): bool
    {
        if (! app(AdministratorAuthority::class)->isAdministrator($actor)) {
            return false;
        }

        return $this->persistReview($id, (string) $actor->getKey(), $resolution, $reason, 'web_authenticated');
    }

    private function persistReview(string $id, string $reviewerId, string $resolution, string $reason, string $channel): bool
    {
        if (! Str::isUuid($id) || ! Str::isUuid($reviewerId)
            || ! in_array($reason, self::RESOLUTIONS[$resolution] ?? [], true)) {
            return false;
        }

        if (! app(AdministratorAuthority::class)->isAdministrator(User::query()->find($reviewerId))) {
            return false;
        }

        return DB::table('digital_office_decisions')->where('id', $id)->where('status', 'pending')
            ->update([
                'status' => $resolution,
                'declared_reviewer_id' => $reviewerId,
                'review_reason' => $reason,
                'review_channel' => $channel,
                'reviewed_at' => now(),
            ]) === 1;
    }

    public function read(): array
    {
        if (! Schema::hasTable('digital_office_decisions')) {
            return ['available' => false, 'pending_count' => null, 'items' => []];
        }

        $query = DB::table('digital_office_decisions as decisions')
            ->join('digital_office_runs as runs', 'runs.id', '=', 'decisions.run_id')
            ->whereIn('runs.agent_key', ObservationCatalogue::keys())
            ->where('runs.mode', 'observation');
        $pending = (clone $query)->where('status', 'pending')->count();
        $items = $query->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('decisions.created_at')->orderByDesc('decisions.id')->limit(20)
            ->get(['decisions.id', 'decisions.run_id', 'decisions.kind', 'decisions.status', 'decisions.created_at',
                'decisions.reviewed_at', 'decisions.review_reason', 'decisions.review_channel', 'runs.agent_key'])
            ->map(static fn (object $row): array => [
                'id' => (string) $row->id,
                'run_id' => (string) $row->run_id,
                'agent_key' => (string) $row->agent_key,
                'agent_label' => ObservationCatalogue::definition($row->agent_key)['label'],
                'kind' => in_array($row->kind, self::KINDS, true) ? $row->kind : 'unknown',
                'status' => in_array($row->status, ['pending', 'acknowledged', 'dismissed'], true) ? $row->status : 'unknown',
                'created_at' => Carbon::parse($row->created_at)->toIso8601String(),
                'reviewed_at' => $row->reviewed_at ? Carbon::parse($row->reviewed_at)->toIso8601String() : null,
                'review_reason' => in_array($row->review_reason, array_merge(...array_values(self::RESOLUTIONS)), true) ? $row->review_reason : null,
                'review_channel' => in_array($row->review_channel, ['console_declared', 'web_authenticated'], true) ? $row->review_channel : null,
            ])->all();

        return ['available' => true, 'pending_count' => $pending, 'items' => $items];
    }
}
