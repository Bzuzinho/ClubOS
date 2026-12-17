<?php

declare(strict_types=1);

namespace App\Services\DigitalOffice;

use App\Models\User;
use App\Services\AccessControl\AdministratorAuthority;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ObservationSchedule
{
    public const TIME = '06:30';
    public const TIMEZONE = 'Europe/Lisbon';
    public const LIMIT = 25;

    private const TABLE = 'digital_office_schedule_settings';

    public function state(): array
    {
        $row = Schema::hasTable(self::TABLE) ? DB::table(self::TABLE)->where('id', 1)->first() : null;
        $block = $row === null ? 'unavailable' : $this->blockReason();
        $enabled = $row !== null && (bool) $row->enabled;

        return [
            'available' => $row !== null,
            'enabled' => $enabled,
            'effective' => $enabled && $block === null,
            'can_enable' => $block === null,
            'block_reason' => $block,
            'time' => self::TIME,
            'timezone' => self::TIMEZONE,
            'limit' => self::LIMIT,
            'updated_at' => $row?->updated_at ? Carbon::parse($row->updated_at)->toIso8601String() : null,
        ];
    }

    public function isEnabled(): bool
    {
        return $this->state()['effective'];
    }

    public function setEnabled(User $actor, bool $enabled): bool
    {
        if (! app(AdministratorAuthority::class)->isAdministrator($actor) || ! Schema::hasTable(self::TABLE)) {
            return false;
        }

        return DB::transaction(function () use ($actor, $enabled): bool {
            $row = DB::table(self::TABLE)->where('id', 1)->lockForUpdate()->first();
            if ($row === null || ($enabled && $this->blockReason() !== null)) {
                return false;
            }
            if ((bool) $row->enabled === $enabled) {
                return true;
            }

            return DB::table(self::TABLE)->where('id', 1)->update([
                'enabled' => $enabled,
                'updated_by' => (string) $actor->getKey(),
                'updated_at' => now(),
            ]) === 1;
        }, 3);
    }

    private function blockReason(): ?string
    {
        if (config('digital_office.schedule_blocked') !== false) {
            return 'emergency_stop';
        }
        // Never run the legacy financial scheduler and the Digital Office scheduler together.
        if (config('clubos.automations.reconciliation_observation', false)) {
            return 'legacy_schedule';
        }
        if (! Schema::hasTable('digital_office_runs') || ! Schema::hasColumn('digital_office_runs', 'scheduled_for')) {
            return 'unavailable';
        }
        // Require a technically completed manual observation before opting into automation.
        $manual = DB::table('digital_office_runs')->where('agent_key', FinanceObservationAgent::KEY)
            ->where('mode', 'observation')->whereIn('trigger_channel', ['console', 'web_authenticated'])
            ->whereIn('decision', ['review_required', 'insufficient_evidence', 'observed_without_disagreement'])
            ->exists();

        return $manual ? null : 'manual_observation_required';
    }
}
