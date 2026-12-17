<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use App\Models\User;
use App\Services\Members\MemberDataReadService;
use App\Services\Members\MemberDocumentDataResolver;
use App\Services\Members\MemberTypeResolver;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Facades\Schema;

final class SecretaryObservationAgent implements ObservationAgent
{
    public const KEY = 'secretary.member-document-observation';

    public function __construct(
        private readonly MemberDataReadService $members,
        private readonly MemberDocumentDataResolver $documents,
        private readonly MemberTypeResolver $types,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function observe(int $limit): array
    {
        foreach (['users', 'user_types', 'user_user_type', 'dados_configuracao', 'athlete_sports_data'] as $table) {
            if (! Schema::hasTable($table)) {
                return ['decision' => 'insufficient_evidence', 'metrics' => []];
            }
        }

        // Bound the candidate set before resolving member roles or document metadata.
        $users = User::query()->where('estado', 'ativo')->orderBy('id')
            ->with(['userTypes', 'dadosConfiguracao', 'athleteSportsData'])
            ->limit($limit + 1)->get();
        $metrics = [
            'sample' => 0,
            'sample_truncated' => (int) ($users->count() > $limit),
            'active_athletes' => 0,
            'registration_file_unrecorded' => 0,
            'rgpd_unvalidated' => 0,
            'federation_unvalidated' => 0,
            'medical_date_unrecorded' => 0,
            'medical_date_past' => 0,
            'medical_date_next_30_days' => 0,
            'review_athletes' => 0,
        ];
        $today = CarbonImmutable::today('Europe/Lisbon');
        $until = $today->addDays(30)->toDateString();
        foreach ($users->take($limit) as $user) {
            $metrics['sample']++;
            if (! $this->types->isAthlete($user) || ! $this->members->sportsPayload($user)['ativo']) {
                continue;
            }

            $metrics['active_athletes']++;
            $configuration = $this->members->configurationPayload($user);
            $documents = $this->documents->profileDocuments($user);
            $registration = ! filled($configuration['ficha_inscricao_ficheiro'] ?? null);
            $rgpd = ! $documents['rgpd']['is_validated'];
            $federation = ! $documents['federacao']['is_validated'];
            // Observe the existing portal's registered valid_until field; do not infer
            // medical fitness, open documents or impose a new expiry policy.
            $date = $this->date($documents['atestado']['valid_until'] ?? null);
            $missing = $date === null;
            $past = ! $missing && $date < $today->toDateString();
            $near = ! $missing && ! $past && $date <= $until;

            $metrics['registration_file_unrecorded'] += (int) $registration;
            $metrics['rgpd_unvalidated'] += (int) $rgpd;
            $metrics['federation_unvalidated'] += (int) $federation;
            $metrics['medical_date_unrecorded'] += (int) $missing;
            $metrics['medical_date_past'] += (int) $past;
            $metrics['medical_date_next_30_days'] += (int) $near;
            $metrics['review_athletes'] += (int) ($registration || $rgpd || $federation || $missing || $past || $near);
        }

        return [
            'decision' => $metrics['review_athletes'] > 0
                ? 'review_required'
                : ($metrics['sample_truncated'] === 1 || $metrics['active_athletes'] === 0
                    ? 'insufficient_evidence' : 'observed_without_disagreement'),
            'metrics' => $metrics,
        ];
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : null;
    }
}
