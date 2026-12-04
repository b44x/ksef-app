<?php

namespace App\Invoicing;

use App\Models\Invoice;

/** The words of a payment reminder: what is owed, since when, and where to pay. One place, for the button and for the schedule. */
final class ReminderText
{
    /**
     * @return array{subject: string, message: string}
     */
    public static function for(Invoice $invoice): array
    {
        $invoice->loadMissing('company');

        return [
            'subject' => __('Payment reminder: invoice :number', ['number' => (string) $invoice->number]),
            'message' => __("Hello,\n\nOur records show that invoice :number is still unpaid: :amount was due on :due.\n:account\nIf you have already paid, please ignore this message. The invoice is attached again.\n\nBest regards,\n:company", [
                'number' => (string) $invoice->number, 'amount' => $invoice->outstanding()->toString(2).' '.$invoice->currency, 'due' => $invoice->due_date?->toDateString() ?? '',
                'account' => $invoice->bank_account !== null && $invoice->bank_account !== '' ? __('Account: :account', ['account' => $invoice->bank_account])."\n" : '', 'company' => $invoice->company->name,
            ]),
        ];
    }
}
