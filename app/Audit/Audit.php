<?php

namespace App\Audit;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Auth;

/**
 * The audit log: a short record of what happened to the books and the settings (invoices issued and sent, payments,
 * deletions, backups). Never holds secrets, and a failure to write it never breaks the action it records.
 */
final class Audit
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function record(string $event, ?int $companyId, ?string $subject = null, array $context = []): void
    {
        try {
            AuditLog::query()->create([
                'company_id' => $companyId,
                'user_name' => Auth::user()?->name,
                'event' => $event,
                'subject' => $subject,
                'context' => $context === [] ? null : $context,
            ]);
        } catch (\Throwable) {
            // The log must not stop the work.
        }
    }
}
