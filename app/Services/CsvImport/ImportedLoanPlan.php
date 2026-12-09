<?php

namespace App\Services\CsvImport;

use App\Models\LoanProduct;

/**
 * An existing loan, ready to write: its figures, its product and the schedule
 * LoanScheduleReconstructor rebuilt from them (ImportedLoanWriter::plan()).
 * Holds no state of its own; nothing is written until ImportedLoanWriter::write().
 */
final class ImportedLoanPlan
{
    public function __construct(
        public readonly ImportedLoanFigures $figures,
        public readonly LoanProduct $product,
        public readonly ReconstructedSchedule $schedule,
    ) {}

    /** The fees withheld at release, in whole centavos. */
    public function totalDeductions(): int
    {
        return $this->figures->totalDeductions();
    }

    /**
     * Whether the fees add up to more than the principal, which would make the
     * net proceeds negative. Such a loan is never written.
     */
    public function deductionsExceedPrincipal(): bool
    {
        return $this->totalDeductions() > $this->figures->input->principalCentavos;
    }

    /** Whether the loan can be written: its schedule was rebuilt and its fees fit. */
    public function isWritable(): bool
    {
        return $this->schedule->isValid() && ! $this->deductionsExceedPrincipal();
    }

    /**
     * Which of the product's bounds the loan breaks, if any, by
     * ProductMappingResolver::boundsBreaches(), the mapping screen's own
     * forecast. The term compared is the stated term in months, never the
     * rebuilt period count, and the rate is compared in the period the
     * payment frequency stores it in.
     *
     * @return list<string>
     */
    public function breaches(): array
    {
        $input = $this->figures->input;

        return ProductMappingResolver::boundsBreaches(
            $this->product,
            $input->principalCentavos,
            $input->termInMonths,
            $input->interestRate,
            $input->frequency,
        );
    }
}
