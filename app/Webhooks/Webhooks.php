<?php

namespace App\Webhooks;

use App\Jobs\DeliverWebhookJob;
use App\Models\Webhook;
use Illuminate\Support\Str;

/** Tells the subscribed programs that something happened. Delivery is queued, so the action that caused it never waits. */
final class Webhooks
{
    /**
     * @param  array<string, mixed>  $data
     */
    public static function fire(int $companyId, string $event, array $data): void
    {
        try {
            foreach (Webhook::query()->where('company_id', $companyId)->where('active', true)->get() as $hook) {
                if (in_array($event, $hook->events, true)) {
                    DeliverWebhookJob::dispatch($hook->id, (string) Str::uuid(), $event, $data);
                }
            }
        } catch (\Throwable) {
            // A broken webhook table must not break issuing or paying.
        }
    }

    /** The signature a receiver can check: HMAC-SHA256 of the exact body with the webhook's secret. */
    public static function sign(string $body, string $secret): string
    {
        return 'sha256='.hash_hmac('sha256', $body, $secret);
    }
}
