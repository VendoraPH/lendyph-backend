<?php

namespace App\Services\Accounting;

use App\Services\ExistingLoans\Registration\OpeningPosition;

/**
 * Whether a share capital entry brought in by Data Import posts to the books
 * (LLMP-7): only when it is dated after the finalised opening balances. One
 * dated on or before them is already in them, and until they are finalised
 * they will carry every imported entry.
 *
 * Read once for a chunk or a run: an organisation's opening balances are
 * posted once, so their date never moves.
 */
final readonly class ImportedShareCapitalRule
{
    /** The feature switch it applies under (FeatureSwitches), off by default. */
    public const SWITCH = 'share_capital_import_journals';

    public const NO_BOOKS = 'no_books';

    public const NOT_FINALISED = 'opening_balances_not_finalised';

    public const IN_OPENING_BALANCES = 'in_opening_balances';

    private function __construct(private bool $chartExists, private ?string $openingDate) {}

    public static function read(): self
    {
        return new self(AccountMap::chartExists(), app(OpeningPosition::class)->finalisedAsOf());
    }

    /**
     * Why an entry dated `$date` posts nothing, or null when it posts.
     *
     * @param  string  $date  Y-m-d
     */
    public function skips(string $date): ?string
    {
        return match (true) {
            ! $this->chartExists => self::NO_BOOKS,
            $this->openingDate === null => self::NOT_FINALISED,
            $date <= $this->openingDate => self::IN_OPENING_BALANCES,
            default => null,
        };
    }

    public function posts(string $date): bool
    {
        return $this->skips($date) === null;
    }
}
