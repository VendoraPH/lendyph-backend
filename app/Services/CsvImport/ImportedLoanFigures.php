<?php

namespace App\Services\CsvImport;

/**
 * One existing loan as it is carried into Lendy: the figures its schedule is
 * rebuilt from, its own Loan No. (optional on the quick entry), its purpose and
 * the fees withheld at release.
 *
 * Both ways an existing loan arrives build one: a Data Import loans row
 * (CsvImportProcessor) and the Add Existing Loan form (ExistingLoanEntry).
 * ImportedLoanWriter turns it into the same loan either way.
 */
final class ImportedLoanFigures
{
    /**
     * @param  list<array{name: string, amount: string, centavos: int}>  $deductions  ImportedLoanWriter::deductions()
     */
    public function __construct(
        public readonly ?string $loanNo,
        public readonly LoanReconstructionInput $input,
        public readonly ?string $purpose,
        public readonly array $deductions,
    ) {}

    /** The fees withheld at release, in whole centavos. */
    public function totalDeductions(): int
    {
        return array_sum(array_map(static fn (array $item): int => $item['centavos'], $this->deductions));
    }
}
