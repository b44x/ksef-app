<?php

namespace App\Audit;

use App\Api\Present;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Payment;
use App\Models\ReceivedInvoice;
use App\Webhooks\Webhooks;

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
            if (in_array($event, ['invoice.accepted', 'invoice.rejected'], true)) {
                $invoice->loadMissing('contractor:id,name,nip');
                Webhooks::fire($invoice->company_id, $event, Present::invoice($invoice) + ['error' => $invoice->status->value === 'rejected' ? $invoice->ksef_error : null]);
            }
        }
    }

    public function deletedInvoice(Invoice $invoice): void
    {
        Audit::record('invoice.deleted', $invoice->company_id, (string) ($invoice->number ?? '#'.$invoice->id), ['status' => $invoice->status->value]);
    }

    public function createdPayment(Payment $payment): void
    {
        Audit::record('payment.recorded', $payment->company_id, (string) $payment->invoice?->number, ['amount' => $payment->amount, 'paid_on' => $payment->paid_on->toDateString()]);
        Webhooks::fire($payment->company_id, 'payment.recorded', ['invoice_id' => $payment->invoice_id, 'invoice_number' => $payment->invoice?->number, 'amount' => $payment->amount, 'paid_on' => $payment->paid_on->toDateString()]);
    }

    public function deletedPayment(Payment $payment): void
    {
        Audit::record('payment.deleted', $payment->company_id, (string) $payment->invoice?->number, ['amount' => $payment->amount]);
    }

    public function createdPurchase(ReceivedInvoice $received): void
    {
        Webhooks::fire($received->company_id, 'purchase.received', Present::purchase($received));
    }

    public function createdEmail(InvoiceEmail $email): void
    {
        Audit::record('invoice.emailed', $email->company_id, (string) $email->invoice?->number, ['to' => $email->to]);
    }
}
