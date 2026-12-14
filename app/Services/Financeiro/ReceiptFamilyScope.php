<?php

declare(strict_types=1);

namespace App\Services\Financeiro;

use App\Models\Familia;
use App\Models\FamiliaUser;
use Illuminate\Validation\ValidationException;

final class ReceiptFamilyScope
{
    /** Invoked inside both review and settlement transactions. */
    public static function owners(string $holder, ?string $familyId): array
    {
        if (!$familyId) {
            return [$holder];
        }

        $family = Familia::query()->whereKey($familyId)->where('ativo', true)->lockForUpdate()->first();
        $members = FamiliaUser::query()->where('familia_id', $familyId)
            ->orderBy('user_id')->lockForUpdate()->get(['user_id'])->pluck('user_id')->all();

        if (!$family || !in_array($holder, $members, true)) {
            throw ValidationException::withMessages(['family_id' => 'O titular não pertence a este agregado ativo.']);
        }

        return $members;
    }
}
