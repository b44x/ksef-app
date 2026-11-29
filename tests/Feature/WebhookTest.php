<?php

namespace Tests\Feature;

use App\Jobs\DeliverWebhookJob;
use App\Models\Company;
use App\Models\Payment;
use App\Models\User;
use App\Models\Webhook;
use App\Webhooks\Resolver;
use App\Webhooks\UrlGuard;
use App\Webhooks\Webhooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        // Names resolve to public addresses unless a test says otherwise: no network is needed.
        $this->app->instance(Resolver::class, new class extends Resolver
        {
            public function ips(string $host): array
            {
                return match ($host) {
                    'internal.example.com' => ['10.0.0.5'],
                    'metadata.example.com' => ['169.254.169.254'],
                    'nowhere.example.com' => [],
                    default => filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ['93.184.216.34'],
                };
            }
        });
        $this->company = Company::create(['name' => 'Seller', 'nip' => '5265877635', 'environment' => 'test', 'auth_method' => 'manual']);
    }

    /**
     * @param  list<string>  $events
     */
    private function hook(string $url = 'https://hooks.example.com/ksef', array $events = ['invoice.accepted']): Webhook
    {
        $hook = new Webhook(['url' => $url, 'events' => $events, 'secret' => 'whsec_test', 'active' => true]);
        $hook->company_id = $this->company->id;
        $hook->save();

        return $hook;
    }

    public function test_the_url_guard_lets_public_https_through_and_nothing_else(): void
    {
        $guard = app(UrlGuard::class);

        $this->assertNull($guard->problem('https://hooks.example.com/x'));
        foreach (['http://hooks.example.com/x', 'ftp://hooks.example.com', 'https://user:pw@hooks.example.com/', 'https://internal.example.com/', 'https://metadata.example.com/latest', 'https://127.0.0.1/', 'https://[::1]/', 'https://192.168.1.10/', 'https://nowhere.example.com/', 'not a url'] as $bad) {
            $this->assertNotNull($guard->problem($bad), $bad);
        }
    }

    public function test_an_owner_adds_a_webhook_gets_the_secret_once_and_cannot_add_a_private_address(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/integrations/webhooks', ['url' => 'https://hooks.example.com/ksef', 'events' => ['invoice.accepted', 'payment.recorded']])->assertSessionHas('new_token');
        $hook = Webhook::query()->firstOrFail();
        $this->assertStringStartsWith('whsec_', $hook->secret);
        $this->assertStringNotContainsString($hook->secret, (string) DB::table('webhooks')->value('secret'), 'The secret is encrypted in the database.');

        $this->post('/integrations/webhooks', ['url' => 'https://internal.example.com/', 'events' => ['invoice.accepted']])->assertSessionHasErrors('url');
        $this->post('/integrations/webhooks', ['url' => 'https://hooks.example.com/x', 'events' => ['nonsense']])->assertSessionHasErrors('events.0');
        $this->post('/integrations/webhooks', ['url' => 'https://hooks.example.com/x', 'events' => []])->assertSessionHasErrors('events');
        $this->assertSame(1, Webhook::query()->count());
    }

    public function test_an_event_is_queued_only_for_active_webhooks_that_subscribed_to_it(): void
    {
        Queue::fake();
        $this->hook('https://a.example.com/', ['invoice.accepted']);
        $this->hook('https://b.example.com/', ['payment.recorded']);
        $off = $this->hook('https://c.example.com/', ['invoice.accepted']);
        $off->forceFill(['active' => false])->save();

        Webhooks::fire($this->company->id, 'invoice.accepted', ['number' => 'FV/1']);

        Queue::assertPushed(DeliverWebhookJob::class, 1);
    }

    public function test_the_delivery_is_signed_and_its_result_recorded(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('ok', 200)]);
        $hook = $this->hook();

        (new DeliverWebhookJob($hook->id, 'delivery-1', 'invoice.accepted', ['number' => 'FV/1']))->handle(app(UrlGuard::class));

        Http::assertSent(function ($request) {
            $body = $request->body();

            return $request->url() === 'https://hooks.example.com/ksef'
                && $request->header('X-Ksef-Event')[0] === 'invoice.accepted'
                && $request->header('X-Ksef-Delivery')[0] === 'delivery-1'
                && $request->header('X-Ksef-Signature')[0] === 'sha256='.hash_hmac('sha256', $body, 'whsec_test')
                && json_decode($body, true)['data']['number'] === 'FV/1'
                && json_decode($body, true)['company']['nip'] === '5265877635';
        });
        $this->assertSame(200, $hook->fresh()->last_status);
        $this->assertNull($hook->fresh()->last_error);
    }

    public function test_a_failing_receiver_makes_the_job_fail_so_that_it_is_retried(): void
    {
        Http::fake(['hooks.example.com/*' => Http::response('no', 500)]);
        $hook = $this->hook();

        try {
            (new DeliverWebhookJob($hook->id, 'd', 'invoice.accepted', []))->handle(app(UrlGuard::class));
            $this->fail('A 500 must fail the job.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('500', $e->getMessage());
        }
        $this->assertSame(500, $hook->fresh()->last_status);
        $this->assertSame('HTTP 500', $hook->fresh()->last_error);
        $this->assertSame([10, 60, 300, 900], (new DeliverWebhookJob($hook->id, 'd', 'x', []))->backoff());
    }

    public function test_an_address_that_became_private_is_not_called_and_is_not_retried(): void
    {
        Http::fake();
        $hook = $this->hook('https://internal.example.com/ksef');

        (new DeliverWebhookJob($hook->id, 'd', 'invoice.accepted', []))->handle(app(UrlGuard::class));

        Http::assertNothingSent();
        $this->assertStringContainsString('private', (string) $hook->fresh()->last_error);
    }

    public function test_recording_a_payment_fires_payment_recorded(): void
    {
        Queue::fake();
        $this->hook('https://hooks.example.com/ksef', ['payment.recorded']);
        $buyer = $this->company->contractors()->create(['name' => 'B', 'country' => 'PL', 'address_line1' => 'y']);
        $series = $this->company->numberingSeries()->create(['name' => 'S', 'format' => 'X{N}', 'reset' => 'never']);
        $invoice = $this->company->invoices()->create(['contractor_id' => $buyer->id, 'numbering_series_id' => $series->id, 'issue_date' => '2026-12-01']);

        $payment = new Payment(['amount' => '10.00', 'paid_on' => '2026-12-02']);
        $payment->company_id = $this->company->id;
        $invoice->payments()->save($payment);

        Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) => $job->event === 'payment.recorded' && $job->data['amount'] === '10.00');
    }
}
