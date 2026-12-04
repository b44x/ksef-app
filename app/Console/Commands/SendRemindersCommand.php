<?php

namespace App\Console\Commands;

use App\Invoicing\SendReminders;
use App\Models\Company;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('invoices:send-reminders')]
#[Description('E-mail the buyers of late invoices (only for companies that turned automatic reminders on)')]
class SendRemindersCommand extends Command
{
    public function handle(SendReminders $reminders): int
    {
        $sent = 0;
        foreach (Company::query()->where('auto_reminders', true)->get() as $company) {
            $sent += $reminders($company);
        }
        $this->info("Sent {$sent} reminder(s).");

        return self::SUCCESS;
    }
}
