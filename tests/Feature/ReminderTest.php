<?php

namespace Tests\Feature;

use App\Invoicing\IssueInvoice;
use App\Invoicing\SendReminders;
use App\Ksef\KsefGateway;
use App\Mail\InvoiceMail;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeGateway;
use Tests\TestCase;

class ReminderTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 09:00:00');
        $this->actingAs(User::factory()->create());
        $this->app->instance(KsefGateway::class, new FakeGateway);
        $this->company = Company::create(['name' => 'Seller', 'nip' => '5265877635', 'email' => 'faktury@seller.example', 'address_line1' => 'x', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
        $this->company->forceFill(['auto_reminders' => true, 'reminder_after_days' => 3])->save();
    }

    private function late(string $due, ?string $buyerEmail = 'buyer@example.test', string $name = 'Buyer'): Invoice
    {
        $nip = ['Buyer' => '7762811692', 'Other' => '5260250995', 'Third' => '2472557490'][$name];
        $buyer = $this->company->contractors()->create(['nip' => $nip, 'name' => $name, 'email' => $buyerEmail, 'country' => 'PL', 'address_line1' => 'y']);
        $series = $this->company->numberingSeries()->firstOrCreate(['name' => 'S'], ['format' => 'FV/{NNN}', 'reset' => 'never', 'is_default' => true]);
        $invoice = $this->company->invoices()->create(['contractor_id' => $buyer->id, 'numbering_series_id' => $series->id, 'issue_date' => '2026-12-01', 'due_date' => $due]);
        $invoice->lines()->create(['position' => 1, 'name' => 'Usługa', 'unit' => 'szt.', 'quantity' => '1', 'unit_net_price' => '100', 'vat_rate' => '23']);

        return app(IssueInvoice::class)($invoice);
    }

    private function remind(): int
    {
        return app(SendReminders::class)($this->company->fresh());
    }

    public function test_a_late_invoice_is_reminded_once_then_weekly_at_most_three_times(): void
    {
        Mail::fake();
        $invoice = $this->late('2026-12-10');

        $reminders = fn (): int => $invoice->emails()->where('kind', 'reminder')->count();

        $this->remind();
        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $m): bool => $m->hasTo('buyer@example.test') && str_contains($m->mailSubject, (string) $invoice->number));
        $this->assertSame(1, $reminders());

        $this->remind();
        $this->assertSame(1, $reminders(), 'Not twice in a day.');
        $this->travel(6)->days();
        $this->remind();
        $this->assertSame(1, $reminders(), 'Not before a week has passed.');
        $this->travel(1)->days();
        $this->remind();
        $this->assertSame(2, $reminders());
        $this->travel(7)->days();
        $this->remind();
        $this->assertSame(3, $reminders());
        $this->travel(7)->days();
        $this->remind();
        $this->assertSame(3, $reminders(), 'Three reminders are enough.');
    }

    public function test_nothing_is_sent_too_early_when_paid_or_without_an_address(): void
    {
        Mail::fake();
        $this->late('2026-12-18');                                   // only two days late: not yet
        $paid = $this->late('2026-12-01', 'paid@example.test', 'Other');
        $payment = new Payment(['amount' => '123.00', 'paid_on' => '2026-12-05']);
        $payment->company_id = $this->company->id;
        $paid->payments()->save($payment);
        $this->late('2026-12-01', null, 'Third');                    // nobody to write to

        $this->assertSame(0, $this->remind());
        Mail::assertNothingSent();
    }

    public function test_a_company_that_did_not_turn_it_on_is_never_written_to(): void
    {
        Mail::fake();
        $this->late('2026-12-01');
        $this->company->forceFill(['auto_reminders' => false])->save();

        $this->artisan('invoices:send-reminders')->expectsOutputToContain('Sent 0')->assertSuccessful();
        Mail::assertNothingSent();

        $this->company->forceFill(['auto_reminders' => true])->save();
        $this->artisan('invoices:send-reminders')->expectsOutputToContain('Sent 1')->assertSuccessful();
    }

    public function test_a_failing_mail_server_records_nothing_so_it_is_tried_again(): void
    {
        $invoice = $this->late('2026-12-01');
        Mail::shouldReceive('mailer')->andThrow(new \RuntimeException('no server'));

        $this->assertSame(0, $this->remind());
        $this->assertSame(0, $invoice->emails()->count());
    }

    public function test_the_owner_turns_reminders_on_with_a_number_of_days(): void
    {
        $this->company->forceFill(['auto_reminders' => false])->save();
        $base = ['notify_email' => '', 'notify_offline' => true, 'notify_purchases' => true, 'notify_rejected' => true];

        $this->put('/company/notifications', [...$base, 'auto_reminders' => true, 'reminder_after_days' => 5])->assertSessionHasNoErrors();
        $this->assertTrue($this->company->fresh()->auto_reminders);
        $this->assertSame(5, $this->company->fresh()->reminder_after_days);

        $this->put('/company/notifications', [...$base, 'auto_reminders' => true, 'reminder_after_days' => 0])->assertSessionHasErrors('reminder_after_days');
    }
}
