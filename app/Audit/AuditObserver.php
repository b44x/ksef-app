<?php

namespace App\Audit;

use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Payment;

/** Turns the model events that matter into audit lines. */
final class AuditObserver
{
    public function updatedInvoice(Invoice $invoice): void
    {
        if (! $invoice->wasChanged('status')) {
            return;
        }
        $event = match ($invoice->status->value) {
            'issued' => 'invoice.issued',
            'sending' => 'invoice.sent',
            'accepted' => 'invoice.accepted',
            'rejected' => 'invoice.rejected',
            default => null,
        };
        if ($event !== null) {
            Audit::record($event, $invoice->company_id, (string) $invoice->number, ['kind' => $invoice->kind, 'gross' => $invoice->gross_total, 'currency' => $invoice->currency]);
        }
    }

    public function deletedInvoice(Invoice $invoice): void
    {
        Audit::record('invoice.deleted', $invoice->company_id, (string) ($invoice->number ?? '#'.$invoice->id), ['status' => $invoice->status->value]);
    }

    public function createdPayment(Payment $payment): void
    {
        Audit::record('payment.recorded', $payment->company_id, (string) $payment->invoice?->number, ['amount' => $payment->amount, 'paid_on' => $payment->paid_on->toDateString()]);
    }

    public function deletedPayment(Payment $payment): void
    {
        Audit::record('payment.deleted', $payment->company_id, (string) $payment->invoice?->number, ['amount' => $payment->amount]);
    }

    public function createdEmail(InvoiceEmail $email): void
    {
        Audit::record('invoice.emailed', $email->company_id, (string) $email->invoice?->number, ['to' => $email->to]);
    }
}
