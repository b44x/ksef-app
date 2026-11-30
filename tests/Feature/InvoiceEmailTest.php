<?php

namespace Tests\Feature;

use App\Invoicing\IssueInvoice;
use App\Ksef\KsefGateway;
use App\Mail\InvoiceMail;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeGateway;
use Tests\TestCase;

class InvoiceEmailTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->app->instance(KsefGateway::class, new FakeGateway);
        $this->company = Company::create(['name' => 'Seller sp. z o.o.', 'nip' => '5265877635', 'email' => 'faktury@seller.example', 'address_line1' => 'x', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
    }

    private function issued(): Invoice
    {
        $buyer = $this->company->contractors()->create(['nip' => '7762811692', 'name' => 'Buyer', 'email' => 'ksiegowosc@buyer.example', 'country' => 'PL', 'address_line1' => 'y']);
        $series = $this->company->numberingSeries()->create(['name' => 'S', 'format' => 'FV/{NNN}/{YYYY}', 'reset' => 'yearly', 'is_default' => true]);
        $invoice = $this->company->invoices()->create(['contractor_id' => $buyer->id, 'numbering_series_id' => $series->id, 'issue_date' => '2026-12-01']);
        $invoice->lines()->create(['position' => 1, 'name' => 'Usługa', 'unit' => 'szt.', 'quantity' => '1', 'unit_net_price' => '100', 'vat_rate' => '23']);

        return app(IssueInvoice::class)($invoice);
    }

    /**
     * @return array<string, string>
     */
    private function payload(string $to = 'ksiegowosc@buyer.example'): array
    {
        return ['to' => $to, 'subject' => 'Faktura FV/001/2026', 'message' => "Dzień dobry,\n\nfaktura w załączeniu.", 'lang' => 'pl'];
    }

    public function test_the_invoice_is_mailed_as_a_pdf_and_the_sending_is_remembered(): void
    {
        Mail::fake();
        $invoice = $this->issued();

        $this->post("/invoices/{$invoice->id}/email", $this->payload())->assertSessionHasNoErrors();

        Mail::assertSent(InvoiceMail::class, function (InvoiceMail $mail): bool {
            $attachment = $mail->attachments()[0];

            return $mail->hasTo('ksiegowosc@buyer.example')
                && $mail->hasReplyTo('faktury@seller.example')
                && $mail->mailSubject === 'Faktura FV/001/2026'
                && str_starts_with($mail->render(), '<!DOCTYPE html>')
                && $attachment->as === 'FV-001-2026.pdf';
        });
        $this->assertSame(['ksiegowosc@buyer.example'], $invoice->emails()->pluck('to')->all());
    }

    public function test_the_page_offers_the_buyers_address_and_lists_what_was_sent(): void
    {
        Mail::fake();
        $invoice = $this->issued();
        $this->post("/invoices/{$invoice->id}/email", $this->payload());

        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $page) => $page
            ->where('email.to', 'ksiegowosc@buyer.example')
            ->where('email.can_send', true)
            ->where('email.sent.0.to', 'ksiegowosc@buyer.example')
            ->where('email.subject', 'Invoice FV/001/2026 from Seller sp. z o.o.'));
    }

    public function test_a_broken_mail_server_is_reported_and_nothing_is_recorded(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('connection refused'));
        $invoice = $this->issued();

        $this->post("/invoices/{$invoice->id}/email", $this->payload())->assertSessionHasErrors('email');

        $this->assertSame(0, $invoice->emails()->count());
    }

    public function test_a_bad_request_a_draft_and_a_foreign_invoice_are_refused(): void
    {
        Mail::fake();
        $invoice = $this->issued();
        $this->post("/invoices/{$invoice->id}/email", $this->payload('not an address'))->assertSessionHasErrors('to');
        $this->post("/invoices/{$invoice->id}/email", ['lang' => 'de'] + $this->payload())->assertSessionHasErrors('lang');

        $draft = $this->company->invoices()->create(['contractor_id' => $invoice->contractor_id, 'numbering_series_id' => $invoice->numbering_series_id, 'issue_date' => '2026-12-02']);
        $this->post("/invoices/{$draft->id}/email", $this->payload())->assertNotFound();

        $other = Company::create(['name' => 'Other', 'nip' => '7762811692', 'environment' => 'test', 'auth_method' => 'token', 'credentials' => ['token' => 't']]);
        $foreign = $other->invoices()->create(['contractor_id' => $other->contractors()->create(['name' => 'B', 'country' => 'PL', 'address_line1' => 'z'])->id, 'numbering_series_id' => $other->numberingSeries()->create(['name' => 'S', 'format' => 'X{N}', 'reset' => 'never'])->id, 'issue_date' => '2026-12-01']);
        $foreign->forceFill(['status' => 'issued'])->save();
        $this->post("/invoices/{$foreign->id}/email", $this->payload())->assertNotFound();

        Mail::assertNothingSent();
    }

    public function test_a_late_invoice_offers_a_reminder_with_amount_due_date_and_account(): void
    {
        $invoice = $this->issued();
        $invoice->forceFill(['due_date' => '2020-01-15', 'bank_account' => '61109010140000071219812874'])->save();

        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $page) => $page
            ->where('email.can_remind', true)
            ->where('email.reminder_subject', fn (string $s): bool => str_contains($s, 'FV/001/2026'))
            ->where('email.reminder_message', fn (string $m): bool => str_contains($m, '123.00 PLN') && str_contains($m, '2020-01-15') && str_contains($m, '61109010140000071219812874')));
    }

    public function test_an_invoice_that_is_not_late_or_is_paid_offers_no_reminder(): void
    {
        $invoice = $this->issued();
        $invoice->forceFill(['due_date' => '2049-01-15'])->save();
        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $page) => $page->where('email.can_remind', false));

        $invoice->forceFill(['due_date' => '2020-01-15'])->save();
        $payment = new Payment(['amount' => '123.00', 'paid_on' => '2020-01-10']);
        $payment->company_id = $this->company->id;
        $invoice->payments()->save($payment);
        $this->get("/invoices/{$invoice->id}")->assertInertia(fn (Assert $page) => $page->where('email.can_remind', false));
    }

    public function test_a_signed_link_shows_the_pdf_without_a_login_and_nothing_else_does(): void
    {
        $invoice = $this->issued();
        $url = null;
        $this->get("/invoices/{$invoice->id}")->assertInertia(function (Assert $page) use (&$url): void {
            $page->where('share_url', fn (string $u): bool => str_contains($u, 'signature='));
            $url = $page->toArray()['props']['share_url'];
        });

        auth()->logout();
        $this->get((string) $url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/shared/invoices/{$invoice->id}.pdf")->assertForbidden();
        $this->get((string) preg_replace('/signature=\w+/', 'signature=forged', (string) $url))->assertForbidden();
        $this->get((string) preg_replace('/lang=\w+/', 'lang=xx', (string) $url))->assertForbidden();
    }

    public function test_a_draft_cannot_be_opened_even_with_a_valid_signature(): void
    {
        $invoice = $this->issued();
        $invoice->forceFill(['status' => 'draft'])->save();

        $this->get(URL::temporarySignedRoute('invoices.shared', now()->addDay(), ['invoice' => $invoice->id]))->assertNotFound();
    }
}
