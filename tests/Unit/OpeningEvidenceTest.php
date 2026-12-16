<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Financeiro\Wintouch\OpeningEvidence;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class OpeningEvidenceTest extends TestCase
{
    public function test_opening_balance_warning_is_scoped_and_read_only(): void
    {
        $row = (object) ['id' => 'opening', 'data_movimento' => Carbon::parse('2026-09-01'),
            'descricao' => 'Lançamento de acerto', 'valor' => '1.00'];
        $original = clone $row;
        self::assertStringContainsString('Saldo inicial divergente', OpeningEvidence::hints([$row], [])['opening'][0]);
        self::assertEquals($original, $row);
        $row->valor = '11603.47';
        self::assertSame([], OpeningEvidence::hints([$row], []));
        $row->valor = '1.00';
        $row->data_movimento = Carbon::parse('2027-09-01');
        self::assertSame([], OpeningEvidence::hints([$row], []));
    }
}
