<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\Webhook;
use App\Webhooks\UrlGuard;
use App\Webhooks\Webhooks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** One delivery of one event to one webhook; tried again with growing pauses when the receiver does not answer 2xx. */
class DeliverWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(public readonly int $webhookId, public readonly string $deliveryId, public readonly string $event, public readonly array $data) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(UrlGuard $guard): void
    {
        $hook = Webhook::query()->find($this->webhookId);
        if ($hook === null || ! $hook->active) {
            return;
        }
        $company = Company::query()->find($hook->company_id);
        $body = (string) json_encode([
            'id' => $this->deliveryId, 'event' => $this->event, 'created_at' => now()->toIso8601String(),
            'company' => ['nip' => $company?->nip], 'data' => $this->data,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $problem = $guard->problem($hook->url);
        if ($problem !== null) {
            $hook->forceFill(['last_delivery_at' => now(), 'last_status' => null, 'last_error' => $problem])->save();

            return; // not retried: the address is not one we may call
        }

        try {
            $response = Http::timeout(10)->withoutRedirecting()->withHeaders([
                'Content-Type' => 'application/json', 'User-Agent' => 'KSeF-App-Webhook', 'X-Ksef-Event' => $this->event,
                'X-Ksef-Delivery' => $this->deliveryId, 'X-Ksef-Signature' => Webhooks::sign($body, $hook->secret),
            ])->withBody($body, 'application/json')->post($hook->url);
        } catch (\Throwable $e) {
            $hook->forceFill(['last_delivery_at' => now(), 'last_status' => null, 'last_error' => mb_substr($e->getMessage(), 0, 250)])->save();
            throw $e;
        }

        $hook->forceFill(['last_delivery_at' => now(), 'last_status' => $response->status(), 'last_error' => $response->successful() ? null : 'HTTP '.$response->status()])->save();
        if (! $response->successful()) {
            throw new RuntimeException('Webhook answered '.$response->status());
        }
    }
}
