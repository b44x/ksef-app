<?php

namespace App\Invoicing;

use App\Mail\CompanyMailer;
use App\Mail\InvoiceMail;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Pdf\InvoicePdf;
use App\Pdf\InvoiceView;

/**
 * Writes to buyers whose invoice is late, for companies that turned it on: a few days after the due date, then once a
 * week, at most three times. Only to the address on the contractor, never twice a day, and a failed send is not recorded
 * (it is tried again tomorrow).
 */
final class SendReminders
{
    public const MAX = 3;

    public const EVERY_DAYS = 7;

    public function __construct(private readonly InvoiceView $view, private readonly InvoicePdf $pdf) {}

    /** @return int how many reminders were sent */
    public function __invoke(Company $company): int
    {
        if (! $company->auto_reminders) {
            return 0;
        }

        $sent = 0;
        $late = InvoiceList::query($company, 'overdue')->with(['contractor', 'emails'])
            ->whereDate('due_date', '<=', now()->subDays($company->reminder_after_days)->toDateString())->get();

        foreach ($late as $invoice) {
            if (! $this->due($invoice)) {
                continue;
            }
            try {
                $this->send($company, $invoice);
            } catch (\Throwable) {
                continue;
            }
            $sent++;
        }

        return $sent;
    }

    private function due(Invoice $invoice): bool
    {
        $email = $invoice->contractor->email;
        if ($email === null || $email === '' || ! $invoice->isPrintable()) {
            return false;
        }
        $reminders = $invoice->emails->where('kind', 'reminder');
        if ($reminders->count() >= self::MAX) {
            return false;
        }
        $last = $reminders->max('created_at');

        return $last === null || $last->lte(now()->subDays(self::EVERY_DAYS));
    }

    private function send(Company $company, Invoice $invoice): void
    {
        $text = ReminderText::for($invoice);
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $invoice->number).'.pdf';
        $pdf = $this->pdf->render($this->view->sales($invoice), app()->getLocale() === 'en' ? 'en' : 'pl', $invoice->printSettings());

        CompanyMailer::for($company)->to((string) $invoice->contractor->email)->send(new InvoiceMail($company, $text['subject'], $text['message'], $pdf, $name));

        $record = new InvoiceEmail(['to' => $invoice->contractor->email, 'subject' => $text['subject'], 'kind' => 'reminder']);
        $record->company_id = $company->id;
        $invoice->emails()->save($record);
    }
}
