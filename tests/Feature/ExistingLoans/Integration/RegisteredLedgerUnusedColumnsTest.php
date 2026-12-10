<?php

namespace Tests\Feature\ExistingLoans\Integration;

use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;
use Tests\Traits\BuildsRegisteredLoanHistory;

/**
 * A registered loan's history rows send null ("—") on a column they don't
 * use, and a real zero as 0; the running balances and the statement's
 * debit and credit are unchanged.
 */
class RegisteredLedgerUnusedColumnsTest extends TestCase
{
    use BuildsRegisteredLoanHistory;

    private const COLUMNS = ['principal', 'interest', 'penalty', 'insurance', 'scb'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRegistrations();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, float|null>
     */
    private static function columns(array $row): array
    {
        return array_map(static fn (mixed $value): ?float => $value === null ? null : (float) $value, array_intersect_key($row, array_flip(self::COLUMNS)));
    }

    public function test_history_rows_send_null_on_the_columns_they_dont_use(): void
    {
        $loan = $this->registeredWithHistory();

        $rows = $this->getJson("/api/loans/{$loan->id}/ledger")->assertOk()->json('data.rows');
        $byKind = static fn (string $kind): array => array_values(array_filter($rows, static fn (array $row): bool => $row['kind'] === $kind));

        // The past penalty: only its penalty.
        $this->assertSame(
            ['principal' => null, 'interest' => null, 'penalty' => 50.0, 'insurance' => null, 'scb' => null],
            self::columns($byKind('historical_penalty')[0]),
        );

        // Each reconciliation adjustment: only its own component.
        [$penalty, $principal] = $byKind('reconciliation_adjustment');
        $this->assertSame(['principal' => null, 'interest' => null, 'penalty' => 30.0, 'insurance' => null, 'scb' => null], self::columns($penalty));
        $this->assertSame(['principal' => 100.0, 'interest' => null, 'penalty' => null, 'insurance' => null, 'scb' => null], self::columns($principal));

        // A past payment's columns are its parts, a real zero included, as a
        // payment's are; so are every other row's.
        $payment = self::columns($byKind('historical_payment')[0]);
        $this->assertSame([1000.0, 360.0, 0.0, 240.0], [$payment['principal'], $payment['interest'], $payment['penalty'], $payment['insurance']]);
        $this->assertNotContains(null, self::columns($byKind('release')[0]));

        // The running balances still reach the opening position.
        $this->assertSame([9100.0, 3240.0, 30.0], [(float) $principal['balances']['principal'], (float) $principal['balances']['interest'], (float) $principal['balances']['penalty']]);
    }

    public function test_the_matching_statement_lines_use_one_side_only(): void
    {
        $loan = $this->registeredWithHistory();

        $lines = $this->getJson("/api/reports/statement-of-account/{$loan->id}")->assertOk()->json('data.transactions');
        $wizard = array_values(array_filter($lines, static fn (array $line): bool => in_array($line['kind'], ['historical_penalty', 'historical_payment', 'reconciliation_adjustment'], true)));

        $this->assertCount(6, $wizard);

        foreach ($wizard as $line) {
            $this->assertTrue(($line['debit'] === null) !== ($line['credit'] === null), "A {$line['kind']} line uses exactly one side.");
        }

        $penaltyLine = array_values(array_filter($wizard, static fn (array $line): bool => $line['kind'] === 'historical_penalty'))[0];
        $this->assertSame([50.0, null], [(float) $penaltyLine['debit'], $penaltyLine['credit']]);
    }
}
