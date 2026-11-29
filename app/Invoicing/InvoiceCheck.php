<?php

namespace App\Invoicing;

use App\Models\Invoice;
use B4x\Ksef\Exception\ValidationException;
use B4x\Ksef\Invoice\InvoiceValidator;
use B4x\Ksef\Support\Decimal;

/** What stands in the way of issuing a draft, in words, from the SDK's own rules. */
final class InvoiceCheck
{
    public function __construct(private readonly SdkInvoiceFactory $factory) {}

    /**
     * @return list<string>
     */
    public function problems(Invoice $invoice): array
    {
        $problems = [];
        $company = $invoice->company;

        if ($company->address_line1 === null || $company->address_line1 === '') {
            $problems[] = __('Fill in the company address first.');
        }
        if ($invoice->lines->isEmpty()) {
            $problems[] = __('Add at least one line.');
        }
        if ($invoice->isAdvance()) {
            if ($invoice->advance_amount === null || ! Decimal::of($invoice->advance_amount)->isPositive()) {
                $problems[] = __('Enter the advance amount received.');
            }
            if ($invoice->advance_rate === null || $invoice->advance_rate === '') {
                $problems[] = __('Choose the VAT rate of the advance.');
            }
            if ($invoice->advance_paid_on === null) {
                $problems[] = __('Enter the day the advance was received.');
            }
        }
        if ($invoice->isSettlement()) {
            if ($invoice->advances->isEmpty()) {
                $problems[] = __('Choose the advance invoices this one settles.');
            }
            foreach ($invoice->advances as $advance) {
                if (! $advance->canBeSettled() || $advance->contractor_id !== $invoice->contractor_id || $advance->currency !== $invoice->currency) {
                    $problems[] = __('Advance invoice :number cannot be settled here (it must be accepted by KSeF, for the same buyer and currency).', ['number' => (string) $advance->number]);
                }
            }
        }
        if ($invoice->isCorrection()) {
            if (trim((string) $invoice->correction_reason) === '') {
                $problems[] = __('Give the reason for the correction.');
            }
            if (! $invoice->corrected?->canBeCorrected()) {
                $problems[] = __('The corrected invoice must be accepted by KSeF first.');
            }
        }
        if ($problems !== [] || $invoice->isProforma()) {
            return $problems; // a proforma is not an FA(3) document: nothing more to check
        }

        try {
            // The real number is taken from the series only when the invoice is issued; the check uses the next one.
            $sdk = $this->factory->make($invoice, $invoice->number ?? $invoice->series->preview($invoice->issue_date));
        } catch (ValidationException $e) {
            return $e->violations;
        }

        return InvoiceValidator::violations($sdk);
    }
}
